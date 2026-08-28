<?php
/**
 * Normalized floor plan record.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources\Dto;

defined('ABSPATH') || exit;

/**
 * A floor plan.
 *
 * Note the two availability counts. Yardi's own floor plan endpoint reports a
 * count that is known to be wrong, and it omits floor plans with no
 * availability entirely, so the adapter derives the real figure by aggregating
 * the unit response and keeps the vendor's claim alongside it. Showing the
 * disagreement in the admin turns a silent data bug into a visible one.
 */
final class Floorplan_DTO {

    /**
     * Constructor.
     *
     * @param string                $external_id             Source identifier.
     * @param string                $property_external_id    Parent property identifier.
     * @param string                $name                    Floor plan name.
     * @param float                 $beds                    Bedroom count.
     * @param float                 $baths                   Bathroom count.
     * @param int|null              $sqft_min                Minimum square footage.
     * @param int|null              $sqft_max                Maximum square footage.
     * @param int|null              $rent_min                Minimum rent.
     * @param int|null              $rent_max                Maximum rent.
     * @param int|null              $deposit                 Deposit.
     * @param int|null              $available_count         Derived from units.
     * @param int|null              $available_count_reported What the source claimed.
     * @param string                $available_on            Earliest available date, Y-m-d.
     * @param bool                  $has_specials            Any concession flagged.
     * @param string                $specials_text           Unstructured special text.
     * @param string                $apply_url               Deep link to apply.
     * @param string                $description             Description.
     * @param bool                  $is_synthesized          Reconstructed from units.
     * @param array<int, Image_DTO> $images                  Photos and diagrams.
     */
    public function __construct(
        public readonly string $external_id,
        public readonly string $property_external_id,
        public readonly string $name,
        public readonly float $beds = 0.0,
        public readonly float $baths = 0.0,
        public readonly ?int $sqft_min = null,
        public readonly ?int $sqft_max = null,
        public readonly ?int $rent_min = null,
        public readonly ?int $rent_max = null,
        public readonly ?int $deposit = null,
        public readonly ?int $available_count = null,
        public readonly ?int $available_count_reported = null,
        public readonly string $available_on = '',
        public readonly bool $has_specials = false,
        public readonly string $specials_text = '',
        public readonly string $apply_url = '',
        public readonly string $description = '',
        public readonly bool $is_synthesized = false,
        public readonly array $images = []
    ) {}

    /**
     * Returns a copy with recomputed availability.
     *
     * @param int|null $count Derived available count.
     * @param string   $date  Earliest available date.
     * @param int|null $min   Derived minimum rent.
     * @param int|null $max   Derived maximum rent.
     */
    public function with_availability(?int $count, string $date, ?int $min = null, ?int $max = null): self {
        return new self(
            $this->external_id,
            $this->property_external_id,
            $this->name,
            $this->beds,
            $this->baths,
            $this->sqft_min,
            $this->sqft_max,
            $min ?? $this->rent_min,
            $max ?? $this->rent_max,
            $this->deposit,
            $count,
            $this->available_count_reported ?? $this->available_count,
            $date,
            $this->has_specials,
            $this->specials_text,
            $this->apply_url,
            $this->description,
            $this->is_synthesized,
            $this->images
        );
    }

    /**
     * Stable hash of the normalized record.
     */
    public function hash(): string {
        return sha1((string) wp_json_encode([
            $this->external_id,
            $this->property_external_id,
            $this->name,
            $this->beds,
            $this->baths,
            $this->sqft_min,
            $this->sqft_max,
            $this->rent_min,
            $this->rent_max,
            $this->deposit,
            $this->available_count,
            $this->available_on,
            $this->has_specials,
            $this->specials_text,
            $this->apply_url,
            $this->description,
            array_map(static fn(Image_DTO $i): string => $i->url, $this->images),
        ]));
    }
}
