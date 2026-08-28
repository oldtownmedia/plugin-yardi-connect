<?php
/**
 * The contract every data source implements.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources;

defined('ABSPATH') || exit;

/**
 * One interface, one registry, no dispatch switches.
 *
 * The reference product dispatches between property management systems through
 * six parallel switch statements, so adding a fifth source means editing all of
 * them and copying roughly 150 lines of scheduling boilerplate. Everything
 * source-specific here lives behind this interface instead: the sync engine
 * never learns a vendor's field names, error codes or quirks.
 */
interface Source_Adapter {

    /**
     * Stable identifier stored on every record this source creates.
     */
    public function get_id(): string;

    /**
     * Human label for the settings screen.
     */
    public function get_label(): string;

    /**
     * Does this source expose a given kind of data?
     *
     * @param Capability $capability Capability to check.
     */
    public function supports(Capability $capability): bool;

    /**
     * Is this source configured enough to try?
     */
    public function is_configured(): bool;

    /**
     * Checks credentials and reports what they can reach.
     */
    public function test_connection(): Fetch_Result;

    /**
     * Lists the properties these credentials can see.
     */
    public function discover_properties(): Fetch_Result;

    /**
     * Fetches one property's marketing record.
     *
     * @param string $code Source property code.
     */
    public function fetch_property(string $code): Fetch_Result;

    /**
     * Fetches a property's floor plans.
     *
     * @param string $code Source property code.
     */
    public function fetch_floorplans(string $code): Fetch_Result;

    /**
     * Fetches a property's units and availability.
     *
     * @param string $code Source property code.
     */
    public function fetch_units(string $code): Fetch_Result;
}
