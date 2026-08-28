<?php
/**
 * Admin REST routes.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Sync\Run_Manager;
use WP_REST_Request;
use WP_REST_Response;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Serves run progress to the admin polling loop.
 */
final class REST_Controller {

    private const NAMESPACE = 'oyc/v1';

    /**
     * Registers routes.
     */
    public static function register_hooks(): void {
        add_action('rest_api_init', [self::class, 'register_routes']);
    }

    /**
     * Declares the status route.
     */
    public static function register_routes(): void {
        register_rest_route(self::NAMESPACE, '/run/(?P<id>\d+)', [
            'methods'             => 'GET',
            'callback'            => [self::class, 'get_run'],
            'permission_callback' => static fn(): bool => current_user_can(CAPABILITY),
            'args'                => [
                'id' => [
                    'validate_callback' => static fn($value): bool => is_numeric($value),
                ],
            ],
        ]);
    }

    /**
     * Returns a run's current state.
     *
     * @param WP_REST_Request $request Request.
     */
    public static function get_run(WP_REST_Request $request): WP_REST_Response {
        $run = Run_Manager::get((int) $request['id']);

        if (null === $run) {
            return new WP_REST_Response(['error' => 'not_found'], 404);
        }

        $total     = max(1, (int) $run['total_steps']);
        $processed = (int) $run['processed_steps'];

        return new WP_REST_Response([
            'status'    => (string) $run['status'],
            'running'   => 'running' === (string) $run['status'],
            'percent'   => (int) floor(($processed / $total) * 100),
            'processed' => $processed,
            'total'     => (int) $run['total_steps'],
            'ok'        => (int) $run['ok_count'],
            'unchanged' => (int) $run['unchanged_count'],
            'skipped'   => (int) $run['skipped_count'],
            'failed'    => (int) $run['error_count'],
            'summary'   => (string) $run['summary'],
        ]);
    }
}
