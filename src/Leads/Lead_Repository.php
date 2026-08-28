<?php
/**
 * Reading and writing leads.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Leads;

defined('ABSPATH') || exit;

/**
 * The lead system of record.
 *
 * A submission is written here before any external call is attempted, so the
 * visitor's success message is honest even when every downstream destination is
 * unreachable. Delivery is a separate concern with its own per-destination rows.
 */
final class Lead_Repository {

    /**
     * Leads table.
     */
    private static function table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oyc_leads';
    }

    /**
     * Deliveries table.
     */
    private static function deliveries_table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oyc_lead_deliveries';
    }

    /**
     * Lists leads, newest first.
     *
     * @param  int $limit  Maximum rows.
     * @param  int $offset Offset.
     * @return array<int, array<string, mixed>>
     */
    public static function recent(int $limit = 25, int $offset = 0): array {
        global $wpdb;

        return (array) $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT * FROM ' . self::table() . ' WHERE is_spam = 0 ORDER BY id DESC LIMIT %d OFFSET %d',
                $limit,
                $offset
            ),
            ARRAY_A
        );
    }

    /**
     * Total non-spam lead count.
     */
    public static function count(): int {
        global $wpdb;

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
        return (int) $wpdb->get_var('SELECT COUNT(*) FROM ' . self::table() . ' WHERE is_spam = 0');
    }

    /**
     * Delivery rows for a lead, keyed by destination.
     *
     * @param  int $lead_id Lead id.
     * @return array<string, array<string, mixed>>
     */
    public static function deliveries(int $lead_id): array {
        global $wpdb;

        $rows = (array) $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT * FROM ' . self::deliveries_table() . ' WHERE lead_id = %d',
                $lead_id
            ),
            ARRAY_A
        );

        $out = [];

        foreach ($rows as $row) {
            $out[(string) $row['destination']] = $row;
        }

        return $out;
    }
}
