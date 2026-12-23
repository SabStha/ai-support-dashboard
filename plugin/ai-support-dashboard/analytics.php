<?php
if (!defined('ABSPATH')) {
    exit;
}

// No raw IP, name, cookie, or unverified forwarded-header storage. Network labels are not identity claims.

function aisd_normalize_ip($ip) {
    if (!is_string($ip)) {
        return '';
    }
    $ip = trim($ip);
    if ($ip === '' || strlen($ip) > 45 || !filter_var($ip, FILTER_VALIDATE_IP)) {
        return '';
    }
    if (stripos($ip, '::ffff:') === 0) {
        $v4 = substr($ip, 7);
        if (filter_var($v4, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return $v4;
        }
    }
    return $ip;
}

function aisd_parse_cidr($s, $min_v4_prefix = 1, $min_v6_prefix = 1) {
    $p = explode('/', trim((string)$s));
    if (count($p) > 2 || !filter_var($p[0], FILTER_VALIDATE_IP)) {
        return null;
    }
    $bin = inet_pton($p[0]);
    if ($bin === false) {
        return null;
    }
    $bits = strlen($bin) * 8;
    $min_prefix = ($bits === 32) ? (int)$min_v4_prefix : (int)$min_v6_prefix;
    if (isset($p[1]) && (!ctype_digit($p[1]) || (int)$p[1] > $bits || (int)$p[1] < $min_prefix)) {
        return null;
    }
    return [$bin, isset($p[1]) ? (int)$p[1] : $bits];
}

function aisd_cidr_matches($ip, $cidr) {
    $ip = aisd_normalize_ip($ip);
    if ($ip === '') {
        return false;
    }
    $r = aisd_parse_cidr($cidr);
    if (!$r) {
        return false;
    }
    $bin = inet_pton($ip);
    if ($bin === false || strlen($bin) !== strlen($r[0])) {
        return false;
    }
    $bytes = intdiv($r[1], 8);
    $bits  = $r[1] % 8;
    if (substr($bin, 0, $bytes) !== substr($r[0], 0, $bytes)) {
        return false;
    }
    return !$bits || (((ord($bin[$bytes]) ^ ord($r[0][$bytes])) & (255 << (8 - $bits))) === 0);
}

/**
 * Hardened Fail-Closed Proxy Chain Resolver (F-07):
 * - Ignores X-Forwarded-For unless REMOTE_ADDR matches an explicitly approved trusted proxy CIDR.
 * - Rejects overly long headers (>2048 bytes) or >20 hops (returns '' -> 'unknown').
 * - Walks right-to-left: if ANY hop encountered before finding a non-proxy IP is empty or malformed
 *   (e.g., ip:port, [ipv6]:port, garbage token), IMMEDIATELY FAILS CLOSED (returns '') rather than
 *   continuing leftward into attacker-spoofable left hops!
 */
function aisd_resolve_effective_ip($remote_addr, $config, $xff_header = '') {
    $remote = aisd_normalize_ip((string)$remote_addr);
    if ($remote === '') {
        return '';
    }
    $trusted = (is_array($config) && !empty($config['trusted_proxies']) && is_array($config['trusted_proxies']))
        ? $config['trusted_proxies']
        : [];
    $from_trusted = false;
    foreach ($trusted as $cidr) {
        if (aisd_cidr_matches($remote, $cidr)) {
            $from_trusted = true;
            break;
        }
    }
    if (!$from_trusted) {
        return $remote;
    }
    // A known proxy address is never evidence of the client network.
    if (($config['forwarding_verified'] ?? false) !== true
        || !is_string($xff_header) || trim($xff_header) === '') {
        return '';
    }

    if (strlen($xff_header) > 2048) {
        return ''; // Fail closed on oversized XFF header.
    }
    $raw_hops = explode(',', $xff_header);
    if (count($raw_hops) > 20) {
        return ''; // Fail closed on excessive hop chains.
    }

    $hops = array_reverse($raw_hops);
    foreach ($hops as $hop) {
        $norm = aisd_normalize_ip($hop);
        if ($norm === '') {
            // CRITICAL (F-07): Fail closed immediately! Never skip past a malformed hop into left-side spoofable hops.
            return '';
        }
        $is_proxy = false;
        foreach ($trusted as $cidr) {
            if (aisd_cidr_matches($norm, $cidr)) {
                $is_proxy = true;
                break;
            }
        }
        if (!$is_proxy) {
            return $norm;
        }
    }
    return ''; // All hops were proxies or empty -> uncertain -> 'unknown'.
}

function aisd_network_classify($ip, $config) {
    $ip = aisd_normalize_ip((string)$ip);
    if (!is_array($config) || empty($config['verified']) || $ip === '') {
        return 'unknown';
    }
    $ranges = array_merge((array)($config['ranges'] ?? []), (array)($config['vpn_ranges'] ?? []));
    if (!is_array($ranges) || !$ranges) {
        return 'unknown';
    }
    foreach ($ranges as $range) {
        if (aisd_cidr_matches($ip, $range)) {
            return 'internal';
        }
    }
    $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE
        : FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    if (!filter_var($ip, FILTER_VALIDATE_IP, $flags) || aisd_cidr_matches($ip, '100.64.0.0/10')) {
        return 'unknown';
    }
    return !empty($config['outside']) ? 'external' : 'unknown';
}

function aisd_classify_traffic($remote_addr, $config, $is_admin_role = false, $is_logged_in = false, $xff_header = '') {
    $effective_ip = aisd_resolve_effective_ip($remote_addr, $config, $xff_header);
    $net_group = aisd_network_classify($effective_ip, $config);
    $role_class = $is_admin_role ? 'wp_admin' : ($is_logged_in ? 'wp_non_admin' : 'guest');

    if ($is_admin_role) {
        $bucket = 'internal_admin';
    } elseif ($net_group === 'internal') {
        $bucket = 'internal_network';
    } elseif ($net_group === 'external') {
        $bucket = 'external_network';
    } else {
        $bucket = 'unknown';
    }

    return [
        'role_class'     => $role_class,
        'network_group'  => $net_group,
        'traffic_bucket' => $bucket,
    ];
}

function aisd_classify_traffic_current_request() {
    $cfg = get_option('aisd_network_config', []);
    $cfg = is_array($cfg) ? $cfg : [];
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    $xff = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
    $is_admin = function_exists('current_user_can') && current_user_can('manage_options');
    $is_logged_in = function_exists('is_user_logged_in') && is_user_logged_in();
    return aisd_classify_traffic($remote, $cfg, $is_admin, $is_logged_in, $xff);
}

function aisd_network_label($g) {
    $labels = [
        'internal'         => 'Internal Network',
        'external'         => 'External Network',
        'unknown'          => 'Unknown',
        'internal_admin'   => 'Internal (WP Admin)',
        'internal_network' => 'Internal Network',
        'external_network' => 'External Network',
    ];
    return $labels[$g] ?? 'Unknown';
}

/**
 * Hardened live.php summary helper — always uses allowlisted `aisd_live_table()`, never caller-supplied table names (F-10).
 */
function aisd_analytics($from, $to) {
    global $wpdb;
    $table = aisd_live_table();
    $groups = $wpdb->get_results($wpdb->prepare(
        "SELECT network_group, COUNT(*) n, COUNT(DISTINCT NULLIF(analytics_session_id,'')) sessions
         FROM `{$table}` WHERE data_env = %s AND created_utc >= %s AND created_utc < %s GROUP BY network_group",
        'live',
        $from,
        $to
    ), ARRAY_A) ?: [];
    $hours = $wpdb->get_results($wpdb->prepare(
        "SELECT HOUR(DATE_ADD(created_utc, INTERVAL 9 HOUR)) h, COUNT(*) n
         FROM `{$table}` WHERE data_env = %s AND created_utc >= %s AND created_utc < %s GROUP BY h",
        'live',
        $from,
        $to
    ), ARRAY_A) ?: [];
    return compact('groups', 'hours');
}

function aisd_analytics_render($a, $total) {
    $e = function ($v) {
        echo esc_html((string)$v);
    };
    $groups = ['internal' => 0, 'external' => 0, 'unknown' => 0];
    foreach ($a['groups'] ?? [] as $g) {
        $k = isset($groups[$g['network_group']]) ? $g['network_group'] : 'unknown';
        $groups[$k] += (int)$g['n'];
    }
    $hours = array_fill(0, 24, 0);
    foreach ($a['hours'] ?? [] as $h) {
        $hk = (int)$h['h'];
        if ($hk >= 0 && $hk <= 23) {
            $hours[$hk] = (int)$h['n'];
        }
    }
    $max = max(1, ...$hours);
    ?>
    <div class="labrow" style="margin-top:12px">
      <section class="labcard">
        <h2>Traffic Origin (Captured Turns)</h2>
        <?php foreach ($groups as $k => $v) { ?>
          <p><?php $e(aisd_network_label($k)); ?> <strong><?php $e($v); ?></strong> (<?php $e($total ? number_format($v * 100 / $total, 1) . '%' : '—'); ?>)</p>
        <?php } ?>
        <small>Network classification by IP/CIDR only — not individual employee or customer identity.<br>
        <?php if (aisd_user_can('aisd_manage_settings')) { ?><a href="<?php echo esc_url(admin_url('admin.php?page=aisd-config')); ?>">Analytics Settings</a><?php } ?></small>
      </section>
      <section class="labcard">
        <h2>Hourly Activity (JST)</h2>
        <div class="labchart">
          <?php foreach ($hours as $h => $n) { ?>
            <div class="labcol" title="<?php $e($h . ':00 JST — ' . $n); ?>">
              <div class="labbar" style="height:<?php echo (int)round(75 * $n / $max); ?>px"></div>
              <?php if ($h % 6 === 0 || $h === 23) { $e($h); } ?>
            </div>
          <?php } ?>
        </div>
        <small>0–23 JST (selected window)</small>
      </section>
    </div>
    <?php
}

