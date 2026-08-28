<?php
/**
 * The sync schedule and run screen.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Core\Admin_UI;
use OTM\YC\Sources\Dto\Property_DTO;
use OTM\YC\Sources\Source_Registry;
use OTM\YC\Sync\Endpoint_Policy;
use OTM\YC\Sync\Job_Handler;
use OTM\YC\Sync\Run_Manager;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Starts imports and shows a live progress card while one runs.
 */
final class Sync_Page {

    /**
     * Registers action handlers.
     */
    public static function register_hooks(): void {
        add_action('admin_post_oyc_start_sync', [self::class, 'handle_start']);
    }

    /**
     * Renders the screen.
     */
    public static function render(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        $adapter = Source_Registry::active();
        $latest  = Run_Manager::latest();

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::back_link();
        Admin_UI::header(
            __('Sync schedule', 'otm-yardi-connect'),
            __('How often listings refresh, and how to run one now', 'otm-yardi-connect')
        );

        if (null === $adapter) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__('No source is configured, so nothing can sync yet.', 'otm-yardi-connect')
            );
        }

        echo '<div class="otm-layout"><div class="otm-main">';

        self::render_progress_card($latest);

        echo '<div class="otm-card otm-card--accent">';
        echo '<div class="otm-card-title">' . esc_html__('Run a sync now', 'otm-yardi-connect') . '</div>';
        echo '<p>' . esc_html__('A full import refreshes property details, floor plans and units. An availability refresh touches only floor plans and units, which is the part that changes daily.', 'otm-yardi-connect') . '</p>';
        echo '</div>';

        $codes = self::codes($adapter);

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('oyc_start_sync');
        echo '<input type="hidden" name="action" value="oyc_start_sync">';

        Admin_UI::actions_bar(
            '<button type="submit" name="type" value="full_import" class="button otm-btn-primary"' . disabled([] === $codes, true, false) . '>'
                . esc_html__('Run full import', 'otm-yardi-connect') . '</button> '
            . '<button type="submit" name="type" value="availability_refresh" class="button"' . disabled([] === $codes, true, false) . '>'
                . esc_html__('Refresh availability', 'otm-yardi-connect') . '</button>',
            [] === $codes
                ? __('No properties are available from the current source.', 'otm-yardi-connect')
                : sprintf(
                    /* translators: %d: number of properties. */
                    _n(
                        'Runs against %d property. It creates and updates WordPress content, and never deletes a record because a response came back empty.',
                        'Runs against %d properties. It creates and updates WordPress content, and never deletes a record because a response came back empty.',
                        count($codes),
                        'otm-yardi-connect'
                    ),
                    count($codes)
                )
        );

        echo '</form>';

        echo '</div>';

        self::render_aside();

        echo '</div></div></div>';
    }

    /**
     * Renders the live progress card for a running job.
     *
     * @param array<string, mixed>|null $run Latest run row.
     */
    private static function render_progress_card(?array $run): void {
        if (null === $run) {
            return;
        }

        $running = 'running' === (string) $run['status'];

        $total     = max(1, (int) $run['total_steps']);
        $processed = (int) $run['processed_steps'];
        $percent   = (int) floor(($processed / $total) * 100);

        printf(
            '<div class="otm-card" id="oyc-progress" data-run="%d" data-running="%s">',
            (int) $run['id'],
            $running ? '1' : '0'
        );

        echo '<div class="otm-card-title">';
        echo wp_kses_post(Admin_UI::status_badge((string) $run['status']));
        echo ' ' . esc_html(self::run_label((string) $run['type']));
        echo '</div>';

        Admin_UI::progress(
            'oyc-sync',
            $percent,
            sprintf(
                /* translators: 1: properties processed, 2: total, 3: updated, 4: unchanged, 5: skipped, 6: failed. */
                __('%1$d of %2$d properties. %3$d updated, %4$d unchanged, %5$d skipped, %6$d failed.', 'otm-yardi-connect'),
                $processed,
                (int) $run['total_steps'],
                (int) $run['ok_count'],
                (int) $run['unchanged_count'],
                (int) $run['skipped_count'],
                (int) $run['error_count']
            ),
            $running
                ? __('You can leave this page. The sync keeps running.', 'otm-yardi-connect')
                : (string) $run['summary']
        );

        printf(
            '<p><a href="%s">%s</a></p>',
            esc_url(admin_url('admin.php?page=otm-yardi-connect-runs&run=' . (int) $run['id'])),
            esc_html__('View this run in detail', 'otm-yardi-connect')
        );

        echo '</div>';
    }

    /**
     * Supporting column: the ceilings, stated plainly.
     */
    private static function render_aside(): void {
        echo '<div class="otm-aside">';

        echo '<div class="otm-card otm-card--gold">';
        echo '<div class="otm-card-title">' . esc_html__('What Yardi allows', 'otm-yardi-connect') . '</div>';
        echo '<p class="oyc-muted">' . esc_html__('These are Yardi\'s published limits, per property. Exceeding them can get API access suspended, so the plugin counts calls and refuses to go over.', 'otm-yardi-connect') . '</p>';
        echo '<table class="otm-table"><tbody>';

        foreach (Endpoint_Policy::all() as $key => $policy) {
            printf(
                '<tr><td><strong>%s</strong><div class="oyc-muted">%s</div></td></tr>',
                esc_html($policy['label']),
                esc_html(Endpoint_Policy::describe($key))
            );
        }

        echo '</tbody></table></div>';

        echo '<div class="otm-card"><div class="otm-card-title">' . esc_html__('Why not hourly', 'otm-yardi-connect') . '</div>';
        echo '<p class="oyc-muted">' . esc_html__('Availability can refresh twice a day, not every hour. Rather than implying the site is live, show visitors when the data was last updated and link out to RentCafe for real-time availability.', 'otm-yardi-connect') . '</p></div>';

        echo '</div>';
    }

    /**
     * Property codes the active source can reach.
     *
     * @param  object|null $adapter Active adapter.
     * @return array<int, string>
     */
    private static function codes(?object $adapter): array {
        if (null === $adapter) {
            return [];
        }

        $discovered = $adapter->discover_properties();

        $codes = [];

        foreach ($discovered->items as $dto) {
            if ($dto instanceof Property_DTO) {
                $codes[] = $dto->external_id;
            }
        }

        return $codes;
    }

    /**
     * Human label for a run type.
     *
     * @param string $type Run type.
     */
    private static function run_label(string $type): string {
        return 'availability_refresh' === $type
            ? __('Availability refresh', 'otm-yardi-connect')
            : __('Full import', 'otm-yardi-connect');
    }

    /**
     * Starts a run.
     */
    public static function handle_start(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to do this.', 'otm-yardi-connect'));
        }

        check_admin_referer('oyc_start_sync');

        $type = isset($_POST['type']) ? sanitize_key(wp_unslash($_POST['type'])) : 'full_import';

        if (! in_array($type, ['full_import', 'availability_refresh'], true)) {
            $type = 'full_import';
        }

        $codes = self::codes(Source_Registry::active());

        if ([] === $codes) {
            wp_safe_redirect(admin_url('admin.php?page=otm-yardi-connect-sync'));
            exit;
        }

        Job_Handler::start($type, 'manual', $codes);

        wp_safe_redirect(admin_url('admin.php?page=otm-yardi-connect-sync'));
        exit;
    }
}
