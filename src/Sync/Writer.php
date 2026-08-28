<?php
/**
 * Writes normalized records into WordPress.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sync;

use OTM\YC\Content\Meta;
use OTM\YC\Content\Object_Map;
use OTM\YC\Content\Post_Types;
use OTM\YC\Sources\Dto\Floorplan_DTO;
use OTM\YC\Sources\Dto\Property_DTO;
use OTM\YC\Sources\Dto\Unit_DTO;

use const OTM\YC\META_PREFIX;

defined('ABSPATH') || exit;

/**
 * The only path by which synced data reaches the posts table.
 *
 * Two rules are enforced here rather than in the UI. A locked field is never
 * overwritten by a sync, because a disabled input only stops one code path and
 * anything writing meta directly would sail past it. And post_name is set once
 * at insert and never regenerated, because a vendor-side rename must not
 * silently change a live, indexed URL.
 */
final class Writer {

    /**
     * Outcome counters for the current run.
     *
     * @var array<string, int>
     */
    private array $counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'locked' => 0];

    /**
     * Returns and resets the counters.
     *
     * @return array<string, int>
     */
    public function take_counts(): array {
        $counts       = $this->counts;
        $this->counts = ['created' => 0, 'updated' => 0, 'unchanged' => 0, 'locked' => 0];

        return $counts;
    }

    /**
     * Upserts a property.
     *
     * @param  Property_DTO $dto    Normalized property.
     * @param  string       $source Adapter id.
     * @return int Post id.
     */
    public function property(Property_DTO $dto, string $source): int {
        $post_id = Object_Map::resolve('property', $source, $dto->external_id);
        $hash    = $dto->hash();

        if (null !== $post_id && Object_Map::hash('property', $source, $dto->external_id) === $hash) {
            ++$this->counts['unchanged'];
            Object_Map::put('property', $source, $dto->external_id, $post_id, 0, $hash);

            return $post_id;
        }

        $post_id = $this->upsert_post(
            $post_id,
            Post_Types::PROPERTY,
            $dto->name,
            $dto->description,
            0
        );

        $this->write_meta($post_id, [
            Meta::SOURCE                  => $source,
            Meta::EXTERNAL_ID             => $dto->external_id,
            META_PREFIX . 'property_code' => $dto->external_id,
            META_PREFIX . 'address'       => $dto->address,
            META_PREFIX . 'city'          => $dto->city,
            META_PREFIX . 'state'         => $dto->state,
            META_PREFIX . 'postal_code'   => $dto->postal_code,
            META_PREFIX . 'latitude'      => $dto->latitude,
            META_PREFIX . 'longitude'     => $dto->longitude,
            META_PREFIX . 'phone'         => $dto->phone,
            META_PREFIX . 'email'         => $dto->email,
            META_PREFIX . 'website_url'   => $dto->website_url,
        ]);

        if ([] !== $dto->amenities) {
            wp_set_object_terms($post_id, $dto->amenities, Post_Types::TAX_AMENITY);
        }

        update_post_meta($post_id, Meta::PAYLOAD_HASH, $hash);
        Object_Map::put('property', $source, $dto->external_id, $post_id, 0, $hash);

        return $post_id;
    }

    /**
     * Upserts a floor plan under a property.
     *
     * @param  Floorplan_DTO $dto              Normalized floor plan.
     * @param  string        $source           Adapter id.
     * @param  int           $property_post_id Parent property.
     * @return int Post id.
     */
    public function floorplan(Floorplan_DTO $dto, string $source, int $property_post_id): int {
        $post_id = Object_Map::resolve('floorplan', $source, $dto->external_id);
        $hash    = $dto->hash();

        if (null !== $post_id && Object_Map::hash('floorplan', $source, $dto->external_id) === $hash) {
            ++$this->counts['unchanged'];
            Object_Map::put('floorplan', $source, $dto->external_id, $post_id, $property_post_id, $hash);

            return $post_id;
        }

        $post_id = $this->upsert_post(
            $post_id,
            Post_Types::FLOORPLAN,
            $dto->name,
            $dto->description,
            $property_post_id
        );

        $this->write_meta($post_id, [
            Meta::SOURCE                             => $source,
            Meta::EXTERNAL_ID                        => $dto->external_id,
            Meta::PROPERTY_ID                        => $property_post_id,
            META_PREFIX . 'beds'                     => $dto->beds,
            META_PREFIX . 'baths'                    => $dto->baths,
            META_PREFIX . 'sqft_min'                 => $dto->sqft_min,
            META_PREFIX . 'sqft_max'                 => $dto->sqft_max,
            META_PREFIX . 'rent_min'                 => $dto->rent_min,
            META_PREFIX . 'rent_max'                 => $dto->rent_max,
            META_PREFIX . 'deposit'                  => $dto->deposit,
            META_PREFIX . 'available_count'          => $dto->available_count,
            META_PREFIX . 'available_count_reported' => $dto->available_count_reported,
            META_PREFIX . 'available_on'             => $dto->available_on,
            META_PREFIX . 'has_specials'             => $dto->has_specials,
            META_PREFIX . 'specials_text'            => $dto->specials_text,
            META_PREFIX . 'apply_url'                => $dto->apply_url,
        ]);

        update_post_meta($post_id, Meta::PAYLOAD_HASH, $hash);
        Object_Map::put('floorplan', $source, $dto->external_id, $post_id, $property_post_id, $hash);

        return $post_id;
    }

    /**
     * Upserts a unit under a floor plan, or a property when the plan is unknown.
     *
     * @param  Unit_DTO $dto              Normalized unit.
     * @param  string   $source           Adapter id.
     * @param  int      $parent_post_id   Floor plan post id, or property post id.
     * @param  int      $property_post_id Owning property.
     * @return int Post id.
     */
    public function unit(Unit_DTO $dto, string $source, int $parent_post_id, int $property_post_id): int {
        $post_id = Object_Map::resolve('unit', $source, $dto->external_id);
        $hash    = $dto->hash();

        if (null !== $post_id && Object_Map::hash('unit', $source, $dto->external_id) === $hash) {
            ++$this->counts['unchanged'];
            Object_Map::put('unit', $source, $dto->external_id, $post_id, $parent_post_id, $hash);

            return $post_id;
        }

        $title = '' !== $dto->unit_number
            ? sprintf(
                /* translators: %s: unit number. */
                __('Unit %s', 'otm-yardi-connect'),
                $dto->unit_number
            )
            : $dto->external_id;

        $post_id = $this->upsert_post($post_id, Post_Types::UNIT, $title, '', $parent_post_id);

        $this->write_meta($post_id, [
            Meta::SOURCE                          => $source,
            Meta::EXTERNAL_ID                     => $dto->external_id,
            Meta::PROPERTY_ID                     => $property_post_id,
            META_PREFIX . 'floorplan_external_id' => $dto->floorplan_external_id,
            META_PREFIX . 'unit_number'           => $dto->unit_number,
            META_PREFIX . 'beds'                  => $dto->beds,
            META_PREFIX . 'baths'                 => $dto->baths,
            META_PREFIX . 'sqft_min'              => $dto->sqft,
            META_PREFIX . 'rent_min'              => $dto->rent,
            META_PREFIX . 'deposit'               => $dto->deposit,
            META_PREFIX . 'available_on'          => $dto->available_on,
            META_PREFIX . 'status'                => $dto->status,
            META_PREFIX . 'building'              => $dto->building,
            META_PREFIX . 'floor'                 => $dto->floor,
            META_PREFIX . 'has_specials'          => $dto->has_specials,
            META_PREFIX . 'specials_text'         => $dto->specials_text,
            META_PREFIX . 'apply_url'             => $dto->apply_url,
        ]);

        update_post_meta($post_id, Meta::PAYLOAD_HASH, $hash);
        Object_Map::put('unit', $source, $dto->external_id, $post_id, $parent_post_id, $hash);

        return $post_id;
    }

    /**
     * Inserts or updates the post row.
     *
     * @param int|null $post_id   Existing post id, or null to insert.
     * @param string   $post_type Content type.
     * @param string   $title     Post title.
     * @param string   $content   Post content.
     * @param int      $parent_id Parent post id.
     */
    private function upsert_post(?int $post_id, string $post_type, string $title, string $content, int $parent_id): int {
        if (null === $post_id || ! get_post($post_id)) {
            $new_id = wp_insert_post([
                'post_type'    => $post_type,
                'post_status'  => 'publish',
                'post_title'   => $title,
                'post_content' => $content,
                'post_parent'  => $parent_id,
            ], true);

            ++$this->counts['created'];

            return is_wp_error($new_id) ? 0 : (int) $new_id;
        }

        $locked = $this->locked_fields($post_id);

        $update = [
            'ID'          => $post_id,
            'post_parent' => $parent_id,
        ];

        if (! in_array('title', $locked, true)) {
            $update['post_title'] = $title;
        }

        if ('' !== $content && ! in_array('description', $locked, true)) {
            $update['post_content'] = $content;
        }

        /*
         * post_name is deliberately absent from the update array.
         *
         * The reference product regenerates the slug from the vendor's title on
         * every sync, so renaming a floor plan in Yardi silently changes a live
         * URL with no redirect. Here the slug is whatever it was at insert, and
         * a rename changes only the displayed title.
         */
        wp_update_post($update);

        ++$this->counts['updated'];

        return $post_id;
    }

    /**
     * Writes meta, skipping locked fields.
     *
     * @param int                  $post_id Post id.
     * @param array<string, mixed> $values  Meta key to value.
     */
    private function write_meta(int $post_id, array $values): void {
        if ($post_id <= 0) {
            return;
        }

        $locked = $this->locked_fields($post_id);

        foreach ($values as $key => $value) {
            $short = str_replace(META_PREFIX, '', $key);

            if (in_array($short, $locked, true)) {
                ++$this->counts['locked'];
                continue;
            }

            if (null === $value) {
                delete_post_meta($post_id, $key);
                continue;
            }

            update_post_meta($post_id, $key, $value);
        }
    }

    /**
     * Field keys the editor has claimed on this record.
     *
     * @param  int $post_id Post id.
     * @return array<int, string>
     */
    private function locked_fields(int $post_id): array {
        $locked = get_post_meta($post_id, Meta::LOCKED_FIELDS, true);

        return is_array($locked) ? array_map('strval', $locked) : [];
    }
}
