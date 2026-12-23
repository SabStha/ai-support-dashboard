<?php
// Experimental native pricing. Loaded only by the evaluation edition.
if (!defined('ABSPATH')) { exit; }

function aisd_evaluation_native_pricing_build() {
    static $checked = false;
    static $fingerprint = null;
    if ($checked) {
        return $fingerprint;
    }
    $checked = true;
    if (!defined('MWAI_VERSION') || MWAI_VERSION !== '4.0.0'
        || !defined('MWAI_PATH') || realpath(MWAI_PATH) !== realpath(WP_PLUGIN_DIR . '/ai-engine-pro')
        || !in_array('ai-engine-pro/ai-engine-pro.php', (array)get_option('active_plugins'), true)
        || !defined('MWAI_SSL_VERIFY') || !MWAI_SSL_VERIFY) {
        return null;
    }
    $files = [
        'classes/engines/chatml.php' => '51a4d976f5e68701d8c11ea54c6f0c0a164d18139218a961a4a75d14c4f23dc2',
        'classes/engines/openai.php' => 'e4bb35ccdbe4d670ff80f9be6ceac5a18ed70cab22f999ee61ac36eb203d58b0',
        'classes/reply.php' => '41efea65a1f80b85b99c2375885a119262a5f51dbe284556743d0044649af17b',
        'constants/models.php' => '56705e8bdbc4346b046a3ec61bb7d032e3d7be8d2fec3c2b0f32303dfae49039',
        'premium/openai.php' => 'cc9acd6d87c0be181feb1f99559656776a05224f193f4b0b8a3d8efbf3ae11a6',
        'premium/statistics.php' => '34b34924cf979aef92f2637cab4983d2d388f05e13ad28ab831d41c9a252d86d',
    ];
    foreach ($files as $path => $checksum) {
        $file = MWAI_PATH . '/' . $path;
        if (!is_readable($file) || hash_file('sha256', $file) !== $checksum) {
            return null;
        }
    }
    $fingerprint = hash('sha256', implode('', $files));
    return $fingerprint;
}

add_action('plugins_loaded', static function () {
    if (aisd_evaluation_native_pricing_build() === null) {
        return;
    }
    add_filter('aisd_api_call_usd_estimate', static function ($estimate, $query, $reply) {
        if ($estimate !== null || !($reply instanceof Meow_MWAI_Reply)
            || !in_array(get_class($query), ['Meow_MWAI_Query_Text', 'Meow_MWAI_Query_Embed'], true)
            || !is_string($query->model) || !preg_match('/\A[a-z0-9][a-z0-9._-]{0,190}\z/', $query->model)) {
            return $estimate;
        }

        // Reject inferred token counts. Native get_price may estimate missing text usage.
        $usage = $reply->usage;
        $embedding = $query instanceof Meow_MWAI_Query_Embed;
        $input = $usage['prompt_tokens'] ?? null;
        $cached = $usage['cached_tokens'] ?? 0;
        $output = $usage['completion_tokens'] ?? null;
        $total = $usage['total_tokens'] ?? null;
        // Pro 4.0.0 assigns raw provider usage directly on the embedding path.
        // That path provides neither a text output count nor an accuracy flag.
        if ((!$embedding && !in_array($reply->get_usage_accuracy(), ['tokens', 'full'], true))
            || !is_int($input) || !is_int($cached) || !is_int($total)
            || $cached < 0 || $input < $cached
            || ($embedding ? ($total !== $input || $cached !== 0)
                : (!is_int($output) || $output < 0 || $input + $output !== $total
                    || $reply->get_in_tokens($query) !== $input || $reply->get_out_tokens() !== $output))) {
            return null;
        }

        global $mwai_core;
        $env_id = $query->envId;
        if (!is_string($env_id) || $env_id === '') {
            return null;
        }
        $environment = array_column((array)$mwai_core->get_option('ai_envs'), null, 'id')[$env_id] ?? null;
        if (($environment['type'] ?? '') !== 'openai') {
            return null;
        }
        $engine = Meow_MWAI_Engines_Factory::get($mwai_core, $env_id);
        if (!($engine instanceof MeowPro_MWAI_OpenAI) || get_class($engine) !== MeowPro_MWAI_OpenAI::class) {
            return null;
        }

        $family = $engine::get_model_without_release_date($query->model);
        $tariff = null;
        foreach ($engine->get_models() as $model) {
            if (($model['model'] ?? null) === $family) {
                $tariff = $model;
                break;
            }
        }
        $unit = $tariff['unit'] ?? null;
        $price = $tariff['price'] ?? null;
        $values = $embedding ? [$price] : [$price['in'] ?? null, $price['out'] ?? null, $price['cached'] ?? ($price['in'] ?? null)];
        if (!is_numeric($unit) || !is_finite((float)$unit) || (float)$unit <= 0) {
            return null;
        }
        foreach ($values as $value) {
            if (!is_numeric($value) || !is_finite((float)$value) || (float)$value < 0) {
                return null;
            }
        }

        $native = $engine->get_price($query, $reply);
        $expected = $embedding ? $total * $values[0] * $unit
            : (($input - $cached) * $values[0] + $output * $values[1] + $cached * $values[2]) * $unit;
        if (!is_numeric($native) || !is_finite((float)$native) || abs($native - $expected) > max(1e-16, abs($expected) * 1e-12)) {
            return null;
        }
        return [
            'usd' => (float)$native,
            'source' => 'native_openai_experimental',
            'provenance' => '4.0.0:' . aisd_evaluation_native_pricing_build() . ':' . hash('sha256', wp_json_encode([$family, $unit, $values])),
        ];
    }, 10, 3);
}, PHP_INT_MAX);
