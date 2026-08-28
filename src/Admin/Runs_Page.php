<?php
/**
 * The sync runs screen and its detail view.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Core\Admin_UI;
use OTM\YC\Sync\Job_Handler;
use OTM\YC\Sync\Run_Manager;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Lists runs, and drills into one run's per-step outcomes.
 */
final class Runs_Page {

    private const PER_PAGE = 20;

    /**
     * Registers action handlers.
     */
    public static function register_hooks(): void {
        add_action('admin_post_oyc_retry_run', [self::class, 'handle_retry']);
    }

    /**
     * Renders the screen.
     */
    public static function render(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view selector.
        $run_id = isset($_GET['run']) ? (int) $_GET['run'] : 0;

        if ($run_id > 0) {
            self::render_detail($run_id);

            return;
        }

        self::render_list();
    }

    /**
     * Renders the run list.
     */
    private static function render_list(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $runs = Run_Manager::recent(self::PER_PAGE, ($paged - 1) * self::PER_PAGE);

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::back_link();
        Admin_UI::header(
            __('Sync runs', 'otm-yardi-connect'),
            __('Every run, what it changed, and why anything failed', 'otm-yardi-connect')
        );

        if ([] === $runs) {
            Admin_UI::empty_state(
                __('No syncs have run yet', 'otm-yardi-connect'),
                __('Each run appears here with its counts, and the reason on the row for anything that failed.', 'otm-yardi-connect'),
                sprintf(
                    '<a class="button otm-btn-primary" href="%s">%s</a>',
                    esc_url(admin_url('admin.php?page=otm-yardi-connect-sync')),
                    esc_html__('Run a sync', 'otm-yardi-connect')
                )
            );

            echo '</div></div>';

            return;
        }

        self::render_repeat_failure_callout($runs);

        echo '<table class="otm-table"><thead><tr>';
        echo '<th>' . esc_html__('Run', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Status', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Result', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Actions', 'otm-yardi-connect') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($runs as $run) {
            $failed = 'failed' === (string) $run['status'];

            printf('<tr%s>', $failed ? ' class="otm-row--failed"' : '');

            printf(
                '<td><strong>%s</strong><div class="oyc-muted">%s</div></td>',
                esc_html(self::label((string) $run['type'])),
                esc_html(self::when((string) $run['created_at']) . ' - ' . (string) $run['trigger_source'])
            );

            printf('<td>%s</td>', wp_kses_post(Admin_UI::status_badge((string) $run['status'])));

            printf(
                '<td>%s<div class="oyc-muted">%s</div></td>',
                esc_html(sprintf(
                    /* translators: 1: updated, 2: unchanged, 3: skipped, 4: failed. */
                    __('%1$d updated, %2$d unchanged, %3$d skipped, %4$d failed', 'otm-yardi-connect'),
                    (int) $run['ok_count'],
                    (int) $run['unchanged_count'],
                    (int) $run['skipped_count'],
                    (int) $run['error_count']
                )),
                esc_html((string) $run['summary'])
            );

            printf(
                '<td><a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=otm-yardi-connect-runs&run=' . (int) $run['id'])),
                esc_html__('View', 'otm-yardi-connect')
            );

            if ($failed) {
                printf(
                    ' | <a href="%s">%s</a>',
                    esc_url(wp_nonce_url(
                        admin_url('admin-post.php?action=oyc_retry_run&run=' . (int) $run['id']),
                        'oyc_retry_run'
                    )),
                    esc_html__('Retry', 'otm-yardi-connect')
                );
            }

            echo '</td></tr>';
        }

        echo '</tbody></table>';

        self::render_pagination($paged);

        echo '</div></div>';
    }

    /**
     * Raises a callout when the same failure keeps recurring.
     *
     * A column of failure counts is not actionable. Repetition is the signal
     * that something is misconfigured rather than merely flaky, so it gets
     * called out with the reason rather than left for the operator to infer.
     *
     * @param array<int, array<string, mixed>> $runs Recent runs.
     */
    private static function render_repeat_failure_callout(array $runs): void {
        $recent = array_slice($runs, 0, 3);

        if (count($recent) < 3) {
            return;
        }

        $summaries = array_unique(array_map(static fn(array $r): string => (string) $r['summary'], $recent));
        $statuses  = array_unique(array_map(static fn(array $r): string => (string) $r['status'], $recent));

        if (['failed'] !== array_values($statuses) || count($summaries) > 1) {
            return;
        }

        Admin_UI::callout(
            '<strong>' . esc_html__('The last three runs failed the same way.', 'otm-yardi-connect') . '</strong> '
            . esc_html(reset($summaries)) . ' '
            . esc_html__('Check the source credentials on the Connection screen before running again.', 'otm-yardi-connect'),
            'gold'
        );
    }

    /**
     * Renders one run's steps.
     *
     * @param int $run_id Run id.
     */
    private static function render_detail(int $run_id): void {
        $run = Run_Manager::get($run_id);

        echo '<div class="wrap"><div class="otm-wp">';

        printf(
            '<a class="otm-back" href="%s">&larr; %s</a>',
            esc_url(admin_url('admin.php?page=otm-yardi-connect-runs')),
            esc_html__('Sync runs', 'otm-yardi-connect')
        );

        if (null === $run) {
            Admin_UI::header(__('Run not found', 'otm-yardi-connect'));
            Admin_UI::empty_state(
                __('That run no longer exists', 'otm-yardi-connect'),
                __('History is purged after the retention window set on the Sync screen.', 'otm-yardi-connect')
            );

            echo '</div></div>';

            return;
        }

        Admin_UI::header(
            self::label((string) $run['type']),
            self::when((string) $run['created_at']) . ' - ' . (string) $run['summary']
        );

        if (! (bool) $run['delete_safe_all']) {
            Admin_UI::callout(
                '<strong>' . esc_html__('Existing records were kept.', 'otm-yardi-connect') . '</strong> '
                . esc_html__('At least one response was not authoritative, so nothing was retired even though records were missing from it. This is deliberate: an empty or failed response must never be able to remove a property\'s inventory.', 'otm-yardi-connect'),
                'gold'
            );
        }

        $items = Run_Manager::items_for($run_id);

        if ([] === $items) {
            Admin_UI::empty_state(__('No steps were recorded', 'otm-yardi-connect'));
            echo '</div></div>';

            return;
        }

        echo '<table class="otm-table"><thead><tr>';
        echo '<th>' . esc_html__('Step', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Status', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Result', 'otm-yardi-connect') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($items as $item) {
            $failed = 'failed' === (string) $item['status'];

            printf('<tr%s>', $failed ? ' class="otm-row--failed"' : '');

            printf(
                '<td><strong>%s</strong><div class="oyc-muted"><code>%s</code></div></td>',
                esc_html((string) $item['endpoint']),
                esc_html((string) $item['external_id'])
            );

            printf('<td>%s</td>', wp_kses_post(Admin_UI::status_badge((string) $item['status'])));

            printf('<td>%s</td>', esc_html((string) $item['message']));

            echo '</tr>';
        }

        echo '</tbody></table>';

        echo '</div></div>';
    }

    /**
     * Renders pagination.
     *
     * @param int $paged Current page.
     */
    private static function render_pagination(int $paged): void {
        $pages = (int) ceil(Run_Manager::count() / self::PER_PAGE);

        if ($pages < 2) {
            return;
        }

        $base = admin_url('admin.php?page=otm-yardi-connect-runs');

        echo '<p class="oyc-pagination">';

        if ($paged > 1) {
            printf('<a class="button" href="%s">%s</a> ', esc_url(add_query_arg('paged', $paged - 1, $base)), esc_html__('Previous', 'otm-yardi-connect'));
        }

        if ($paged < $pages) {
            printf('<a class="button" href="%s">%s</a>', esc_url(add_query_arg('paged', $paged + 1, $base)), esc_html__('Next', 'otm-yardi-connect'));
        }

        echo '</p>';
    }

    /**
     * Re-runs a failed run's scope.
     */
    public static function handle_retry(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to do this.', 'otm-yardi-connect'));
        }

        check_admin_referer('oyc_retry_run');

        $run_id = isset($_GET['run']) ? (int) $_GET['run'] : 0;
        $run    = $run_id > 0 ? Run_Manager::get($run_id) : null;

        if (null === $run) {
            wp_safe_redirect(admin_url('admin.php?page=otm-yardi-connect-runs'));
            exit;
        }

        $scope = json_decode((string) $run['scope'], true);
        $codes = is_array($scope) ? array_map('strval', (array) ($scope['codes'] ?? [])) : [];

        if ([] === $codes) {
            wp_safe_redirect(admin_url('admin.php?page=otm-yardi-connect-runs'));
            exit;
        }

        Job_Handler::start((string) $run['type'], 'manual', $codes);

        wp_safe_redirect(admin_url('admin.php?page=otm-yardi-connect-sync'));
        exit;
    }

    /**
     * Human label for a run type.
     *
     * @param string $type Run type.
     */
    private static function label(string $type): string {
        return 'availability_refresh' === $type
            ? __('Availability refresh', 'otm-yardi-connect')
            : __('Full import', 'otm-yardi-connect');
    }

    /**
     * Formats a GMT datetime in the site's timezone.
     *
     * @param string $gmt Datetime in GMT.
     */
    private static function when(string $gmt): string {
        $ts = strtotime($gmt . ' UTC');

        return false === $ts ? '' : (string) wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $ts);
    }
}
