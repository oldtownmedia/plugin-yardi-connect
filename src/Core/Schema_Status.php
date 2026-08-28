<?php
/**
 * Reports whether the plugin's tables actually exist.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Core;

defined('ABSPATH') || exit;

/**
 * Checks the installed schema against what the installer should have created.
 *
 * Activation running without a fatal error is not proof that eleven dbDelta
 * statements succeeded: dbDelta swallows problems, so a table can quietly fail
 * to be created and the failure only surfaces much later as a confusing write
 * error. This makes the answer visible on the hub instead.
 */
final class Schema_Status {

    /**
     * Table suffixes the installer creates, without the WordPress prefix.
     *
     * @var array<int, string>
     */
    private const TABLES = [
        'oyc_jobs',
        'oyc_activity_log',
        'oyc_sync_runs',
        'oyc_sync_items',
        'oyc_object_map',
        'oyc_endpoint_state',
        'oyc_fees',
        'oyc_media_map',
        'oyc_slug_history',
        'oyc_leads',
        'oyc_lead_deliveries',
    ];

    /**
     * Returns the tables the installer expects but the database does not have.
     *
     * @return array<int, string> Fully prefixed table names, empty when healthy.
     */
    public static function missing_tables(): array {
        global $wpdb;

        $missing = [];

        foreach (self::TABLES as $suffix) {
            $table = $wpdb->prefix . $suffix;

            $found = $wpdb->get_var(
                $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))
            );

            if ($table !== $found) {
                $missing[] = $table;
            }
        }

        return $missing;
    }

    /**
     * Total number of tables the plugin expects.
     */
    public static function expected_count(): int {
        return count(self::TABLES);
    }

    /**
     * Is Action Scheduler loaded and usable?
     *
     * Without it nothing schedules, so a sync would appear to start and then
     * silently never run.
     */
    public static function has_action_scheduler(): bool {
        return function_exists('as_enqueue_async_action') && function_exists('as_schedule_recurring_action');
    }
}
