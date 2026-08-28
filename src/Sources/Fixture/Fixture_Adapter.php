<?php
/**
 * Source adapter that replays recorded payloads.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources\Fixture;

use OTM\YC\Sources\Capability;
use OTM\YC\Sources\Dto\Floorplan_DTO;
use OTM\YC\Sources\Dto\Property_DTO;
use OTM\YC\Sources\Dto\Unit_DTO;
use OTM\YC\Sources\Fetch_Result;
use OTM\YC\Sources\Normalize;
use OTM\YC\Sources\Source_Adapter;

use const OTM\YC\PLUGIN_DIR;

defined('ABSPATH') || exit;

/**
 * Replays recorded RentCafe-shaped payloads through the real parsing chain.
 *
 * This is not a test double. It reads raw recorded bytes and pushes them
 * through exactly the mappers and reconciliation the live adapter will use, so
 * exercising it exercises the code that will one day face Yardi. That is what
 * makes it possible to build and verify the entire plugin before a vendor
 * partnership exists, and what makes the eventual switch to live credentials a
 * change of one class rather than a rewrite.
 */
final class Fixture_Adapter implements Source_Adapter {

    /** Option holding the chosen fixture scenario. */
    public const OPTION_SCENARIO = 'oyc_fixture_scenario';

    /**
     * Adapter id, stored on every record this source creates.
     */
    public function get_id(): string {
        return 'fixture';
    }

    /**
     * Human label.
     */
    public function get_label(): string {
        return __('Sample data (fixtures)', 'otm-yardi-connect');
    }

    /**
     * Fixtures cover the read path only; there is nothing to send a lead to.
     *
     * @param Capability $capability Capability to check.
     */
    public function supports(Capability $capability): bool {
        return in_array(
            $capability,
            [Capability::PROPERTY, Capability::FLOORPLANS, Capability::UNITS, Capability::IMAGES, Capability::AMENITIES],
            true
        );
    }

    /**
     * Fixtures need no credentials.
     */
    public function is_configured(): bool {
        return true;
    }

    /**
     * Reports what the fixture set contains.
     */
    public function test_connection(): Fetch_Result {
        $properties = $this->read('properties');

        if (! is_array($properties['properties'] ?? null)) {
            return Fetch_Result::failure(
                'fixtures_missing',
                __('The sample data files could not be read. Reinstall the plugin from a release zip.', 'otm-yardi-connect')
            );
        }

        $names = array_map(
            static fn(array $p): string => (string) ($p['name'] ?? $p['propertyId'] ?? ''),
            $properties['properties']
        );

        return Fetch_Result::success([], [
            'message'    => sprintf(
                /* translators: %d: number of properties. */
                _n(
                    'Sample data loaded. %d property is available.',
                    'Sample data loaded. %d properties are available.',
                    count($names),
                    'otm-yardi-connect'
                ),
                count($names)
            ),
            'properties' => $names,
        ]);
    }

    /**
     * Lists the properties in the fixture set.
     */
    public function discover_properties(): Fetch_Result {
        $raw = $this->read('properties');

        if (! is_array($raw['properties'] ?? null)) {
            return Fetch_Result::failure('fixtures_missing', __('Sample data could not be read.', 'otm-yardi-connect'));
        }

        return Fetch_Result::success(array_map(
            fn(array $node): Property_DTO => $this->map_property($node),
            $raw['properties']
        ));
    }

    /**
     * Fetches one property.
     *
     * @param string $code Property code.
     */
    public function fetch_property(string $code): Fetch_Result {
        $raw = $this->read('properties');

        foreach (($raw['properties'] ?? []) as $node) {
            if ((string) ($node['propertyId'] ?? '') === $code) {
                return Fetch_Result::success([$this->map_property($node)]);
            }
        }

        /*
         * No match is an empty response, not a failure, and specifically not
         * delete authority. A real property that is simply not attached to the
         * token answers exactly this way.
         */
        return Fetch_Result::empty_response();
    }

    /**
     * Fetches a property's floor plans, reconciled against its units.
     *
     * @param string $code Property code.
     */
    public function fetch_floorplans(string $code): Fetch_Result {
        $raw = $this->read('floorplans');

        if (! is_array($raw['floorplans'] ?? null)) {
            return Fetch_Result::empty_response();
        }

        $plans = [];

        foreach ($raw['floorplans'] as $node) {
            if ((string) ($node['propertyId'] ?? '') !== $code) {
                continue;
            }

            $plans[] = $this->map_floorplan($node);
        }

        $units = $this->units_for($code);

        [$reconciled, $discrepancies] = Normalize::reconcile_floorplans($plans, $units);

        return Fetch_Result::success($reconciled, ['discrepancies' => $discrepancies]);
    }

    /**
     * Fetches a property's units.
     *
     * @param string $code Property code.
     */
    public function fetch_units(string $code): Fetch_Result {
        return Fetch_Result::success($this->units_for($code));
    }

    /**
     * Reads and maps units for one property.
     *
     * @param  string $code Property code.
     * @return array<int, Unit_DTO>
     */
    private function units_for(string $code): array {
        $raw   = $this->read('units');
        $units = [];

        foreach (($raw['apartmentAvailabilities'] ?? []) as $node) {
            if ((string) ($node['propertyId'] ?? '') !== $code) {
                continue;
            }

            $units[] = $this->map_unit($node);
        }

        return $units;
    }

    /**
     * Maps a raw property node.
     *
     * @param array<string, mixed> $node Raw record.
     */
    private function map_property(array $node): Property_DTO {
        return new Property_DTO(
            (string) ($node['propertyId'] ?? ''),
            (string) ($node['name'] ?? ''),
            (string) ($node['description'] ?? ''),
            (string) ($node['address'] ?? ''),
            (string) ($node['city'] ?? ''),
            (string) ($node['state'] ?? ''),
            (string) ($node['zipcode'] ?? ''),
            isset($node['latitude']) ? (float) $node['latitude'] : null,
            isset($node['longitude']) ? (float) $node['longitude'] : null,
            (string) ($node['phone'] ?? ''),
            (string) ($node['email'] ?? ''),
            (string) ($node['url'] ?? ''),
            array_map('strval', (array) ($node['amenities'] ?? [])),
            Normalize::images($node, ['images'], 'property')
        );
    }

    /**
     * Maps a raw floor plan node.
     *
     * Field names are read literally rather than through a generic case
     * transformer, because the vendor's capitalization is inconsistent
     * (minimumSQFT alongside availabilityURL) and a transformer would silently
     * produce the wrong keys.
     *
     * @param array<string, mixed> $node Raw record.
     */
    private function map_floorplan(array $node): Floorplan_DTO {
        return new Floorplan_DTO(
            (string) ($node['floorplanId'] ?? ''),
            (string) ($node['propertyId'] ?? ''),
            (string) ($node['floorplanName'] ?? ''),
            Normalize::to_float($node['beds'] ?? 0),
            Normalize::to_float($node['baths'] ?? 0),
            Normalize::to_int($node['minimumSQFT'] ?? null),
            Normalize::to_int($node['maximumSQFT'] ?? null),
            Normalize::to_int($node['minimumRent'] ?? null),
            Normalize::to_int($node['maximumRent'] ?? null),
            Normalize::to_int($node['minimumDeposit'] ?? null),
            Normalize::to_int($node['availableUnitsCount'] ?? null),
            Normalize::to_int($node['availableUnitsCount'] ?? null),
            '',
            Normalize::to_bool($node['floorplanHasSpecials'] ?? false),
            '',
            (string) ($node['availabilityURL'] ?? ''),
            (string) ($node['description'] ?? ''),
            false,
            Normalize::images($node, ['floorplanImageURL', 'floorplanImageURLArray'], 'floorplan')
        );
    }

    /**
     * Maps a raw unit node.
     *
     * @param array<string, mixed> $node Raw record.
     */
    private function map_unit(array $node): Unit_DTO {
        $status = strtolower(trim((string) ($node['unitStatus'] ?? '')));

        $status = match ($status) {
            'available' => 'available',
            'occupied'  => 'occupied',
            'notice'    => 'notice',
            'model'     => 'model',
            'down'      => 'down',
            default     => 'unknown',
        };

        $specials = (string) ($node['specials'] ?? '');

        return new Unit_DTO(
            (string) ($node['apartmentId'] ?? ''),
            (string) ($node['propertyId'] ?? ''),
            (string) ($node['floorplanId'] ?? ''),
            (string) ($node['unitNumber'] ?? ''),
            Normalize::to_float($node['beds'] ?? 0),
            Normalize::to_float($node['baths'] ?? 0),
            Normalize::to_int($node['sqft'] ?? null),
            Normalize::to_int($node['minimumRent'] ?? null),
            Normalize::to_int($node['deposit'] ?? null),
            Normalize::to_date($node['availableDate'] ?? ''),
            $status,
            (string) ($node['building'] ?? ''),
            (string) ($node['floorNumber'] ?? ''),
            '' !== $specials,
            $specials,
            (string) ($node['applyOnlineURL'] ?? '')
        );
    }

    /**
     * Reads and decodes one fixture file.
     *
     * These live in the plugin's own fixtures directory rather than under
     * tests, because tests are stripped from the release zip by
     * .gitattributes. Shipping them is deliberate: sample data is how the whole
     * plugin is demonstrable on a staging site before Yardi credentials exist.
     *
     * @param  string $name File name without extension.
     * @return array<string, mixed>
     */
    private function read(string $name): array {
        $scenario = (string) get_option(self::OPTION_SCENARIO, 'happy');
        $scenario = preg_replace('/[^a-z0-9_-]/', '', $scenario) ?: 'happy';

        $path = PLUGIN_DIR . '/fixtures/' . $scenario . '/' . $name . '.json';

        if (! is_readable($path)) {
            return [];
        }

        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading a bundled file, not a remote resource.
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : [];
    }
}
