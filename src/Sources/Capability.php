<?php
/**
 * What a source can and cannot provide.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources;

defined('ABSPATH') || exit;

/**
 * Optional data a source may or may not expose.
 *
 * This is not decoration. RentCafe's V1 API has five request types and no
 * endpoint at all for amenities, fees, office hours, pet policy or specials,
 * while V2 has all of them. Rather than discovering that as a run of failures,
 * the adapter declares it, the planner skips what is unavailable, and the UI
 * greys it out with the reason.
 */
enum Capability: string {
    case PROPERTY    = 'property';
    case FLOORPLANS  = 'floorplans';
    case UNITS       = 'units';
    case AMENITIES   = 'amenities';
    case OFFICE_HOURS = 'office_hours';
    case PET_POLICY  = 'pet_policy';
    case FEES        = 'fees';
    case IMAGES      = 'images';
    case URLS        = 'urls';
    case LEADS       = 'leads';

    /**
     * Human label.
     *
     * phpcs:disable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext
     * -- $this is valid inside an enum method on PHP 8.1+; the sniff does not model enums.
     */
    public function label(): string {
        return match ($this) {
            self::PROPERTY     => __('Property details', 'otm-yardi-connect'),
            self::FLOORPLANS   => __('Floor plans', 'otm-yardi-connect'),
            self::UNITS        => __('Units and availability', 'otm-yardi-connect'),
            self::AMENITIES    => __('Amenities', 'otm-yardi-connect'),
            self::OFFICE_HOURS => __('Office hours', 'otm-yardi-connect'),
            self::PET_POLICY   => __('Pet policy', 'otm-yardi-connect'),
            self::FEES         => __('Fees', 'otm-yardi-connect'),
            self::IMAGES       => __('Photos', 'otm-yardi-connect'),
            self::URLS         => __('Deep links', 'otm-yardi-connect'),
            self::LEADS        => __('Guest cards', 'otm-yardi-connect'),
        };
    }
    // phpcs:enable PHPCompatibility.Variables.ForbiddenThisUseContexts.OutsideObjectContext
}
