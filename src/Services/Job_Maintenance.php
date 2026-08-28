<?php
/**
 * Housekeeping for background jobs: stall detection and retention.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Services;

use const OTM\YC\AS_GROUP;

defined('ABSPATH') || exit;

/**
 * Recurring sweep that fails stalled jobs and purges expired history.
 *
 * Ported from plugin-site-build-toolkit's Services\Job_Maintenance.
 */
final class Job_Maintenance {

    /** Action Scheduler hook for the sweep. */
    public const HOOK = 'oyc_job_maintenance';

    public const OPTION_RETENTION_DAYS = 'oyc_retention_days';
    public const OPTION_STALL_MINUTES  = 'oyc_job_stall_minutes';

    /** Days of run, item and log history kept. Leads have their own, longer setting. */
    public const DEFAULT_RETENTION_DAYS = 90;

    /** Minutes a running job may go without reporting progress before it is failed. */
    public const DEFAULT_STALL_MINUTES = 30;

    /**
     * Pending jobs get a far longer grace period than running ones.
     *
     * A running job has demonstrably started ticking, so a long silence means it
     * died. A pending one may simply be waiting for Action Scheduler to be
     * pumped, and on a low-traffic or staging site where WP-Cron only fires on a
     * visit that can legitimately take hours.
     */
    private const PENDING_GRACE_MULTIPLIER = 8;

    /** Sweep interval in seconds. */
    private const INTERVAL = 900;

    /**
     * Registers the sweep callback.
     */
    public static function register_hooks(): void {
        add_action(self::HOOK, [self::class, 'run']);
    }

    /**
     * Schedules the recurring sweep if it is not already scheduled.
     */
    public static function schedule(): void {
        if (! function_exists('as_has_scheduled_action') || ! function_exists('as_schedule_recurring_action')) {
            return;
        }

        if (as_has_scheduled_action(self::HOOK, [], AS_GROUP)) {
            return;
        }

        as_schedule_recurring_action(time() + self::INTERVAL, self::INTERVAL, self::HOOK, [], AS_GROUP);
    }

    /**
     * Runs the sweep.
     */
    public static function run(): void {
        self::sweep_stalled();
        self::purge_expired();
    }

    /**
     * Retention window in days.
     */
    public static function get_retention_days(): int {
        return max(1, (int) get_option(self::OPTION_RETENTION_DAYS, self::DEFAULT_RETENTION_DAYS));
    }

    /**
     * Stall timeout in minutes.
     */
    public static function get_stall_minutes(): int {
        return max(5, (int) get_option(self::OPTION_STALL_MINUTES, self::DEFAULT_STALL_MINUTES));
    }

    /**
     * Fails jobs that stopped reporting progress.
     *
     * This is the server-side backstop that stops the admin progress bar from
     * spinning forever when a job dies quietly.
     *
     * @return int Number of jobs marked failed.
     */
    public static function sweep_stalled(): int {
        global $wpdb;

        $minutes = self::get_stall_minutes();

        $running_cutoff = gmdate('Y-m-d H:i:s', time() - ($minutes * MINUTE_IN_SECONDS));
        $pending_cutoff = gmdate('Y-m-d H:i:s', time() - ($minutes * self::PENDING_GRACE_MULTIPLIER * MINUTE_IN_SECONDS));

        $stalled = $wpdb->get_results(
            $wpdb->prepare(
                "SELECT id, type, payload FROM {$wpdb->prefix}oyc_jobs
                 WHERE (status = 'running' AND updated_at < %s)
                    OR (status = 'pending' AND updated_at < %s)",
                $running_cutoff,
                $pending_cutoff
            ),
            ARRAY_A
        ) ?: [];

        if ([] === $stalled) {
            return 0;
        }

        $detail = sprintf(
            /* translators: %d: number of minutes. */
            __('Stopped responding. No progress for over %d minutes, so the job was marked failed.', 'otm-yardi-connect'),
            $minutes
        );

        $runner = new Job_Runner();

        foreach ($stalled as $job) {
            $runner->update((int) $job['id'], 'failed', [
                'stage'   => 'failed',
                'detail'  => $detail,
                'percent' => 100,
            ]);

            // Reflect the failure on the owning run, or the screen shows a
            // failed job attached to a run still claiming to be running.
            $payload = json_decode((string) $job['payload'], true);
            $run_id  = is_array($payload) ? (int) ($payload['run_id'] ?? 0) : 0;

            if ($run_id > 0) {
                $wpdb->update(
                    $wpdb->prefix . 'oyc_sync_runs',
                    [
                        'status'       => 'failed',
                        'summary'      => $detail,
                        'completed_at' => current_time('mysql', true),
                    ],
                    ['id' => $run_id],
                    ['%s', '%s', '%s'],
                    ['%d']
                );
            }

            Audit_Logger::log(
                'jobs',
                'job_stalled',
                (int) $job['id'],
                sprintf(
                    /* translators: 1: job id, 2: job type. */
                    __('Job #%1$d (%2$s) marked failed after no progress.', 'otm-yardi-connect'),
                    (int) $job['id'],
                    (string) $job['type']
                )
            );
        }

        return count($stalled);
    }

    /**
     * Deletes history older than the retention window.
     *
     * Child rows go first, via a join on the parent, so a purge can never leave
     * orphaned items behind.
     *
     * @return array<string, int> Rows deleted per table.
     */
    public static function purge_expired(): array {
        global $wpdb;

        $cutoff  = gmdate('Y-m-d H:i:s', time() - (self::get_retention_days() * DAY_IN_SECONDS));
        $deleted = [];

        $items = $wpdb->prefix . 'oyc_sync_items';
        $runs  = $wpdb->prefix . 'oyc_sync_runs';

        $deleted['sync_items'] = (int) $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table names.
                "DELETE i FROM {$items} i INNER JOIN {$runs} r ON r.id = i.run_id WHERE r.created_at < %s",
                $cutoff
            )
        );

        $deleted['sync_runs'] = (int) $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
            $wpdb->prepare("DELETE FROM {$runs} WHERE created_at < %s", $cutoff)
        );

        $jobs = $wpdb->prefix . 'oyc_jobs';

        $deleted['jobs'] = (int) $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                "DELETE FROM {$jobs} WHERE created_at < %s AND status IN ('complete', 'failed', 'cancelled')",
                $cutoff
            )
        );

        $log = $wpdb->prefix . 'oyc_activity_log';

        $deleted['activity_log'] = (int) $wpdb->query(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
            $wpdb->prepare("DELETE FROM {$log} WHERE created_at < %s", $cutoff)
        );

        /*
         * Leads are deliberately not purged here. They are the system of record
         * for a real person's inquiry, and their retention is a separate,
         * explicit setting that defaults to keeping them forever.
         */

        return $deleted;
    }
}
