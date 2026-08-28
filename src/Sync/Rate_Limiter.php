<?php
/**
 * The call budget ledger.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sync;

defined('ABSPATH') || exit;

/**
 * Counts calls per property per endpoint and refuses to exceed the ceiling.
 *
 * A denial is not a failure. It is recorded as a skipped step with the reason
 * on the row, because an operator who cannot see why a sync did nothing will
 * assume it is broken and keep pressing the button.
 */
final class Rate_Limiter {

    /**
     * Table name.
     */
    private static function table(): string {
        global $wpdb;

        return $wpdb->prefix . 'oyc_endpoint_state';
    }

    /**
     * Loads the ledger row for a property and endpoint, creating it if absent.
     *
     * @param  string $property_code Source property code.
     * @param  string $source           Adapter id.
     * @param  string $endpoint         Endpoint key.
     * @return array<string, mixed>
     */
    public static function state(string $property_code, string $source, string $endpoint): array {
        global $wpdb;

        $row = $wpdb->get_row(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT * FROM ' . self::table() . ' WHERE property_code = %s AND source = %s AND endpoint = %s',
                $property_code,
                $source,
                $endpoint
            ),
            ARRAY_A
        );

        if (is_array($row)) {
            return $row;
        }

        $wpdb->insert(
            self::table(),
            [
                'property_code' => $property_code,
                'source'        => $source,
                'endpoint'      => $endpoint,
                'state'         => 'never',
            ],
            ['%s', '%s', '%s', '%s']
        );

        return [
            'property_code'        => $property_code,
            'source'               => $source,
            'endpoint'             => $endpoint,
            'state'                => 'never',
            'calls_today'          => 0,
            'day_bucket'           => null,
            'calls_this_month'     => 0,
            'month_bucket'         => '',
            'calls_ever'           => 0,
            'consecutive_failures' => 0,
            'last_success_at'      => null,
            'last_error_message'   => '',
        ];
    }

    /**
     * May this call be made right now?
     *
     * @param  string $property_code Source property code.
     * @param  string $source           Adapter id.
     * @param  string $endpoint         Endpoint key.
     * @param  bool   $force            Bypass the ceiling, for an explicit operator override.
     * @return array{allowed: bool, reason: string}
     */
    public static function allow(string $property_code, string $source, string $endpoint, bool $force = false): array {
        $policy = Endpoint_Policy::for_endpoint($endpoint);

        if (null === $policy || $force) {
            return ['allowed' => true, 'reason' => ''];
        }

        $state = self::state($property_code, $source, $endpoint);

        if ('day' === $policy['period']) {
            $today = gmdate('Y-m-d');
            $used  = ((string) ($state['day_bucket'] ?? '') === $today) ? (int) $state['calls_today'] : 0;

            if ($used >= $policy['max']) {
                return [
                    'allowed' => false,
                    'reason'  => sprintf(
                        /* translators: 1: calls used, 2: daily ceiling. */
                        __('Daily limit reached: %1$d of %2$d calls used today. The next call is available after midnight UTC.', 'otm-yardi-connect'),
                        $used,
                        $policy['max']
                    ),
                ];
            }

            return ['allowed' => true, 'reason' => ''];
        }

        $month = gmdate('Y-m');
        $used  = ((string) ($state['month_bucket'] ?? '') === $month) ? (int) $state['calls_this_month'] : 0;

        if ($used >= $policy['max']) {
            return [
                'allowed' => false,
                'reason'  => sprintf(
                    /* translators: 1: calls used, 2: monthly ceiling. */
                    __('Monthly limit reached: %1$d of %2$d calls used this month. Content refreshes once a month by design.', 'otm-yardi-connect'),
                    $used,
                    $policy['max']
                ),
            ];
        }

        return ['allowed' => true, 'reason' => ''];
    }

    /**
     * Records that a call was made and how it went.
     *
     * @param string $property_code Source property code.
     * @param string $source           Adapter id.
     * @param string $endpoint         Endpoint key.
     * @param string $result_state     ok, partial, failed or skipped.
     * @param string $message          Failure reason, when there is one.
     */
    public static function record(
        string $property_code,
        string $source,
        string $endpoint,
        string $result_state,
        string $message = ''
    ): void {
        global $wpdb;

        $state = self::state($property_code, $source, $endpoint);

        $today = gmdate('Y-m-d');
        $month = gmdate('Y-m');
        $now   = current_time('mysql', true);

        $calls_today = ((string) ($state['day_bucket'] ?? '') === $today) ? (int) $state['calls_today'] + 1 : 1;
        $calls_month = ((string) ($state['month_bucket'] ?? '') === $month) ? (int) $state['calls_this_month'] + 1 : 1;

        $failed = 'failed' === $result_state;

        $wpdb->update(
            self::table(),
            [
                'state'                => $result_state,
                'last_attempt_at'      => $now,
                'last_success_at'      => $failed ? $state['last_success_at'] : $now,
                'last_failure_at'      => $failed ? $now : $state['last_failure_at'] ?? null,
                'last_error_message'   => $failed ? $message : '',
                'consecutive_failures' => $failed ? (int) $state['consecutive_failures'] + 1 : 0,
                'calls_today'          => $calls_today,
                'day_bucket'           => $today,
                'calls_this_month'     => $calls_month,
                'month_bucket'         => $month,
                'calls_ever'           => (int) $state['calls_ever'] + 1,
            ],
            [
                'property_code' => $property_code,
                'source'        => $source,
                'endpoint'      => $endpoint,
            ],
            ['%s', '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%s', '%d'],
            ['%s', '%s', '%s']
        );
    }

    /**
     * Every ledger row for a property.
     *
     * @param  string $property_code Source property code.
     * @return array<string, array<string, mixed>> Keyed by endpoint.
     */
    public static function for_code(string $property_code): array {
        global $wpdb;

        $rows = $wpdb->get_results(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name.
                'SELECT * FROM ' . self::table() . ' WHERE property_code = %s',
                $property_code
            ),
            ARRAY_A
        ) ?: [];

        $out = [];

        foreach ($rows as $row) {
            $out[(string) $row['endpoint']] = $row;
        }

        return $out;
    }
}
