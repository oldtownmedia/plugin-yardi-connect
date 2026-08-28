<?php
/**
 * The hub screen.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Core\Admin_UI;
use OTM\YC\Core\Plugin;
use OTM\YC\Services\Audit_Logger;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Renders the hub: tools grouped by job, each with a last-run footer, plus a
 * short recent-activity list.
 */
final class Hub_Page {

    /**
     * Renders the screen.
     */
    public static function render(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        $connected = self::is_connected();

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::header(
            __('Yardi Connect', 'otm-yardi-connect'),
            __('Sync Yardi RentCafe listings into WordPress and deliver leads to Yardi and HubSpot', 'otm-yardi-connect'),
            sprintf(
                '<a class="button" href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=' . Plugin::MENU_SLUG . '-connection')),
                esc_html__('Settings', 'otm-yardi-connect')
            )
        );

        /*
         * System state is WordPress's job, so an unconfigured connection is a
         * native notice rather than an OTM callout.
         */
        if (! $connected) {
            printf(
                '<div class="notice notice-warning"><p>%s</p></div>',
                esc_html__('No Yardi connection is configured yet. Add your credentials on the Connection screen, or switch the source to Fixtures to work with sample data.', 'otm-yardi-connect')
            );
        }

        self::render_group(
            __('Connection and properties', 'otm-yardi-connect'),
            [
                [
                    'title' => __('Connection', 'otm-yardi-connect'),
                    'text'  => __('Yardi and HubSpot credentials, with a test for each.', 'otm-yardi-connect'),
                    'slug'  => 'connection',
                    'meta'  => $connected
                        ? __('Connected', 'otm-yardi-connect')
                        : __('Needs setup', 'otm-yardi-connect'),
                ],
                [
                    'title' => __('Properties', 'otm-yardi-connect'),
                    'text'  => __('Choose which properties sync, and pause any you are not ready to publish.', 'otm-yardi-connect'),
                    'slug'  => 'properties',
                    'meta'  => __('No properties mapped yet', 'otm-yardi-connect'),
                ],
            ]
        );

        self::render_group(
            __('Sync', 'otm-yardi-connect'),
            [
                [
                    'title' => __('Sync schedule', 'otm-yardi-connect'),
                    'text'  => __('How often availability and content refresh, within the limits Yardi allows.', 'otm-yardi-connect'),
                    'slug'  => 'sync',
                    'meta'  => __('Not scheduled', 'otm-yardi-connect'),
                ],
                [
                    'title' => __('Sync runs', 'otm-yardi-connect'),
                    'text'  => __('Every run, what it changed, and why anything failed.', 'otm-yardi-connect'),
                    'slug'  => 'runs',
                    'meta'  => __('Never run', 'otm-yardi-connect'),
                ],
            ]
        );

        self::render_group(
            __('Leads', 'otm-yardi-connect'),
            [
                [
                    'title' => __('Leads', 'otm-yardi-connect'),
                    'text'  => __('Every submission, its delivery status, and a resend for anything that did not land.', 'otm-yardi-connect'),
                    'slug'  => 'leads',
                    'meta'  => __('No leads yet', 'otm-yardi-connect'),
                ],
                [
                    'title' => __('Forms', 'otm-yardi-connect'),
                    'text'  => __('The built-in form, spam protection, consent text and notifications.', 'otm-yardi-connect'),
                    'slug'  => 'forms',
                    'meta'  => __('Using defaults', 'otm-yardi-connect'),
                ],
            ]
        );

        self::render_activity();

        echo '</div></div>';
    }

    /**
     * Renders one group of tool cards.
     *
     * @param string                                                                     $label Group heading.
     * @param array<int, array{title: string, text: string, slug: string, meta: string}> $cards Cards.
     */
    private static function render_group(string $label, array $cards): void {
        echo '<div class="otm-section-label">' . esc_html($label) . '</div>';
        echo '<div class="oyc-card-grid">';

        foreach ($cards as $card) {
            $url = admin_url('admin.php?page=' . Plugin::MENU_SLUG . '-' . $card['slug']);

            echo '<div class="otm-card otm-card--accent">';
            echo '<div class="otm-card-title">' . esc_html($card['title']) . '</div>';
            echo '<p>' . esc_html($card['text']) . '</p>';

            Admin_UI::card_meta(
                $card['meta'],
                sprintf('<a href="%s">%s</a>', esc_url($url), esc_html__('Open', 'otm-yardi-connect'))
            );

            echo '</div>';
        }

        echo '</div>';
    }

    /**
     * Renders the recent activity list, capped short with a link to the rest.
     */
    private static function render_activity(): void {
        $rows = Audit_Logger::query(['limit' => 5]);

        echo '<div class="otm-section-label">' . esc_html__('Recent activity', 'otm-yardi-connect') . '</div>';

        if ([] === $rows) {
            Admin_UI::empty_state(
                __('Nothing has happened yet', 'otm-yardi-connect'),
                __('Sync runs, lead deliveries and setting changes appear here as they happen.', 'otm-yardi-connect')
            );

            return;
        }

        echo '<table class="otm-table"><tbody>';

        foreach ($rows as $row) {
            printf(
                '<tr><td><strong>%s</strong><div class="oyc-muted">%s</div></td><td>%s</td></tr>',
                esc_html((string) $row['detail']),
                esc_html(self::relative_time((string) $row['created_at'])),
                esc_html((string) $row['context'])
            );
        }

        echo '</tbody></table>';

        printf(
            '<p><a href="%s">%s</a></p>',
            esc_url(admin_url('admin.php?page=' . Plugin::MENU_SLUG . '-activity')),
            esc_html__('View all activity', 'otm-yardi-connect')
        );
    }

    /**
     * Formats a GMT datetime as a relative phrase.
     *
     * @param string $gmt_datetime Datetime in GMT.
     */
    private static function relative_time(string $gmt_datetime): string {
        $timestamp = strtotime($gmt_datetime . ' UTC');

        if (false === $timestamp) {
            return '';
        }

        return sprintf(
            /* translators: %s: human-readable time difference, for example "2 hours". */
            __('%s ago', 'otm-yardi-connect'),
            human_time_diff($timestamp, time())
        );
    }

    /**
     * Is a source configured?
     */
    private static function is_connected(): bool {
        return '' !== (string) get_option('oyc_source', '');
    }
}
