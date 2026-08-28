<?php
/**
 * Content type and taxonomy registration.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Content;

defined('ABSPATH') || exit;

/**
 * Registers the property, floor plan, unit and special content types.
 */
final class Post_Types {

    public const PROPERTY  = 'oyc_property';
    public const FLOORPLAN = 'oyc_floorplan';
    public const UNIT      = 'oyc_unit';
    public const SPECIAL   = 'oyc_special';

    public const TAX_AMENITY  = 'oyc_amenity';
    public const TAX_MARKET   = 'oyc_market';

    /**
     * Hooks registration onto init.
     */
    public static function register_hooks(): void {
        add_action('init', [self::class, 'register'], 20);
    }

    /**
     * Registers everything.
     *
     * Note the 'custom-fields' support on each type. WordPress refuses to
     * expose registered meta over the REST API without it, no matter what
     * register_post_meta() declares, and Divi's dynamic content reads the same
     * surface. Leaving it off silently produces a REST response with no meta
     * key at all, which looks like the sync failed to write anything.
     */
    public static function register(): void {
        register_post_type(self::PROPERTY, [
            'labels'       => self::labels(__('Property', 'otm-yardi-connect'), __('Properties', 'otm-yardi-connect')),
            'public'       => true,
            'has_archive'  => true,
            'menu_icon'    => 'dashicons-building',
            'show_in_menu' => false,
            'show_in_rest' => true,
            'supports'     => ['title', 'editor', 'thumbnail', 'excerpt', 'revisions', 'page-attributes', 'custom-fields'],
            'rewrite'      => ['slug' => 'properties', 'with_front' => false],
        ]);

        register_post_type(self::FLOORPLAN, [
            'labels'       => self::labels(__('Floor plan', 'otm-yardi-connect'), __('Floor plans', 'otm-yardi-connect')),
            'public'       => true,
            'has_archive'  => true,
            'show_in_menu' => false,
            'show_in_rest' => true,
            'supports'     => ['title', 'editor', 'thumbnail', 'excerpt', 'revisions', 'page-attributes', 'custom-fields'],
            'rewrite'      => ['slug' => 'floor-plans', 'with_front' => false],
        ]);

        /*
         * Units are not publicly queryable in v1.
         *
         * A portfolio turns over units in days, so publishing a page per unit
         * means indexing a large number of thin pages that are stale within a
         * week. That is an SEO liability rather than an asset. Units still get
         * a full editing UI, and they render inside floor plan and property
         * templates; they simply do not get URLs of their own yet.
         */
        register_post_type(self::UNIT, [
            'labels'              => self::labels(__('Unit', 'otm-yardi-connect'), __('Units', 'otm-yardi-connect')),
            'public'              => false,
            'publicly_queryable'  => false,
            'exclude_from_search' => true,
            'show_ui'             => true,
            'show_in_menu'        => false,
            'show_in_rest'        => true,
            'has_archive'         => false,
            'rewrite'             => false,
            'supports'            => ['title', 'page-attributes', 'custom-fields'],
        ]);

        register_post_type(self::SPECIAL, [
            'labels'       => self::labels(__('Special', 'otm-yardi-connect'), __('Specials', 'otm-yardi-connect')),
            'public'       => false,
            'show_ui'      => true,
            'show_in_menu' => false,
            'show_in_rest' => true,
            'supports'     => ['title', 'editor'],
        ]);

        register_taxonomy(self::TAX_AMENITY, [self::PROPERTY, self::FLOORPLAN, self::UNIT], [
            'labels'            => self::labels(__('Amenity', 'otm-yardi-connect'), __('Amenities', 'otm-yardi-connect')),
            'hierarchical'      => true,
            'show_admin_column' => true,
            'show_in_rest'      => true,
            'public'            => true,
            'rewrite'           => ['slug' => 'amenity'],
        ]);

        register_taxonomy(self::TAX_MARKET, [self::PROPERTY], [
            'labels'            => self::labels(__('Market', 'otm-yardi-connect'), __('Markets', 'otm-yardi-connect')),
            'hierarchical'      => true,
            'show_admin_column' => true,
            'show_in_rest'      => true,
            'public'            => true,
            'rewrite'           => ['slug' => 'market'],
        ]);

        Meta::register();
    }

    /**
     * Builds a standard label set.
     *
     * @param  string $singular Singular name.
     * @param  string $plural   Plural name.
     * @return array<string, string>
     */
    private static function labels(string $singular, string $plural): array {
        return [
            'name'          => $plural,
            'singular_name' => $singular,
            'menu_name'     => $plural,
            'add_new_item'  => sprintf(
                /* translators: %s: singular content type name. */
                __('Add %s', 'otm-yardi-connect'),
                $singular
            ),
            'edit_item'     => sprintf(
                /* translators: %s: singular content type name. */
                __('Edit %s', 'otm-yardi-connect'),
                $singular
            ),
            'search_items'  => sprintf(
                /* translators: %s: plural content type name. */
                __('Search %s', 'otm-yardi-connect'),
                $plural
            ),
            'not_found'     => sprintf(
                /* translators: %s: plural content type name, lower case. */
                __('No %s found.', 'otm-yardi-connect'),
                strtolower($plural)
            ),
        ];
    }

    /**
     * All content types this plugin owns.
     *
     * @return array<int, string>
     */
    public static function all(): array {
        return [self::PROPERTY, self::FLOORPLAN, self::UNIT, self::SPECIAL];
    }
}
