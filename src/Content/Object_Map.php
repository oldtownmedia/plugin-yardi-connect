<?php
/**
 * The identity store mapping source records to WordPress posts.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Content;

defined('ABSPATH') || exit;

/**
 * Resolves a (type, source, external id) triple to a post id.
 *
 * This exists because wp_postmeta cannot express a two-column unique
 * constraint. Identity by meta_query is a convention that nothing enforces, so
 * a race or a partial failure quietly mints a second property and every later
 * sync updates the wrong one. The unique index here makes that impossible: the
 * duplicate insert fails at the database instead.
 */
final class Object_Map {

    /**
     * Table name.
     */
    private static function table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oyc_object_map';
    }

    /**
     * Finds the post id for a source record, or null.
     *
     * @param string $type        property, floorplan or unit.
     * @param string $source      Adapter id.
     * @param string $external_id The source system's identifier.
     */
    public static function resolve(string $type, string $source, string $external_id): ?int {
        global $wpdb;

        $id = $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT post_id FROM ' . self::table() . ' WHERE object_type = %s AND source = %s AND external_id = %s',
                $type,
                $source,
                $external_id
            )
        );

        return null === $id ? null : (int) $id;
    }

    /**
     * Records or refreshes a mapping.
     *
     * @param string $type           property, floorplan or unit.
     * @param string $source         Adapter id.
     * @param string $external_id    The source system's identifier.
     * @param int    $post_id        WordPress post id.
     * @param int    $parent_post_id Parent post id, zero for a property.
     * @param string $payload_hash   Hash of the normalized record.
     */
    public static function put(
        string $type,
        string $source,
        string $external_id,
        int $post_id,
        int $parent_post_id = 0,
        string $payload_hash = ''
    ): void {
        global $wpdb;

        $now = current_time('mysql', true);

        $existing = self::resolve($type, $source, $external_id);

        if (null === $existing) {
            $wpdb->insert(
                self::table(),
                [
                    'object_type'    => $type,
                    'source'         => $source,
                    'external_id'    => $external_id,
                    'post_id'        => $post_id,
                    'parent_post_id' => $parent_post_id,
                    'payload_hash'   => $payload_hash,
                    'missing_runs'   => 0,
                    'first_seen_at'  => $now,
                    'last_seen_at'   => $now,
                ],
                ['%s', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%s']
            );

            return;
        }

        $wpdb->update(
            self::table(),
            [
                'post_id'        => $post_id,
                'parent_post_id' => $parent_post_id,
                'payload_hash'   => $payload_hash,
                'missing_runs'   => 0,
                'last_seen_at'   => $now,
            ],
            [
                'object_type' => $type,
                'source'      => $source,
                'external_id' => $external_id,
            ],
            ['%d', '%d', '%s', '%d', '%s'],
            ['%s', '%s', '%s']
        );
    }

    /**
     * Returns the stored hash for a record, or an empty string.
     *
     * @param string $type        Object type.
     * @param string $source      Adapter id.
     * @param string $external_id Source identifier.
     */
    public static function hash(string $type, string $source, string $external_id): string {
        global $wpdb;

        return (string) $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT payload_hash FROM ' . self::table() . ' WHERE object_type = %s AND source = %s AND external_id = %s',
                $type,
                $source,
                $external_id
            )
        );
    }

    /**
     * Counts mapped records of a type.
     *
     * @param string $type   Object type.
     * @param int    $parent_id Optional parent post id filter.
     */
    public static function count(string $type, int $parent_id = 0): int {
        global $wpdb;

        if ($parent_id > 0) {
            return (int) $wpdb->get_var(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                    'SELECT COUNT(*) FROM ' . self::table() . ' WHERE object_type = %s AND parent_post_id = %d',
                    $type,
                    $parent_id
                )
            );
        }

        return (int) $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT COUNT(*) FROM ' . self::table() . ' WHERE object_type = %s',
                $type
            )
        );
    }

    /**
     * Marks records of a type under a parent as seen or missing.
     *
     * Only ever called after an authoritative response. A record absent from a
     * response we could not trust must not be counted as missing, or a flaky
     * API slowly drafts a client's entire inventory.
     *
     * @param  string             $type     Object type.
     * @param  string             $source   Adapter id.
     * @param  int                $parent_id Parent post id.
     * @param  array<int, string> $seen_ids External ids present in the response.
     * @return array<int, int> Post ids that were missing this run.
     */
    public static function mark_missing(string $type, string $source, int $parent_id, array $seen_ids): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT id, post_id, external_id FROM ' . self::table() . ' WHERE object_type = %s AND source = %s AND parent_post_id = %d',
                $type,
                $source,
                $parent_id
            ),
            ARRAY_A
        ) ?: [];

        $missing = [];

        foreach ($rows as $row) {
            if (in_array((string) $row['external_id'], $seen_ids, true)) {
                continue;
            }

            $wpdb->query(
                $wpdb->prepare(
                    // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                    'UPDATE ' . self::table() . ' SET missing_runs = missing_runs + 1 WHERE id = %d',
                    (int) $row['id']
                )
            );

            $missing[] = (int) $row['post_id'];
        }

        return $missing;
    }

    /**
     * Removes a mapping. Used only when a post is deleted by a human.
     *
     * @param int $post_id Post id.
     */
    public static function forget(int $post_id): void {
        global $wpdb;

        $wpdb->delete(self::table(), ['post_id' => $post_id], ['%d']);
    }
}
