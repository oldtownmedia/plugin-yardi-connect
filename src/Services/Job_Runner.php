<?php
/**
 * Background job state, backed by Action Scheduler.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Services;

use const OTM\YC\AS_GROUP;

defined('ABSPATH') || exit;

/**
 * Abstraction over Action Scheduler, backed by the oyc_jobs table so progress
 * is pollable by the admin UI.
 *
 * Ported from plugin-site-build-toolkit's Services\Job_Runner, with one fix:
 * there, schedule_next() passed the group as a string literal while the rest of
 * the class used the constant. Deactivation cancels by group, so a literal that
 * drifts from the constant silently leaves follow-up ticks scheduled.
 */
final class Job_Runner {

    /** Statuses a job never ticks again from. */
    public const TERMINAL_STATUSES = ['complete', 'failed', 'cancelled'];

    /**
     * Creates a job row and schedules its first tick.
     *
     * @param string               $type    Job type, for example 'availability_refresh'.
     * @param array<string, mixed> $payload Serializable data the handler needs.
     * @param string               $hook    Action Scheduler hook to fire.
     * @return int New job id.
     */
    public function enqueue(string $type, array $payload, string $hook): int {
        global $wpdb;

        $now = current_time('mysql', true);

        $wpdb->insert(
            $wpdb->prefix . 'oyc_jobs',
            [
                'type'       => $type,
                'status'     => 'pending',
                'progress'   => (string) wp_json_encode(['stage' => 'queued', 'detail' => '', 'percent' => 0]),
                'payload'    => (string) wp_json_encode($payload),
                'hook'       => $hook,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%s', '%s']
        );

        $job_id = (int) $wpdb->insert_id;

        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action($hook, ['job_id' => $job_id], AS_GROUP);
        }

        return $job_id;
    }

    /**
     * Schedules a follow-up tick for an existing job.
     *
     * @param string $hook          Action Scheduler hook to fire.
     * @param int    $job_id        Job id.
     * @param int    $delay_seconds Delay before the next tick.
     */
    public function schedule_next(string $hook, int $job_id, int $delay_seconds = 0): void {
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(
                time() + $delay_seconds,
                $hook,
                ['job_id' => $job_id],
                AS_GROUP
            );
        }
    }

    /**
     * Marks a job cancelled and drops its queued actions.
     *
     * Handlers also re-read is_cancelled() between items, so an action already
     * mid-flight stops at the next item boundary rather than being killed
     * part-way through a write.
     *
     * @param  int $job_id Job id.
     * @return bool False when the job does not exist or already finished.
     */
    public function cancel(int $job_id): bool {
        $job = $this->get_job($job_id);

        if (null === $job || in_array($job['status'], self::TERMINAL_STATUSES, true)) {
            return false;
        }

        $progress           = is_array($job['progress']) ? $job['progress'] : [];
        $progress['stage']  = 'cancelled';
        $progress['detail'] = __('Cancelled.', 'otm-yardi-connect');

        $this->update($job_id, 'cancelled', $progress);

        $hook = (string) ($job['hook'] ?? '');

        if ('' !== $hook && function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions($hook, ['job_id' => $job_id], AS_GROUP);
        }

        return true;
    }

    /**
     * Has this job been cancelled since the current tick started?
     *
     * @param int $job_id Job id.
     */
    public function is_cancelled(int $job_id): bool {
        global $wpdb;

        $status = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT status FROM {$wpdb->prefix}oyc_jobs WHERE id = %d",
                $job_id
            )
        );

        return 'cancelled' === $status;
    }

    /**
     * Updates a job's status and progress blob.
     *
     * @param int                  $job_id   Job id.
     * @param string               $status   New status.
     * @param array<string, mixed> $progress Progress blob read by the status endpoint.
     */
    public function update(int $job_id, string $status, array $progress): void {
        global $wpdb;

        $wpdb->update(
            $wpdb->prefix . 'oyc_jobs',
            [
                'status'     => $status,
                'progress'   => (string) wp_json_encode($progress),
                'updated_at' => current_time('mysql', true),
            ],
            ['id' => $job_id],
            ['%s', '%s', '%s'],
            ['%d']
        );
    }

    /**
     * Persists a job's payload, so a tick can store its offset for the next one.
     *
     * @param int                  $job_id  Job id.
     * @param array<string, mixed> $payload Updated payload.
     */
    public function update_payload(int $job_id, array $payload): void {
        global $wpdb;

        $wpdb->update(
            $wpdb->prefix . 'oyc_jobs',
            [
                'payload'    => (string) wp_json_encode($payload),
                'updated_at' => current_time('mysql', true),
            ],
            ['id' => $job_id],
            ['%s', '%s'],
            ['%d']
        );
    }

    /**
     * Fetches a job, decoding its JSON columns.
     *
     * @param  int $job_id Job id.
     * @return array<string, mixed>|null
     */
    public function get_job(int $job_id): ?array {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$wpdb->prefix}oyc_jobs WHERE id = %d",
                $job_id
            ),
            ARRAY_A
        );

        if (! $row) {
            return null;
        }

        $row['progress'] = json_decode((string) $row['progress'], true) ?: [];
        $row['payload']  = json_decode((string) $row['payload'], true) ?: [];

        return $row;
    }
}
