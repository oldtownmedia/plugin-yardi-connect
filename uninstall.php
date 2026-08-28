<?php
/**
 * Uninstall cleanup.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;

/*
 * Content is kept by default, and deliberately so.
 *
 * Deleting the plugin removes its own machinery: tables, options, scheduled
 * actions, capabilities. It does not remove the client's property pages, their
 * media, or their lead history, because someone clicking Delete on the plugins
 * screen should not be able to destroy sixty indexed pages and a year of
 * inquiries. Removing content is an explicit, off-by-default setting, and the
 * settings screen says so and offers a lead export first.
 */
$oyc_remove_content = (bool) get_option('oyc_uninstall_remove_content', false);

$oyc_tables = [
    'oyc_lead_deliveries',
    'oyc_leads',
    'oyc_slug_history',
    'oyc_media_map',
    'oyc_fees',
    'oyc_endpoint_state',
    'oyc_object_map',
    'oyc_sync_items',
    'oyc_sync_runs',
    'oyc_activity_log',
    'oyc_jobs',
];

if ($oyc_remove_content) {
    foreach (['oyc_unit', 'oyc_floorplan', 'oyc_property', 'oyc_special'] as $oyc_post_type) {
        $oyc_ids = get_posts([
            'post_type'      => $oyc_post_type,
            'post_status'    => 'any',
            'posts_per_page' => -1,
            'fields'         => 'ids',
        ]);

        foreach ($oyc_ids as $oyc_id) {
            wp_delete_post((int) $oyc_id, true); // phpcs:ignore Generic.PHP.ForbiddenFunctions -- explicit opt-in uninstall.
        }
    }
}

foreach ($oyc_tables as $oyc_table) {
    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- internal table names, uninstall only.
    $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}{$oyc_table}");
}

// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall only.
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE 'oyc\_%'");
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall only.
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_oyc\_%'");
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- uninstall only.
$wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\_transient\_timeout\_oyc\_%'");

if (function_exists('as_unschedule_all_actions')) {
    as_unschedule_all_actions('', [], 'oyc');
}

foreach (['administrator', 'editor'] as $oyc_role_name) {
    $oyc_role = get_role($oyc_role_name);

    if ($oyc_role instanceof WP_Role) {
        $oyc_role->remove_cap('manage_yardi_connect');
        $oyc_role->remove_cap('edit_yardi_content');
    }
}
