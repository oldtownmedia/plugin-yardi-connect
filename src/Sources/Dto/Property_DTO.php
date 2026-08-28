<?php
/**
 * Normalized property record.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources\Dto;

defined('ABSPATH') || exit;

/**
 * A property, in this plugin's vocabulary rather than any vendor's.
 *
 * Nothing above the adapter layer ever sees a Yardi field name, which is what
 * makes a second source additive rather than invasive. Absent values are null,
 * never zero: "Yardi said nothing" and "Yardi said zero" render differently and
 * a fabricated zero in an Offer is a real problem.
 */
final class Property_DTO {

    /**
     * Constructor.
     *
     * @param string                $external_id  Source identifier.
     * @param string                $name         Marketing name.
     * @param string                $description  Long description, may contain HTML.
     * @param string                $address      Street address.
     * @param string                $city         City.
     * @param string                $state        State or region.
     * @param string                $postal_code  Postal code.
     * @param float|null            $latitude     Latitude.
     * @param float|null            $longitude    Longitude.
     * @param string                $phone        Phone number.
     * @param string                $email        Contact email.
     * @param string                $website_url  Public website.
     * @param array<int, string>    $amenities    Amenity names.
     * @param array<int, Image_DTO> $images    Photos.
     */
    public function __construct(
        public readonly string $external_id,
        public readonly string $name,
        public readonly string $description = '',
        public readonly string $address = '',
        public readonly string $city = '',
        public readonly string $state = '',
        public readonly string $postal_code = '',
        public readonly ?float $latitude = null,
        public readonly ?float $longitude = null,
        public readonly string $phone = '',
        public readonly string $email = '',
        public readonly string $website_url = '',
        public readonly array $amenities = [],
        public readonly array $images = []
    ) {}

    /**
     * Stable hash of the normalized record, for change detection.
     *
     * Computed from the normalized shape rather than the raw payload, so a
     * vendor reordering their JSON keys is correctly not a change.
     */
    public function hash(): string {
        return sha1((string) wp_json_encode([
            $this->external_id,
            $this->name,
            $this->description,
            $this->address,
            $this->city,
            $this->state,
            $this->postal_code,
            $this->latitude,
            $this->longitude,
            $this->phone,
            $this->email,
            $this->website_url,
            $this->amenities,
            array_map(static fn(Image_DTO $i): string => $i->url, $this->images),
        ]));
    }
}
