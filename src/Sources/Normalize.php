<?php
/**
 * Shared normalization used by every source adapter.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources;

use OTM\YC\Sources\Dto\Floorplan_DTO;
use OTM\YC\Sources\Dto\Image_DTO;
use OTM\YC\Sources\Dto\Unit_DTO;

defined('ABSPATH') || exit;

/**
 * Parsing and reconciliation that every RentCafe-shaped source needs.
 *
 * These live here rather than in one adapter because the V1 and V2 APIs differ
 * in transport and field names but share the same data hazards.
 */
final class Normalize {

    /**
     * Parses a number that may arrive as a formatted string.
     *
     * RentCafe sends square footage as "1,024" and rents with currency symbols.
     * The important half of this is what it does with nothing: absent returns
     * null, never zero. A zero square footage renders as "0 sq ft" and a zero
     * rent becomes a schema.org Offer advertising a free apartment, so the two
     * cases must stay distinguishable all the way to the template.
     *
     * @param mixed $value Raw value.
     */
    public static function to_int(mixed $value): ?int {
        if (null === $value || '' === $value || is_array($value)) {
            return null;
        }

        $clean = preg_replace('/[^0-9.\-]/', '', (string) $value);

        if (null === $clean || '' === $clean || ! is_numeric($clean)) {
            return null;
        }

        return (int) round((float) $clean);
    }

    /**
     * Parses a float that may arrive as a formatted string.
     *
     * @param mixed $value Raw value.
     */
    public static function to_float(mixed $value): float {
        $clean = preg_replace('/[^0-9.\-]/', '', (string) (is_scalar($value) ? $value : ''));

        return (null === $clean || '' === $clean || ! is_numeric($clean)) ? 0.0 : (float) $clean;
    }

    /**
     * Normalizes a date to Y-m-d, or an empty string.
     *
     * @param mixed $value Raw value.
     */
    public static function to_date(mixed $value): string {
        if (! is_scalar($value) || '' === (string) $value) {
            return '';
        }

        $ts = strtotime((string) $value);

        return false === $ts ? '' : gmdate('Y-m-d', $ts);
    }

    /**
     * Interprets a source's loosely typed boolean.
     *
     * @param mixed $value Raw value.
     */
    public static function to_bool(mixed $value): bool {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) (is_scalar($value) ? $value : ''))), ['1', 'true', 'yes', 'y'], true);
    }

    /**
     * Collects image URLs out of however many shapes the source used.
     *
     * RentCafe ships parallel keys for the same images (floorplanImageURL and
     * floorplanImageURLArray), and a single array element may itself be several
     * URLs joined by commas. Merging, splitting, validating and deduping here
     * means no caller has to know that.
     *
     * @param  array<string, mixed> $node Raw record.
     * @param  array<int, string>   $keys Candidate keys, in preference order.
     * @param  string               $kind Image kind for the DTO.
     * @return array<int, Image_DTO>
     */
    public static function images(array $node, array $keys, string $kind = 'property'): array {
        $urls = [];

        foreach ($keys as $key) {
            if (! isset($node[$key])) {
                continue;
            }

            $raw = $node[$key];

            foreach ((is_array($raw) ? $raw : [$raw]) as $entry) {
                if (is_array($entry)) {
                    $entry = $entry['url'] ?? '';
                }

                foreach (explode(',', (string) $entry) as $candidate) {
                    $candidate = trim($candidate);

                    if ('' === $candidate) {
                        continue;
                    }

                    // Upgrade protocol-relative URLs so they work on an https site.
                    if (str_starts_with($candidate, '//')) {
                        $candidate = 'https:' . $candidate;
                    }

                    if (! filter_var($candidate, FILTER_VALIDATE_URL)) {
                        continue;
                    }

                    $urls[$candidate] = true;
                }
            }
        }

        $images = [];
        $order  = 0;

        foreach (array_keys($urls) as $url) {
            $images[] = new Image_DTO($url, '', $kind, $order++);
        }

        return $images;
    }

    /**
     * Reconciles floor plans against the units that actually exist.
     *
     * Two documented problems with the vendor's floor plan response are fixed
     * here. Its availability count is unreliable, so the real figure is derived
     * by counting available units. And it omits floor plans that currently have
     * no availability, so any floor plan id referenced by a unit but missing
     * from the response is synthesized rather than silently dropped, which
     * would otherwise unpublish a live floor plan page.
     *
     * @param  array<int, Floorplan_DTO> $plans Floor plans as received.
     * @param  array<int, Unit_DTO>      $units Units as received.
     * @return array{0: array<int, Floorplan_DTO>, 1: array<int, array<string, mixed>>}
     */
    public static function reconcile_floorplans(array $plans, array $units): array {
        $by_plan = [];

        foreach ($units as $unit) {
            if ('' === $unit->floorplan_external_id) {
                continue;
            }

            $by_plan[$unit->floorplan_external_id][] = $unit;
        }

        $out           = [];
        $discrepancies = [];
        $seen          = [];

        foreach ($plans as $plan) {
            $seen[] = $plan->external_id;
            $mine   = $by_plan[$plan->external_id] ?? [];

            [$count, $date, $min, $max] = self::summarize($mine);

            if (null !== $plan->available_count && $plan->available_count !== $count) {
                $discrepancies[] = [
                    'floorplan' => $plan->name,
                    'reported'  => $plan->available_count,
                    'derived'   => $count,
                ];
            }

            $out[] = $plan->with_availability($count, $date, $min, $max);
        }

        // Any floor plan the units reference but the response omitted.
        foreach ($by_plan as $external_id => $mine) {
            if (in_array((string) $external_id, $seen, true)) {
                continue;
            }

            [$count, $date, $min, $max] = self::summarize($mine);

            $first = $mine[0];

            $out[] = new Floorplan_DTO(
                (string) $external_id,
                $first->property_external_id,
                sprintf(
                    /* translators: 1: bedroom count, 2: bathroom count. */
                    __('%1$s bed, %2$s bath', 'otm-yardi-connect'),
                    (string) $first->beds,
                    (string) $first->baths
                ),
                $first->beds,
                $first->baths,
                $first->sqft,
                $first->sqft,
                $min,
                $max,
                $first->deposit,
                $count,
                null,
                $date,
                false,
                '',
                '',
                '',
                true
            );
        }

        return [$out, $discrepancies];
    }

    /**
     * Summarizes a floor plan's units.
     *
     * @param  array<int, Unit_DTO> $units Units belonging to one floor plan.
     * @return array{0: int, 1: string, 2: int|null, 3: int|null}
     */
    private static function summarize(array $units): array {
        $available = array_values(array_filter($units, static fn(Unit_DTO $u): bool => $u->is_available()));

        $dates = array_values(array_filter(array_map(static fn(Unit_DTO $u): string => $u->available_on, $available)));
        sort($dates);

        $rents = array_values(array_filter(
            array_map(static fn(Unit_DTO $u): ?int => $u->rent, $available),
            static fn(?int $r): bool => null !== $r
        ));

        return [
            count($available),
            $dates[0] ?? '',
            $rents ? min($rents) : null,
            $rents ? max($rents) : null,
        ];
    }
}
