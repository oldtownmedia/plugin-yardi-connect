<?php
/**
 * Post meta keys and their registration.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Content;

use const OTM\YC\META_PREFIX;

defined('ABSPATH') || exit;

/**
 * Declares every meta key the plugin owns.
 *
 * Keys are prefixed and underscore-led so they stay out of the custom fields UI
 * and cannot collide with a theme or another plugin. The reference product uses
 * bare keys like "address" and "property_id" on a shared table, which is a live
 * collision risk.
 */
final class Meta {

    /** Where a record came from: an adapter id, or "manual". */
    public const SOURCE = META_PREFIX . 'source';

    /** The source system's own identifier for this record. */
    public const EXTERNAL_ID = META_PREFIX . 'external_id';

    /** Denormalized property post id on floor plans and units, for one-hop queries. */
    public const PROPERTY_ID = META_PREFIX . 'property_id';

    /** Field keys the editor has claimed. Sync will not overwrite these. */
    public const LOCKED_FIELDS = META_PREFIX . 'locked_fields';

    /** Hash of the normalized record, for change detection. */
    public const PAYLOAD_HASH = META_PREFIX . 'payload_hash';

    /**
     * Scalar meta registered with the REST API and a sanitizer.
     *
     * Shape: key => [type, post types].
     *
     * @return array<string, array{0: string, 1: array<int, string>}>
     */
    public static function schema(): array {
        $p  = Post_Types::PROPERTY;
        $f  = Post_Types::FLOORPLAN;
        $u  = Post_Types::UNIT;
        $fu = [$f, $u];

        return [
            self::SOURCE                             => ['string', [$p, $f, $u]],
            self::EXTERNAL_ID                        => ['string', [$p, $f, $u]],
            self::PROPERTY_ID                        => ['integer', $fu],
            self::PAYLOAD_HASH                       => ['string', [$p, $f, $u]],

            // Property.
            META_PREFIX . 'address'                  => ['string', [$p]],
            META_PREFIX . 'city'                     => ['string', [$p]],
            META_PREFIX . 'state'                    => ['string', [$p]],
            META_PREFIX . 'postal_code'              => ['string', [$p]],
            META_PREFIX . 'latitude'                 => ['number', [$p]],
            META_PREFIX . 'longitude'                => ['number', [$p]],
            META_PREFIX . 'phone'                    => ['string', [$p]],
            META_PREFIX . 'email'                    => ['string', [$p]],
            META_PREFIX . 'website_url'              => ['string', [$p]],
            META_PREFIX . 'property_code'            => ['string', [$p]],

            // Floor plan and unit shared shape.
            META_PREFIX . 'beds'                     => ['number', $fu],
            META_PREFIX . 'baths'                    => ['number', $fu],
            META_PREFIX . 'rent_min'                 => ['integer', $fu],
            META_PREFIX . 'rent_max'                 => ['integer', $fu],
            META_PREFIX . 'sqft_min'                 => ['integer', $fu],
            META_PREFIX . 'sqft_max'                 => ['integer', $fu],
            META_PREFIX . 'deposit'                  => ['integer', $fu],
            META_PREFIX . 'available_on'             => ['string', $fu],
            META_PREFIX . 'available_count'          => ['integer', [$f]],
            META_PREFIX . 'available_count_reported' => ['integer', [$f]],
            META_PREFIX . 'has_specials'             => ['boolean', $fu],
            META_PREFIX . 'specials_text'            => ['string', $fu],
            META_PREFIX . 'apply_url'                => ['string', $fu],

            // Unit only.
            META_PREFIX . 'unit_number'              => ['string', [$u]],
            META_PREFIX . 'building'                 => ['string', [$u]],
            META_PREFIX . 'floor'                    => ['string', [$u]],
            META_PREFIX . 'status'                   => ['string', [$u]],
            META_PREFIX . 'floorplan_external_id'    => ['string', [$u]],
        ];
    }

    /**
     * Registers every key with WordPress.
     */
    public static function register(): void {
        foreach (self::schema() as $key => [$type, $post_types]) {
            foreach ($post_types as $post_type) {
                register_post_meta($post_type, $key, [
                    'type'              => $type,
                    'single'            => true,
                    'show_in_rest'      => true,
                    'sanitize_callback' => self::sanitizer($type),
                    'auth_callback'     => static fn(): bool => current_user_can('edit_posts'),
                ]);
            }
        }

        foreach ([Post_Types::PROPERTY, Post_Types::FLOORPLAN, Post_Types::UNIT] as $post_type) {
            register_post_meta($post_type, self::LOCKED_FIELDS, [
                'type'          => 'array',
                'single'        => true,
                'show_in_rest'  => ['schema' => ['items' => ['type' => 'string']]],
                'auth_callback' => static fn(): bool => current_user_can('edit_posts'),
            ]);
        }
    }

    /**
     * Returns a sanitizer for a declared type.
     *
     * @param  string $type Declared meta type.
     * @return callable
     */
    private static function sanitizer(string $type): callable {
        return match ($type) {
            'integer' => static fn($v): int => (int) $v,
            'number'  => static fn($v): float => (float) $v,
            'boolean' => static fn($v): bool => (bool) $v,
            default   => static fn($v): string => sanitize_text_field((string) $v),
        };
    }
}
