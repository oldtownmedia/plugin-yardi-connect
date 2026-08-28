<?php
/**
 * Creating, updating and reading sync runs.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sync;

defined('ABSPATH') || exit;

/**
 * A run is one sync invocation; an item is one step within it.
 */
final class Run_Manager {

    /**
     * Runs table.
     */
    private static function runs(): string {
        global $wpdb;

        return $wpdb->prefix . 'oyc_sync_runs';
    }

    /**
     * Items table.
     */
    private static function items(): string {
        global $wpdb;

        return $wpdb->prefix . 'oyc_sync_items';
    }

    /**
     * Opens a run.
     *
     * @param  string              $type    full_import or availability_refresh.
     * @param  string              $trigger manual or schedule.
     * @param  array<string,mixed> $scope  What the run covers.
     * @param  int                 $steps   Total planned steps.
     * @return int Run id.
     */
    public static function open(string $type, string $trigger, array $scope, int $steps): int {
        global $wpdb;

        $wpdb->insert(
            self::runs(),
            [
                'type'           => $type,
                'trigger_source' => $trigger,
                'scope'          => (string) wp_json_encode($scope),
                'status'         => 'running',
                'total_steps'    => $steps,
                'created_by'     => get_current_user_id(),
                'created_at'     => current_time('mysql', true),
                'started_at'     => current_time('mysql', true),
                'summary'        => '',
            ],
            ['%s', '%s', '%s', '%s', '%d', '%d', '%s', '%s', '%s']
        );

        return (int) $wpdb->insert_id;
    }

    /**
     * Records one step's outcome.
     *
     * @param int                  $run_id  Run id.
     * @param array<string, mixed> $fields  Item columns.
     */
    public static function add_item(int $run_id, array $fields): void {
        global $wpdb;

        $wpdb->insert(
            self::items(),
            array_merge(
                [
                    'run_id'     => $run_id,
                    'phase'      => 'fetch',
                    'status'     => 'pending',
                    'message'    => '',
                    'error_code' => '',
                    'payload'    => '',
                    'previous'   => '',
                    'created_at' => current_time('mysql', true),
                ],
                $fields
            )
        );
    }

    /**
     * Applies counter deltas and progress to a run.
     *
     * @param int                $run_id Run id.
     * @param array<string, int> $deltas Column to increment.
     */
    public static function bump(int $run_id, array $deltas): void {
        global $wpdb;

        $allowed = ['processed_steps', 'ok_count', 'unchanged_count', 'skipped_count', 'error_count', 'media_count'];
        $sets    = [];

        foreach ($deltas as $column => $amount) {
            if (! in_array($column, $allowed, true) || 0 === $amount) {
                continue;
            }

            $sets[] = sprintf('%s = %s + %d', $column, $column, (int) $amount);
        }

        if ([] === $sets) {
            return;
        }

        $wpdb->query(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- column list is whitelisted above.
                'UPDATE ' . self::runs() . ' SET ' . implode(', ', $sets) . ' WHERE id = %d',
                $run_id
            )
        );
    }

    /**
     * Closes a run.
     *
     * @param int    $run_id  Run id.
     * @param string $status  complete, failed or cancelled.
     * @param string $summary One sentence describing the outcome.
     * @param bool   $delete_safe Was every response authoritative.
     */
    public static function close(int $run_id, string $status, string $summary, bool $delete_safe = true): void {
        global $wpdb;

        $wpdb->update(
            self::runs(),
            [
                'status'          => $status,
                'summary'         => $summary,
                'delete_safe_all' => $delete_safe ? 1 : 0,
                'completed_at'    => current_time('mysql', true),
            ],
            ['id' => $run_id],
            ['%s', '%s', '%d', '%s'],
            ['%d']
        );
    }

    /**
     * Reads one run.
     *
     * @param  int $run_id Run id.
     * @return array<string, mixed>|null
     */
    public static function get(int $run_id): ?array {
        global $wpdb;

        $row = $wpdb->get_row(
            // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
            $wpdb->prepare('SELECT * FROM ' . self::runs() . ' WHERE id = %d', $run_id),
            ARRAY_A
        );

        return is_array($row) ? $row : null;
    }

    /**
     * Lists runs, newest first.
     *
     * @param  int $limit  Maximum rows.
     * @param  int $offset Offset.
     * @return array<int, array<string, mixed>>
     */
    public static function recent(int $limit = 20, int $offset = 0): array {
        global $wpdb;

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT * FROM ' . self::runs() . ' ORDER BY id DESC LIMIT %d OFFSET %d',
                $limit,
                $offset
            ),
            ARRAY_A
        );
    }

    /**
     * Total run count.
     */
    public static function count(): int {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::runs());
    }

    /**
     * Items belonging to a run.
     *
     * @param  int $run_id Run id.
     * @return array<int, array<string, mixed>>
     */
    public static function items_for(int $run_id): array {
        global $wpdb;

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT * FROM ' . self::items() . ' WHERE run_id = %d ORDER BY id ASC',
                $run_id
            ),
            ARRAY_A
        );
    }

    /**
     * The most recent run, or null.
     *
     * @return array<string, mixed>|null
     */
    public static function latest(): ?array {
        $rows = self::recent(1);

        return $rows[0] ?? null;
    }
}
