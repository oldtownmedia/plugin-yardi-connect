<?php
/**
 * Per-endpoint call ceilings.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sync;

defined('ABSPATH') || exit;

/**
 * Transcribes the call frequencies Yardi publishes in its API terms.
 *
 * These are not our preferences. Yardi's Best Practice Guide sets them per
 * property and reserves the right to disable access for exceeding them, so the
 * scheduler treats them as a budget rather than a suggestion. They differ by
 * two orders of magnitude between endpoints, which is why one global interval
 * would be either wasteful or non-compliant.
 */
final class Endpoint_Policy {

    public const PROPERTY   = 'property';
    public const FLOORPLANS = 'floorplans';
    public const UNITS      = 'units';

    /**
     * Ceiling per endpoint: the period and how many calls it allows.
     *
     * @return array<string, array{period: string, max: int, label: string}>
     */
    public static function all(): array {
        return [
            self::UNITS      => [
                'period' => 'day',
                'max'    => 2,
                'label'  => __('Units and availability', 'otm-yardi-connect'),
            ],
            self::FLOORPLANS => [
                'period' => 'day',
                'max'    => 2,
                'label'  => __('Floor plans', 'otm-yardi-connect'),
            ],
            self::PROPERTY   => [
                'period' => 'month',
                'max'    => 1,
                'label'  => __('Property details, amenities and photos', 'otm-yardi-connect'),
            ],
        ];
    }

    /**
     * Ceiling for one endpoint.
     *
     * @param  string $endpoint Endpoint key.
     * @return array{period: string, max: int, label: string}|null
     */
    public static function for_endpoint(string $endpoint): ?array {
        return self::all()[$endpoint] ?? null;
    }

    /**
     * Human sentence describing an endpoint's ceiling.
     *
     * @param string $endpoint Endpoint key.
     */
    public static function describe(string $endpoint): string {
        $policy = self::for_endpoint($endpoint);

        if (null === $policy) {
            return '';
        }

        if ('month' === $policy['period']) {
            return sprintf(
                /* translators: %d: number of calls. */
                _n('Yardi allows %d call per property per month.', 'Yardi allows %d calls per property per month.', $policy['max'], 'otm-yardi-connect'),
                $policy['max']
            );
        }

        return sprintf(
            /* translators: %d: number of calls. */
            _n('Yardi allows %d call per property per day.', 'Yardi allows %d calls per property per day.', $policy['max'], 'otm-yardi-connect'),
            $policy['max']
        );
    }
}
