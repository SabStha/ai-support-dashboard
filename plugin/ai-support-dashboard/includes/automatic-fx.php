<?php
if (!defined('ABSPATH')) {
    exit;
}

function aisd_parse_ecb_rates($csv, $start, $end) {
    $lines = preg_split('/\r\n|\n|\r/', rtrim($csv));
    $header = str_getcsv(ltrim(array_shift($lines) ?? '', "\xEF\xBB\xBF"), ',', '"', '');
    $required = ['FREQ', 'CURRENCY', 'CURRENCY_DENOM', 'EXR_TYPE', 'EXR_SUFFIX', 'TIME_PERIOD', 'OBS_VALUE'];
    $columns = array_flip($header);
    if (count($columns) !== count($header) || array_diff($required, $header)) {
        return [];
    }
    $pairs = [];
    foreach ($lines as $line) {
        $fields = str_getcsv($line, ',', '"', '');
        if (count($fields) !== count($header)) {
            return [];
        }
        $currency = $fields[$columns['CURRENCY']];
        $date = $fields[$columns['TIME_PERIOD']];
        $value = $fields[$columns['OBS_VALUE']];
        if (!in_array($currency, ['USD', 'JPY'], true) || $fields[$columns['FREQ']] !== 'D'
            || $fields[$columns['CURRENCY_DENOM']] !== 'EUR' || $fields[$columns['EXR_TYPE']] !== 'SP00'
            || $fields[$columns['EXR_SUFFIX']] !== 'A' || !aisd_is_valid_ymd($date)
            || $date < $start || $date > $end || !is_numeric($value) || !is_finite((float)$value)
            || (float)$value <= 0 || isset($pairs[$date][$currency])) {
            return [];
        }
        $pairs[$date][$currency] = (float)$value;
    }
    $rates = [];
    foreach ($pairs as $date => $pair) {
        if (!isset($pair['USD'], $pair['JPY'])) {
            return [];
        }
        $rate = $pair['JPY'] / $pair['USD'];
        if ($rate < 10 || $rate > 1000) {
            return [];
        }
        $rates[$date] = ['rate' => $rate, 'published_date' => $date];
    }
    return $rates;
}

function aisd_read_internal_fx($end) {
    $configured = defined('AISD_INTERNAL_FX_FILE') ? AISD_INTERNAL_FX_FILE : '';
    $path = is_string($configured) && $configured !== '' && $configured[0] === '/' ? realpath($configured) : false;
    $webroot = realpath(ABSPATH);
    $document_root = !empty($_SERVER['DOCUMENT_ROOT']) ? realpath($_SERVER['DOCUMENT_ROOT']) : false;
    if (!$path || !$webroot || !is_file($path) || !is_readable($path)
        || strpos($path, $webroot . DIRECTORY_SEPARATOR) === 0
        || ($document_root && strpos($path, $document_root . DIRECTORY_SEPARATOR) === 0)) {
        return [];
    }
    $raw = file_get_contents($path, false, null, 0, 262145);
    $data = is_string($raw) && strlen($raw) <= 262144 ? json_decode($raw, true) : null;
    if (!is_array($data) || ($data['base'] ?? '') !== 'USD' || ($data['quote'] ?? '') !== 'JPY'
        || !is_array($data['rates'] ?? null) || count($data['rates']) > 1100) {
        return [];
    }
    $rates = [];
    foreach ($data['rates'] as $row) {
        $date = $row['date'] ?? '';
        $published = $row['published_date'] ?? '';
        $rate = $row['rate'] ?? null;
        if (!aisd_is_valid_ymd($date) || !aisd_is_valid_ymd($published) || $published < $date
            || $date > $end || $published > $end || !is_numeric($rate)
            || !is_finite((float)$rate) || $rate < 10 || $rate > 1000 || isset($rates[$date])) {
            return [];
        }
        $rates[$date] = ['rate' => (float)$rate, 'published_date' => $published];
    }
    return $rates;
}

function aisd_run_fx_sync($attempt = 0) {
    global $wpdb;
    $mode = get_option('aisd_fx_sync_mode', 'off');
    if (!in_array($mode, ['ecb', 'internal'], true)) {
        return;
    }
    $lock = 'aisd_fx_' . substr(hash('sha256', DB_NAME . '|' . $wpdb->prefix), 0, 40);
    if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock)) !== '1') {
        return;
    }
    try {
        $today = new DateTimeImmutable('today', new DateTimeZone('Asia/Tokyo'));
        $end = $today->format('Y-m-d');
        $last_success = get_option('aisd_fx_last_success', []);
        $lookback = 1102;
        if (($last_success['mode'] ?? '') === $mode && aisd_is_valid_ymd($last_success['through'] ?? '') && $last_success['through'] <= $end) {
            $lookback = min(1102, 14 + $today->diff(new DateTimeImmutable($last_success['through'], $today->getTimezone()))->days);
        }
        $start = $today->modify('-' . $lookback . ' days')->format('Y-m-d');
        $failure_reason = 'invalid_or_unavailable_data';
        if ($mode === 'internal') {
            $rates = aisd_read_internal_fx($end);
        } else {
            $url = 'https://data-api.ecb.europa.eu/service/data/EXR/D.USD+JPY.EUR.SP00.A'
                . '?startPeriod=' . $start . '&endPeriod=' . $end . '&format=csvdata';
            $response = wp_safe_remote_get($url, [
                'timeout' => 8, 'redirection' => 0, 'sslverify' => true,
                'limit_response_size' => 2097152, 'headers' => ['Accept' => 'text/csv'],
                'user-agent' => 'AISD-FX/0.8',
            ]);
            if (is_wp_error($response)) {
                $failure_reason = $response->get_error_code() === 'http_request_not_executed' ? 'external_blocked' : 'transport_failed';
            }
            $rates = !is_wp_error($response) && wp_remote_retrieve_response_code($response) === 200
                ? aisd_parse_ecb_rates(wp_remote_retrieve_body($response), $start, $end) : [];
        }
        // Another request may revoke consent while the HTTPS request is in flight.
        wp_cache_delete('aisd_fx_sync_mode', 'options');
        if (get_option('aisd_fx_sync_mode', 'off') !== $mode) {
            return;
        }
        $success = false;
        if ($rates) {
            $success = $wpdb->query('START TRANSACTION') !== false;
            if ($success) {
                $existing = aisd_get_fx_map();
                foreach ($rates as $date => $rate) {
                    if (isset($existing[$date]) && $existing[$date]['source'] !== $mode
                        && !$existing[$date]['is_carried_forward']) {
                        continue; // Preserve a historical observation from another source.
                    }
                    if (!aisd_upsert_fx_rate($date, $rate['rate'], $rate['published_date'], false, $mode)) {
                        $success = false;
                        break;
                    }
                }
                wp_cache_delete('aisd_fx_sync_mode', 'options');
                if (get_option('aisd_fx_sync_mode', 'off') !== $mode) {
                    $wpdb->query('ROLLBACK');
                    return;
                }
                if (!$success || $wpdb->query('COMMIT') === false) {
                    $wpdb->query('ROLLBACK');
                    $success = false;
                }
            }
            if ($success) {
                aisd_invalidate_report_cache();
            } else {
                $failure_reason = 'cache_write_failed';
            }
        }
        update_option('aisd_fx_sync_status', ['ok' => $success, 'mode' => $mode, 'at' => gmdate('c'), 'reason' => $success ? '' : $failure_reason], false);
        if ($success) {
            foreach ([0, 1, 2] as $retry) {
                wp_clear_scheduled_hook('aisd_fx_retry', [$retry]);
            }
            update_option('aisd_fx_last_success', ['mode' => $mode, 'through' => max(array_keys($rates)), 'at' => gmdate('c')], false);
        } elseif ($attempt < 2 && get_option('aisd_fx_sync_mode', 'off') === $mode) {
            $args = [$attempt + 1];
            if (!wp_next_scheduled('aisd_fx_retry', $args)) {
                wp_schedule_single_event(time() + 1800 * ($attempt + 1), 'aisd_fx_retry', $args);
            }
        }
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

add_action('aisd_fx_sync', 'aisd_run_fx_sync', 10, 0);
add_action('aisd_fx_retry', 'aisd_run_fx_sync', 10, 1);

function aisd_schedule_fx_sync($mode) {
    foreach ([0, 1, 2] as $attempt) {
        wp_clear_scheduled_hook('aisd_fx_retry', [$attempt]);
    }
    wp_clear_scheduled_hook('aisd_fx_sync');
    if ($mode !== 'off') {
        // 02:15 JST is after ECB publication in both summer and winter.
        $next = new DateTimeImmutable('tomorrow 02:15', new DateTimeZone('Asia/Tokyo'));
        wp_schedule_event($next->getTimestamp(), 'daily', 'aisd_fx_sync');
        wp_schedule_single_event(time() + 10, 'aisd_fx_retry', [0]);
    }
}
