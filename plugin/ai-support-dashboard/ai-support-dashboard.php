<?php
/**
 * Plugin Name: AI Support Dashboard (Evaluation)
 * Description: Japanese management dashboard (usage analysis & estimated API cost analysis) with privacy-by-design operational telemetry for Meow Apps AI Engine chatbots.
 * Version: 0.9.7
 * Requires PHP: 8.1
 * Author: AI Support Optimization Lab
 */
if (!defined('ABSPATH')) {
    exit;
}

define('AISD_PLUGIN_VERSION', '0.9.7');

require_once __DIR__ . '/includes/schema.php';
require_once __DIR__ . '/includes/audit-log.php';
require_once __DIR__ . '/includes/privacy.php';
require_once __DIR__ . '/includes/sessions.php';
require_once __DIR__ . '/includes/security-health.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/includes/pricing-fx.php';
require_once __DIR__ . '/includes/model-prices.php';
require_once __DIR__ . '/includes/automatic-fx.php';
require_once __DIR__ . '/includes/system-settings.php';
require_once __DIR__ . '/includes/quality-sampling.php';
require_once __DIR__ . '/includes/collector.php';
require_once __DIR__ . '/includes/reporting.php';
require_once __DIR__ . '/includes/management-overview.php';
require_once __DIR__ . '/includes/pinecone.php';
require_once __DIR__ . '/includes/native-source.php';
require_once __DIR__ . "/includes/native-discussions.php";
require_once __DIR__ . '/includes/native-reports.php';
require_once __DIR__ . '/includes/native-admin.php';
require_once __DIR__ . '/quality.php';
require_once __DIR__ . '/live.php';

register_activation_hook(__FILE__, function () {
    aisd_live_install();
    aisd_initialize_pricing_baseline();
    $fx_mode = get_option('aisd_fx_sync_mode', 'off');
    if (in_array($fx_mode, ['ecb', 'internal'], true)) {
        aisd_schedule_fx_sync($fx_mode);
    }
});
register_deactivation_hook(__FILE__, 'aisd_on_deactivate');

// Priority 9: the parent menu MUST exist before the submenus (analytics.php, quality.php, live.php; priority 10) are added.
// WordPress fixes a submenu's page hook name when it is registered; registered before its parent it gets
// "admin_page_<slug>", but the access check computes "<parent>_page_<slug>" -> HTTP 403 even for administrators.
add_action('admin_menu', function () {
    add_menu_page(
        '管理ダッシュボード',
        'AIサポート管理',
        'aisd_view_overview',
        'aisd-report',
        'aisd_render_management_overview',
        'dashicons-chart-area',
        58
    );
}, 9);

require_once __DIR__ . '/includes/experimental-native-pricing.php';
