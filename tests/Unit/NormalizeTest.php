<?php
/**
 * Tests for source normalization.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Tests\Unit;

use OTM\YC\Sources\Dto\Floorplan_DTO;
use OTM\YC\Sources\Dto\Unit_DTO;
use OTM\YC\Sources\Normalize;
use PHPUnit\Framework\TestCase;

/**
 * Covers the parsing hazards that cost the reference product real bugs.
 */
final class NormalizeTest extends TestCase {

    /**
     * Square footage arrives as a formatted string.
     */
    public function test_parses_numbers_with_commas_and_symbols(): void {
        $this->assertSame(1024, Normalize::to_int('1,024'));
        $this->assertSame(1495, Normalize::to_int('$1,495.00'));
        $this->assertSame(512, Normalize::to_int(512));
    }

    /**
     * Absent must never become zero.
     *
     * A zero square footage renders as "0 sq ft" and a zero rent becomes an
     * Offer advertising a free apartment, so the two cases have to stay
     * distinguishable all the way to the template.
     */
    public function test_absent_is_null_not_zero(): void {
        $this->assertNull(Normalize::to_int(''));
        $this->assertNull(Normalize::to_int(null));
        $this->assertNull(Normalize::to_int('not a number'));
        $this->assertSame(0, Normalize::to_int('0'), 'An explicit zero is still zero.');
    }

    /**
     * Images arrive under parallel keys, sometimes comma joined.
     */
    public function test_image_urls_are_merged_split_and_deduped(): void {
        $node = [
            'unitImageURLs'      => 'https://cdn.example/a.jpg,https://cdn.example/b.jpg',
            'unitImageURLsArray' => ['https://cdn.example/b.jpg', '//cdn.example/c.jpg', '', 'not a url'],
        ];

        $urls = array_map(
            static fn($image): string => $image->url,
            Normalize::images($node, ['unitImageURLs', 'unitImageURLsArray'], 'unit')
        );

        $this->assertSame([
            'https://cdn.example/a.jpg',
            'https://cdn.example/b.jpg',
            'https://cdn.example/c.jpg',
        ], $urls, 'Merged, split on commas, protocol upgraded, deduped, junk dropped.');
    }

    /**
     * The reported availability count is overridden by the units themselves.
     */
    public function test_availability_is_derived_from_units_not_trusted(): void {
        $plan = new Floorplan_DTO('fp-1', 'p1', 'The Alder', 1.0, 1.0, 700, 700, 1400, 1500, 400, 8, 8);

        $units = [
            new Unit_DTO('u1', 'p1', 'fp-1', '101', 1.0, 1.0, 700, 1450, 400, '2026-10-01', 'available'),
            new Unit_DTO('u2', 'p1', 'fp-1', '102', 1.0, 1.0, 700, 1425, 400, '2026-09-15', 'available'),
            new Unit_DTO('u3', 'p1', 'fp-1', '103', 1.0, 1.0, 700, 1500, 400, '2027-01-01', 'occupied'),
        ];

        [$plans, $discrepancies] = Normalize::reconcile_floorplans([$plan], $units);

        $this->assertSame(2, $plans[0]->available_count, 'Derived from the units.');
        $this->assertSame(8, $plans[0]->available_count_reported, 'The source claim is kept.');
        $this->assertSame('2026-09-15', $plans[0]->available_on, 'Earliest available unit.');
        $this->assertSame(1425, $plans[0]->rent_min);
        $this->assertSame(1450, $plans[0]->rent_max);
        $this->assertCount(1, $discrepancies, 'The disagreement is surfaced, not hidden.');
    }

    /**
     * A floor plan the source omitted is reconstructed from its units.
     *
     * The vendor drops floor plans with no availability, so without this a live
     * floor plan page would silently disappear the moment it filled up.
     */
    public function test_missing_floorplan_is_synthesized_from_units(): void {
        $units = [
            new Unit_DTO('u9', 'p1', 'fp-ghost', '410', 3.0, 2.0, 1340, 2495, 750, '2026-10-15', 'available'),
        ];

        [$plans] = Normalize::reconcile_floorplans([], $units);

        $this->assertCount(1, $plans);
        $this->assertSame('fp-ghost', $plans[0]->external_id);
        $this->assertTrue($plans[0]->is_synthesized);
        $this->assertSame(1, $plans[0]->available_count);
    }
}
