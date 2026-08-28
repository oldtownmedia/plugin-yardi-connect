<?php
/**
 * The properties screen.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Content\Meta;
use OTM\YC\Content\Object_Map;
use OTM\YC\Content\Post_Types;
use OTM\YC\Core\Admin_UI;
use OTM\YC\Services\Audit_Logger;
use OTM\YC\Sources\Dto\Property_DTO;
use OTM\YC\Sources\Source_Registry;
use OTM\YC\Sync\Endpoint_Policy;
use OTM\YC\Sync\Job_Handler;
use OTM\YC\Sync\Rate_Limiter;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Lists what the source can reach, what is imported, and each one's sync state.
 */
final class Properties_Page {

    /**
     * Registers action handlers.
     */
    public static function register_hooks(): void {
        add_action('admin_post_oyc_sync_property', [self::class, 'handle_sync_one']);
    }

    /**
     * Renders the screen.
     */
    public static function render(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        $adapter = Source_Registry::active();

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::back_link();
        Admin_UI::header(
            __('Properties', 'otm-yardi-connect'),
            __('What your source can reach, and what is live in WordPress', 'otm-yardi-connect')
        );

        if (null === $adapter) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__('No source is configured, so there is nothing to list yet.', 'otm-yardi-connect')
            );

            Admin_UI::empty_state(
                __('No source configured', 'otm-yardi-connect'),
                __('Choose a data source and the properties it can reach will be listed here.', 'otm-yardi-connect'),
                sprintf(
                    '<a class="button otm-btn-primary" href="%s">%s</a>',
                    esc_url(admin_url('admin.php?page=otm-yardi-connect-connection')),
                    esc_html__('Open Connection', 'otm-yardi-connect')
                )
            );

            echo '</div></div>';

            return;
        }

        $discovered = $adapter->discover_properties();

        if (! $discovered->ok) {
            printf('<div class="notice notice-error"><p>%s</p></div>', esc_html($discovered->error_message));
        }

        $rows = [];

        foreach ($discovered->items as $dto) {
            if (! $dto instanceof Property_DTO) {
                continue;
            }

            $post_id = Object_Map::resolve('property', $adapter->get_id(), $dto->external_id) ?? 0;

            $rows[] = [
                'dto'     => $dto,
                'post_id' => $post_id,
            ];
        }

        if ([] === $rows) {
            Admin_UI::empty_state(
                __('This source can see no properties', 'otm-yardi-connect'),
                __('For a live Yardi connection this usually means the property is not marked web visible in RentCafe, or has not been attached to the vendor token.', 'otm-yardi-connect')
            );

            echo '</div></div>';

            return;
        }

        echo '<table class="otm-table"><thead><tr>';
        echo '<th>' . esc_html__('Property', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Code', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('In WordPress', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Endpoints', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Actions', 'otm-yardi-connect') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            self::render_row($row['dto'], (int) $row['post_id']);
        }

        echo '</tbody></table>';

        echo '</div></div>';
    }

    /**
     * Renders one property row.
     *
     * @param Property_DTO $dto     Discovered property.
     * @param int          $post_id Mapped post id, or zero.
     */
    private static function render_row(Property_DTO $dto, int $post_id): void {
        echo '<tr>';

        printf(
            '<td><strong>%s</strong><div class="oyc-muted">%s</div></td>',
            esc_html($dto->name),
            esc_html(trim($dto->city . ', ' . $dto->state, ', '))
        );

        printf('<td><code>%s</code></td>', esc_html($dto->external_id));

        if ($post_id > 0) {
            $floorplans = Object_Map::count('floorplan', $post_id);
            $units      = Object_Map::count('unit', $post_id);

            printf(
                '<td>%s<div class="oyc-muted">%s</div></td>',
                wp_kses_post(Admin_UI::badge(__('Imported', 'otm-yardi-connect'), 'success')),
                esc_html(sprintf(
                    /* translators: 1: floor plan count, 2: unit count. */
                    __('%1$d floor plans, %2$d units', 'otm-yardi-connect'),
                    $floorplans,
                    $units
                ))
            );
        } else {
            printf('<td>%s</td>', wp_kses_post(Admin_UI::badge(__('Not imported', 'otm-yardi-connect'), 'neutral')));
        }

        echo '<td><div class="oyc-endpoints">';

        $states = Rate_Limiter::for_code($dto->external_id);

        foreach (array_keys(Endpoint_Policy::all()) as $endpoint) {
            $state = $states[$endpoint]['state'] ?? 'never';

            $variant = match ($state) {
                'ok'      => 'success',
                'failed'  => 'error',
                'skipped' => 'warning',
                default   => 'neutral',
            };

            $policy = Endpoint_Policy::for_endpoint($endpoint);

            echo Admin_UI::badge((string) ($policy['label'] ?? $endpoint), $variant); // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
        }

        echo '</div></td>';

        echo '<td>';

        printf(
            '<a href="%s">%s</a>',
            esc_url(wp_nonce_url(
                admin_url('admin-post.php?action=oyc_sync_property&code=' . rawurlencode($dto->external_id)),
                'oyc_sync_property'
            )),
            esc_html__('Sync now', 'otm-yardi-connect')
        );

        if ($post_id > 0) {
            printf(
                ' | <a href="%s">%s</a>',
                esc_url((string) get_edit_post_link($post_id)),
                esc_html__('Edit', 'otm-yardi-connect')
            );
        }

        echo '</td>';

        echo '</tr>';
    }

    /**
     * Runs a full import for one property.
     */
    public static function handle_sync_one(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to do this.', 'otm-yardi-connect'));
        }

        check_admin_referer('oyc_sync_property');

        $code = isset($_GET['code']) ? sanitize_text_field(wp_unslash($_GET['code'])) : '';

        if ('' === $code) {
            wp_safe_redirect(admin_url('admin.php?page=otm-yardi-connect-properties'));
            exit;
        }

        $started = Job_Handler::start('full_import', 'manual', [$code]);

        Audit_Logger::log('sync', 'manual_property_sync', $started['run_id'], sprintf(
            /* translators: %s: property code. */
            __('Manual sync queued for %s.', 'otm-yardi-connect'),
            $code
        ));

        wp_safe_redirect(admin_url('admin.php?page=otm-yardi-connect-sync&run=' . $started['run_id']));
        exit;
    }
}
