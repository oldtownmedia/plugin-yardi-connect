<?php
/**
 * Structured activity logging.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Services;

defined('ABSPATH') || exit;

/**
 * Writes and queries the activity log.
 *
 * Ported from plugin-site-build-toolkit's Services\Audit_Logger.
 */
final class Audit_Logger {

    /**
     * Records an event.
     *
     * @param string $context   Area, for example 'sync' or 'leads'.
     * @param string $action    What happened, for example 'run_started'.
     * @param int    $object_id Related post, run or lead id.
     * @param string $detail    Human-readable detail.
     */
    public static function log(string $context, string $action, int $object_id = 0, string $detail = ''): void {
        global $wpdb;

        $wpdb->insert(
            $wpdb->prefix . 'oyc_activity_log',
            [
                'user_id'    => get_current_user_id(),
                'context'    => substr($context, 0, 64),
                'action'     => substr($action, 0, 64),
                'object_id'  => $object_id,
                'detail'     => $detail,
                'ip'         => self::client_ip(),
                'created_at' => current_time('mysql', true),
            ],
            ['%d', '%s', '%s', '%d', '%s', '%s', '%s']
        );
    }

    /**
     * Reads log rows, newest first.
     *
     * @param array{context?: string, action?: string, limit?: int, offset?: int} $args Filters.
     * @return array<int, array<string, mixed>>
     */
    public static function query(array $args = []): array {
        global $wpdb;

        $table = $wpdb->prefix . 'oyc_activity_log';
        $where = ['1=1'];
        $params = [];

        if (! empty($args['context'])) {
            $where[]  = 'context = %s';
            $params[] = $args['context'];
        }

        if (! empty($args['action'])) {
            $where[]  = 'action = %s';
            $params[] = $args['action'];
        }

        $params[] = (int) ($args['limit'] ?? 50);
        $params[] = (int) ($args['offset'] ?? 0);

        $sql = 'SELECT * FROM ' . $table
            . ' WHERE ' . implode(' AND ', $where)
            . ' ORDER BY id DESC LIMIT %d OFFSET %d';

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is internal, values are prepared.
        return (array) $wpdb->get_results($wpdb->prepare($sql, $params), ARRAY_A);
    }

    /**
     * Counts log rows matching a context.
     *
     * @param string $context Area filter, or empty for all.
     */
    public static function count(string $context = ''): int {
        global $wpdb;

        $table = $wpdb->prefix . 'oyc_activity_log';

        if ('' === $context) {
            // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- internal table name.
            return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . $table);
        }

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- internal table name.
        return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . $table . ' WHERE context = %s', $context));
    }

    /**
     * Best-effort client IP, validated at every step.
     */
    private static function client_ip(): string {
        $candidates = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        ];

        foreach ($candidates as $key) {
            if (empty($_SERVER[$key])) {
                continue;
            }

            $raw = sanitize_text_field(wp_unslash((string) $_SERVER[$key]));

            // X-Forwarded-For may be a chain; the client is the first entry.
            foreach (explode(',', $raw) as $candidate) {
                $candidate = trim($candidate);

                if (filter_var($candidate, FILTER_VALIDATE_IP)) {
                    return $candidate;
                }
            }
        }

        return '';
    }
}
