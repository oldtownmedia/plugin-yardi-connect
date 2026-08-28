<?php
/**
 * Adapter registry and resolution.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources;

use OTM\YC\Sources\Fixture\Fixture_Adapter;

defined('ABSPATH') || exit;

/**
 * Holds the available sources and resolves the configured one.
 */
final class Source_Registry {

    /** Option holding the selected source id. */
    public const OPTION = 'oyc_source';

    /**
     * Cached adapter instances.
     *
     * @var array<string, Source_Adapter>|null
     */
    private static ?array $adapters = null;

    /**
     * All registered adapters, keyed by id.
     *
     * @return array<string, Source_Adapter>
     */
    public static function all(): array {
        if (null === self::$adapters) {
            $adapters = [];

            foreach ([new Fixture_Adapter()] as $adapter) {
                $adapters[$adapter->get_id()] = $adapter;
            }

            /**
             * Filters the registered data sources.
             *
             * A second property management system is added here and nowhere
             * else: scheduling, credentials and cleanup all iterate this list.
             *
             * @param array<string, Source_Adapter> $adapters Adapters keyed by id.
             */
            self::$adapters = apply_filters('oyc_source_adapters', $adapters);
        }

        return self::$adapters;
    }

    /**
     * Returns an adapter by id, or null.
     *
     * @param string $id Adapter id.
     */
    public static function get(string $id): ?Source_Adapter {
        return self::all()[$id] ?? null;
    }

    /**
     * The currently selected adapter, or null when none is chosen.
     */
    public static function active(): ?Source_Adapter {
        $id = (string) get_option(self::OPTION, '');

        return '' === $id ? null : self::get($id);
    }

    /**
     * Id of the selected source, or an empty string.
     */
    public static function active_id(): string {
        return (string) get_option(self::OPTION, '');
    }
}
