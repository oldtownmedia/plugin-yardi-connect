<?php
/**
 * The activity log screen.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Core\Admin_UI;
use OTM\YC\Services\Audit_Logger;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Full activity log, reached from the hub rather than the menu.
 */
final class Activity_Page {

    private const PER_PAGE = 50;

    /**
     * Renders the screen.
     */
    public static function render(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        // Read-only filtering, no state change, so no nonce is required here.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $context = isset($_GET['context']) ? sanitize_key(wp_unslash($_GET['context'])) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $rows = Audit_Logger::query([
            'context' => $context,
            'limit'   => self::PER_PAGE,
            'offset'  => ($paged - 1) * self::PER_PAGE,
        ]);

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::back_link();
        Admin_UI::header(
            __('Activity log', 'otm-yardi-connect'),
            __('Every sync run, lead delivery and settings change', 'otm-yardi-connect')
        );

        if ([] === $rows) {
            Admin_UI::empty_state(
                __('No activity recorded', 'otm-yardi-connect'),
                __('Events appear here as syncs run and leads arrive.', 'otm-yardi-connect')
            );

            echo '</div></div>';

            return;
        }

        echo '<table class="otm-table"><thead><tr>';
        echo '<th>' . esc_html__('When', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Area', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('What happened', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Who', 'otm-yardi-connect') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($rows as $row) {
            $user = (int) $row['user_id'] > 0 ? get_userdata((int) $row['user_id']) : false;

            printf(
                '<tr><td>%s</td><td>%s</td><td>%s<div class="oyc-muted">%s</div></td><td>%s</td></tr>',
                esc_html(self::local_time((string) $row['created_at'])),
                esc_html((string) $row['context']),
                esc_html((string) $row['detail']),
                esc_html((string) $row['action']),
                esc_html($user ? $user->display_name : __('System', 'otm-yardi-connect'))
            );
        }

        echo '</tbody></table>';

        self::render_pagination($context, $paged);

        echo '</div></div>';
    }

    /**
     * Renders previous and next links.
     *
     * @param string $context Current area filter.
     * @param int    $paged   Current page number.
     */
    private static function render_pagination(string $context, int $paged): void {
        $total = Audit_Logger::count($context);
        $pages = (int) ceil($total / self::PER_PAGE);

        if ($pages < 2) {
            return;
        }

        $base = admin_url('admin.php?page=otm-yardi-connect-activity');

        if ('' !== $context) {
            $base = add_query_arg('context', $context, $base);
        }

        echo '<p class="oyc-pagination">';

        if ($paged > 1) {
            printf(
                '<a class="button" href="%s">%s</a> ',
                esc_url(add_query_arg('paged', $paged - 1, $base)),
                esc_html__('Previous', 'otm-yardi-connect')
            );
        }

        if ($paged < $pages) {
            printf(
                '<a class="button" href="%s">%s</a>',
                esc_url(add_query_arg('paged', $paged + 1, $base)),
                esc_html__('Next', 'otm-yardi-connect')
            );
        }

        echo '</p>';
    }

    /**
     * Formats a GMT datetime in the site's timezone.
     *
     * @param string $gmt_datetime Datetime in GMT.
     */
    private static function local_time(string $gmt_datetime): string {
        $timestamp = strtotime($gmt_datetime . ' UTC');

        if (false === $timestamp) {
            return '';
        }

        return wp_date(
            (string) get_option('date_format') . ' ' . (string) get_option('time_format'),
            $timestamp
        ) ?: '';
    }
}
