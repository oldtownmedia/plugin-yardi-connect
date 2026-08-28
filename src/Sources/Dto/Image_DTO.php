<?php
/**
 * Normalized image reference.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources\Dto;

defined('ABSPATH') || exit;

/**
 * One image, already normalized out of whatever shape the source used.
 */
final class Image_DTO {

    /**
     * Constructor.
     *
     * @param string $url        Absolute image URL.
     * @param string $alt        Alt text.
     * @param string $kind       property, floorplan, floorplan_diagram or unit.
     * @param int    $sort_order Display order.
     */
    public function __construct(
        public readonly string $url,
        public readonly string $alt = '',
        public readonly string $kind = 'property',
        public readonly int $sort_order = 0
    ) {}
}
