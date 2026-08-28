<?php
/**
 * The batching sync tick.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sync;

use OTM\YC\Content\Object_Map;
use OTM\YC\Content\Post_Types;
use OTM\YC\Services\Audit_Logger;
use OTM\YC\Services\Job_Runner;
use OTM\YC\Sources\Dto\Floorplan_DTO;
use OTM\YC\Sources\Dto\Property_DTO;
use OTM\YC\Sources\Dto\Unit_DTO;
use OTM\YC\Sources\Source_Registry;

use const OTM\YC\META_PREFIX;

defined('ABSPATH') || exit;

/**
 * Runs a sync in time-budgeted slices.
 *
 * Each tick works for a fixed wall-clock budget and then reschedules itself, so
 * a large portfolio never runs into max_execution_time part way through a
 * write. Cancellation is checked between properties rather than only at the
 * start, so stopping a run lands promptly instead of after the whole list
 * drains.
 */
final class Job_Handler {

    /** Action Scheduler hook. */
    public const HOOK = 'oyc_sync_tick';

    /** Seconds of wall clock one tick may use. */
    private const TICK_TIME_BUDGET = 20;

    /**
     * Registers the tick callback.
     */
    public static function register_hooks(): void {
        add_action(self::HOOK, [self::class, 'tick']);
    }

    /**
     * Queues a run.
     *
     * @param  string             $type     full_import or availability_refresh.
     * @param  string             $trigger  manual or schedule.
     * @param  array<int, string> $codes    Property codes to cover.
     * @return array{run_id: int, job_id: int}
     */
    public static function start(string $type, string $trigger, array $codes): array {
        $run_id = Run_Manager::open($type, $trigger, ['codes' => $codes], count($codes));

        $runner = new Job_Runner();

        $job_id = $runner->enqueue(
            $type,
            ['run_id' => $run_id, 'codes' => array_values($codes), 'offset' => 0, 'type' => $type],
            self::HOOK
        );

        global $wpdb;
        $wpdb->update($wpdb->prefix . 'oyc_sync_runs', ['job_id' => $job_id], ['id' => $run_id], ['%d'], ['%d']);

        Audit_Logger::log('sync', 'run_started', $run_id, sprintf(
            /* translators: 1: run type, 2: number of properties. */
            __('Started a %1$s covering %2$d properties.', 'otm-yardi-connect'),
            $type,
            count($codes)
        ));

        return ['run_id' => $run_id, 'job_id' => $job_id];
    }

    /**
     * Processes one slice of work.
     *
     * @param int $job_id Job id.
     */
    public static function tick(int $job_id): void {
        $runner = new Job_Runner();
        $job    = $runner->get_job($job_id);

        if (null === $job || in_array((string) $job['status'], Job_Runner::TERMINAL_STATUSES, true)) {
            return;
        }

        $payload = is_array($job['payload']) ? $job['payload'] : [];
        $run_id  = (int) ($payload['run_id'] ?? 0);
        $codes   = array_values((array) ($payload['codes'] ?? []));
        $offset  = (int) ($payload['offset'] ?? 0);
        $type    = (string) ($payload['type'] ?? 'full_import');

        $adapter = Source_Registry::active();

        if (null === $adapter) {
            $runner->update($job_id, 'failed', ['stage' => 'failed', 'percent' => 100, 'detail' => __('No source is configured.', 'otm-yardi-connect')]);
            Run_Manager::close($run_id, 'failed', __('No source is configured.', 'otm-yardi-connect'));

            return;
        }

        $started     = microtime(true);
        $delete_safe = true;
        $total       = count($codes);

        try {
            while ($offset < $total) {
                if ($runner->is_cancelled($job_id)) {
                    Run_Manager::close($run_id, 'cancelled', __('Cancelled by an administrator.', 'otm-yardi-connect'));

                    return;
                }

                $code = (string) $codes[$offset];

                $safe = self::sync_property($adapter, $code, $run_id, $type);

                $delete_safe = $delete_safe && $safe;
                ++$offset;

                Run_Manager::bump($run_id, ['processed_steps' => 1]);

                $payload['offset'] = $offset;
                $runner->update_payload($job_id, $payload);

                $percent = $total > 0 ? (int) floor(($offset / $total) * 100) : 100;

                $runner->update($job_id, 'running', [
                    'stage'   => 'syncing',
                    'percent' => $percent,
                    'detail'  => sprintf(
                        /* translators: 1: properties done, 2: total properties. */
                        __('%1$d of %2$d properties', 'otm-yardi-connect'),
                        $offset,
                        $total
                    ),
                ]);

                if ((microtime(true) - $started) > self::TICK_TIME_BUDGET) {
                    break;
                }
            }
        } catch (\Throwable $e) {
            $runner->update($job_id, 'failed', ['stage' => 'failed', 'percent' => 100, 'detail' => $e->getMessage()]);
            Run_Manager::close($run_id, 'failed', $e->getMessage(), false);
            Audit_Logger::log('sync', 'run_failed', $run_id, $e->getMessage());

            return;
        }

        if ($offset < $total) {
            $runner->schedule_next(self::HOOK, $job_id, 0);

            return;
        }

        $run     = Run_Manager::get($run_id);
        $errors  = (int) ($run['error_count'] ?? 0);
        $skipped = (int) ($run['skipped_count'] ?? 0);

        $summary = self::summarize($run ?? [], $delete_safe);

        Run_Manager::close($run_id, $errors > 0 ? 'failed' : 'complete', $summary, $delete_safe);

        $runner->update($job_id, 'complete', [
            'stage'   => 'complete',
            'percent' => 100,
            'detail'  => $summary,
        ]);

        Audit_Logger::log('sync', 'run_finished', $run_id, $summary);
    }

    /**
     * Syncs one property, returning whether every response was authoritative.
     *
     * @param object $adapter Source adapter.
     * @param string $code    Property code.
     * @param int    $run_id  Run id.
     * @param string $type    Run type.
     */
    private static function sync_property(object $adapter, string $code, int $run_id, string $type): bool {
        $source = $adapter->get_id();
        $writer = new Writer();

        /*
         * Every fetch contributes its authority here, and the run may only act
         * on a record's absence if none of them said otherwise. Collecting the
         * flags rather than folding them one at a time keeps that rule in one
         * readable place instead of spread across the function.
         */
        $authoritative = [];

        $property_post_id = Object_Map::resolve('property', $source, $code) ?? 0;

        // Property details: monthly ceiling, and skipped entirely on a refresh.
        if ('full_import' === $type) {
            $allow = Rate_Limiter::allow($code, $source, Endpoint_Policy::PROPERTY);

            if (! $allow['allowed']) {
                self::record($run_id, $property_post_id, 'property', Endpoint_Policy::PROPERTY, $code, 'skipped', $allow['reason']);
                Run_Manager::bump($run_id, ['skipped_count' => 1]);
            } else {
                $result = $adapter->fetch_property($code);
                Rate_Limiter::record($code, $source, Endpoint_Policy::PROPERTY, $result->status(), $result->error_message);

                $authoritative[] = $result->delete_safe;

                if ($result->ok && [] !== $result->items) {
                    $dto = $result->items[0];

                    if ($dto instanceof Property_DTO) {
                        $property_post_id = $writer->property($dto, $source);
                    }

                    self::record($run_id, $property_post_id, 'property', Endpoint_Policy::PROPERTY, $code, 'ok', '');
                    Run_Manager::bump($run_id, ['ok_count' => 1]);
                } else {
                    self::record(
                        $run_id,
                        $property_post_id,
                        'property',
                        Endpoint_Policy::PROPERTY,
                        $code,
                        $result->ok ? 'unchanged' : 'failed',
                        $result->error_message
                    );
                    Run_Manager::bump($run_id, $result->ok ? ['unchanged_count' => 1] : ['error_count' => 1]);
                }
            }
        }

        if ($property_post_id <= 0) {
            self::record(
                $run_id,
                0,
                'property',
                Endpoint_Policy::PROPERTY,
                $code,
                'failed',
                __('Nothing else could run for this property, because it has not been imported and the property details call did not happen.', 'otm-yardi-connect')
            );
            Run_Manager::bump($run_id, ['error_count' => 1]);

            return ! in_array(false, $authoritative, true);
        }

        // Units first: floor plan availability is derived from them.
        $units       = [];
        $allow_units = Rate_Limiter::allow($code, $source, Endpoint_Policy::UNITS);

        if (! $allow_units['allowed']) {
            self::record($run_id, $property_post_id, 'unit', Endpoint_Policy::UNITS, $code, 'skipped', $allow_units['reason']);
            Run_Manager::bump($run_id, ['skipped_count' => 1]);
        } else {
            $result = $adapter->fetch_units($code);
            Rate_Limiter::record($code, $source, Endpoint_Policy::UNITS, $result->status(), $result->error_message);

            $authoritative[] = $result->delete_safe;
            $units           = $result->items;

            if (! $result->ok) {
                self::record($run_id, $property_post_id, 'unit', Endpoint_Policy::UNITS, $code, 'failed', $result->error_message);
                Run_Manager::bump($run_id, ['error_count' => 1]);
            }
        }

        // Floor plans.
        $allow_fp = Rate_Limiter::allow($code, $source, Endpoint_Policy::FLOORPLANS);

        if (! $allow_fp['allowed']) {
            self::record($run_id, $property_post_id, 'floorplan', Endpoint_Policy::FLOORPLANS, $code, 'skipped', $allow_fp['reason']);
            Run_Manager::bump($run_id, ['skipped_count' => 1]);

            return ! in_array(false, $authoritative, true);
        }

        $result = $adapter->fetch_floorplans($code);
        Rate_Limiter::record($code, $source, Endpoint_Policy::FLOORPLANS, $result->status(), $result->error_message);

        $authoritative[] = $result->delete_safe;
        $delete_safe     = ! in_array(false, $authoritative, true);

        if (! $result->ok) {
            self::record($run_id, $property_post_id, 'floorplan', Endpoint_Policy::FLOORPLANS, $code, 'failed', $result->error_message);
            Run_Manager::bump($run_id, ['error_count' => 1]);

            return $delete_safe;
        }

        $plan_ids = [];

        foreach ($result->items as $plan) {
            if (! $plan instanceof Floorplan_DTO) {
                continue;
            }

            $plan_ids[$plan->external_id] = $writer->floorplan($plan, $source, $property_post_id);
        }

        foreach ($units as $unit) {
            if (! $unit instanceof Unit_DTO) {
                continue;
            }

            $parent = $plan_ids[$unit->floorplan_external_id] ?? $property_post_id;

            $writer->unit($unit, $source, $parent, $property_post_id);
        }

        /*
         * Absence is only actionable when every response was authoritative. A
         * transport blip or an empty body must never be allowed to draft a
         * client's live inventory, so the whole orphan pass is skipped.
         */
        if ($delete_safe) {
            self::retire_missing($source, $property_post_id, array_keys($plan_ids), $units);
        }

        $counts = $writer->take_counts();

        Run_Manager::bump($run_id, [
            'ok_count'        => $counts['created'] + $counts['updated'],
            'unchanged_count' => $counts['unchanged'],
        ]);

        self::record(
            $run_id,
            $property_post_id,
            'floorplan',
            Endpoint_Policy::FLOORPLANS,
            $code,
            'ok',
            self::describe_counts($counts, count($result->items), count($units), $result->meta['discrepancies'] ?? [])
        );

        return $delete_safe;
    }

    /**
     * Marks records absent from an authoritative response.
     *
     * A first miss only takes a unit out of availability. Drafting waits for
     * repeated confirmation, and nothing is ever hard deleted, because the cost
     * of being wrong is a client's live page disappearing.
     *
     * @param string             $source           Adapter id.
     * @param int                $property_post_id Property post id.
     * @param array<int, string> $plan_ids         Floor plan ids seen.
     * @param array<int, mixed>  $units            Units seen.
     */
    private static function retire_missing(string $source, int $property_post_id, array $plan_ids, array $units): void {
        $unit_ids = [];

        foreach ($units as $unit) {
            if ($unit instanceof Unit_DTO) {
                $unit_ids[] = $unit->external_id;
            }
        }

        foreach (Object_Map::mark_missing('unit', $source, $property_post_id, $unit_ids) as $post_id) {
            update_post_meta($post_id, META_PREFIX . 'status', 'unavailable');
        }
    }

    /**
     * Writes a sync item row.
     *
     * @param int    $run_id           Run id.
     * @param int    $property_post_id Property post id.
     * @param string $entity           property, floorplan or unit.
     * @param string $endpoint         Endpoint key.
     * @param string $external_id      Source identifier.
     * @param string $status           Outcome.
     * @param string $message          Reason or detail.
     */
    private static function record(
        int $run_id,
        int $property_post_id,
        string $entity,
        string $endpoint,
        string $external_id,
        string $status,
        string $message
    ): void {
        Run_Manager::add_item($run_id, [
            'property_post_id' => $property_post_id,
            'entity'           => $entity,
            'endpoint'         => $endpoint,
            'external_id'      => $external_id,
            'status'           => $status,
            'message'          => $message,
        ]);
    }

    /**
     * Human description of what a property's sync did.
     *
     * @param array<string, int>              $counts        Writer counters.
     * @param int                             $plans         Floor plans seen.
     * @param int                             $units         Units seen.
     * @param array<int, array<string,mixed>> $discrepancies Availability disagreements.
     */
    private static function describe_counts(array $counts, int $plans, int $units, array $discrepancies): string {
        $parts = [
            sprintf(
                /* translators: 1: floor plan count, 2: unit count. */
                __('%1$d floor plans, %2$d units', 'otm-yardi-connect'),
                $plans,
                $units
            ),
            sprintf(
                /* translators: 1: created, 2: updated, 3: unchanged. */
                __('%1$d created, %2$d updated, %3$d unchanged', 'otm-yardi-connect'),
                $counts['created'],
                $counts['updated'],
                $counts['unchanged']
            ),
        ];

        if ($counts['locked'] > 0) {
            $parts[] = sprintf(
                /* translators: %d: number of locked fields skipped. */
                _n('%d locked field kept', '%d locked fields kept', $counts['locked'], 'otm-yardi-connect'),
                $counts['locked']
            );
        }

        if ([] !== $discrepancies) {
            $parts[] = sprintf(
                /* translators: %d: number of floor plans whose reported count disagreed. */
                _n(
                    '%d floor plan reported a different availability count than its units show',
                    '%d floor plans reported a different availability count than their units show',
                    count($discrepancies),
                    'otm-yardi-connect'
                ),
                count($discrepancies)
            );
        }

        return implode('. ', $parts) . '.';
    }

    /**
     * One sentence summarizing a finished run.
     *
     * @param array<string, mixed> $run         Run row.
     * @param bool                 $delete_safe Was every response authoritative.
     */
    private static function summarize(array $run, bool $delete_safe): string {
        $summary = sprintf(
            /* translators: 1: successes, 2: unchanged, 3: skipped, 4: failures. */
            __('%1$d updated, %2$d unchanged, %3$d skipped, %4$d failed.', 'otm-yardi-connect'),
            (int) ($run['ok_count'] ?? 0),
            (int) ($run['unchanged_count'] ?? 0),
            (int) ($run['skipped_count'] ?? 0),
            (int) ($run['error_count'] ?? 0)
        );

        if (! $delete_safe) {
            $summary .= ' ' . __('Kept existing records: at least one response was not authoritative.', 'otm-yardi-connect');
        }

        return $summary;
    }
}
