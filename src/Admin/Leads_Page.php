<?php
/**
 * The leads screen.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Core\Admin_UI;
use OTM\YC\Leads\Lead_Repository;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Every submission with its per-destination delivery status.
 */
final class Leads_Page {

    private const PER_PAGE = 25;

    /**
     * Renders the screen.
     */
    public static function render(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only pagination.
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;

        $leads = Lead_Repository::recent(self::PER_PAGE, ($paged - 1) * self::PER_PAGE);

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::back_link();
        Admin_UI::header(
            __('Leads', 'otm-yardi-connect'),
            __('Every submission, and whether it reached Yardi and HubSpot', 'otm-yardi-connect')
        );

        Admin_UI::callout(
            esc_html__('Every lead is written here before any external call is made, so a submission is never lost because Yardi or HubSpot was down. Delivery to each destination is tracked separately and retried on its own.', 'otm-yardi-connect')
        );

        if ([] === $leads) {
            Admin_UI::empty_state(
                __('No leads yet', 'otm-yardi-connect'),
                __('Submissions through the plugin form or a connected Gravity Form appear here with their delivery status.', 'otm-yardi-connect'),
                sprintf(
                    '<a class="button" href="%s">%s</a>',
                    esc_url(admin_url('admin.php?page=otm-yardi-connect-forms')),
                    esc_html__('Set up the form', 'otm-yardi-connect')
                )
            );

            echo '</div></div>';

            return;
        }

        echo '<table class="otm-table"><thead><tr>';
        echo '<th>' . esc_html__('Received', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Name', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Interest', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('Yardi', 'otm-yardi-connect') . '</th>';
        echo '<th>' . esc_html__('HubSpot', 'otm-yardi-connect') . '</th>';
        echo '</tr></thead><tbody>';

        foreach ($leads as $lead) {
            $deliveries = Lead_Repository::deliveries((int) $lead['id']);

            printf(
                '<tr><td>%s</td><td><strong>%s</strong><div class="oyc-muted">%s</div></td><td>%s</td>',
                esc_html((string) $lead['created_at']),
                esc_html(trim((string) $lead['first_name'] . ' ' . (string) $lead['last_name'])),
                esc_html((string) $lead['email']),
                esc_html(get_the_title((int) $lead['property_post_id']) ?: '')
            );

            foreach (['yardi', 'hubspot'] as $destination) {
                $row = $deliveries[$destination] ?? null;

                if (null === $row) {
                    printf('<td>%s</td>', wp_kses_post(Admin_UI::badge(__('Not queued', 'otm-yardi-connect'), 'neutral')));
                    continue;
                }

                printf(
                    '<td><div class="oyc-delivery">%s<span class="oyc-muted">%s</span></div></td>',
                    wp_kses_post(Admin_UI::status_badge((string) $row['status'])),
                    esc_html((string) $row['error_message'])
                );
            }

            echo '</tr>';
        }

        echo '</tbody></table>';

        echo '</div></div>';
    }
}
