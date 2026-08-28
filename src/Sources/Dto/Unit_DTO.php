<?php
/**
 * Normalized unit record.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources\Dto;

defined('ABSPATH') || exit;

/**
 * One rentable unit.
 */
final class Unit_DTO {

    /**
     * Constructor.
     *
     * @param string   $external_id           Source identifier.
     * @param string   $property_external_id  Parent property identifier.
     * @param string   $floorplan_external_id Parent floor plan identifier, may be empty.
     * @param string   $unit_number           Unit number as displayed.
     * @param float    $beds                  Bedroom count.
     * @param float    $baths                 Bathroom count.
     * @param int|null $sqft                  Square footage.
     * @param int|null $rent                  Asking rent.
     * @param int|null $deposit               Deposit.
     * @param string   $available_on          Available date, Y-m-d.
     * @param string   $status                available, occupied, notice, model, down or unknown.
     * @param string   $building              Building name.
     * @param string   $floor                 Floor.
     * @param bool     $has_specials          Any concession flagged.
     * @param string   $specials_text         Unstructured special text.
     * @param string   $apply_url             Deep link to apply.
     */
    public function __construct(
        public readonly string $external_id,
        public readonly string $property_external_id,
        public readonly string $floorplan_external_id = '',
        public readonly string $unit_number = '',
        public readonly float $beds = 0.0,
        public readonly float $baths = 0.0,
        public readonly ?int $sqft = null,
        public readonly ?int $rent = null,
        public readonly ?int $deposit = null,
        public readonly string $available_on = '',
        public readonly string $status = 'unknown',
        public readonly string $building = '',
        public readonly string $floor = '',
        public readonly bool $has_specials = false,
        public readonly string $specials_text = '',
        public readonly string $apply_url = ''
    ) {}

    /**
     * Is this unit currently rentable?
     */
    public function is_available(): bool {
        return 'available' === $this->status;
    }

    /**
     * Stable hash of the normalized record.
     */
    public function hash(): string {
        return sha1((string) wp_json_encode([
            $this->external_id,
            $this->property_external_id,
            $this->floorplan_external_id,
            $this->unit_number,
            $this->beds,
            $this->baths,
            $this->sqft,
            $this->rent,
            $this->deposit,
            $this->available_on,
            $this->status,
            $this->building,
            $this->floor,
            $this->has_specials,
            $this->specials_text,
            $this->apply_url,
        ]));
    }
}
