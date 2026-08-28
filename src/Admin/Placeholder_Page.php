<?php
/**
 * Screens that are registered but not built yet.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Core\Admin_UI;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Renders an honest "not built yet" screen for a hub destination.
 *
 * These exist because a hub card that links to an unregistered page slug does
 * not show a friendly message: WordPress hard-stops with "Sorry, you are not
 * allowed to access this page", which reads as a permissions fault rather than
 * unfinished work. Registering the page and saying plainly what will live here
 * costs almost nothing and keeps the hub navigable while the real screens are
 * built.
 */
final class Placeholder_Page {

    /**
     * Definitions keyed by page slug suffix.
     *
     * @var array<string, array{title: string, subtitle: string, body: string, milestone: string}>
     */
    private const PAGES = [
        'connection' => [
            'title'     => 'Connection',
            'subtitle'  => 'Yardi and HubSpot credentials',
            'body'      => 'Yardi credentials with a test that lists the property codes your token can actually see, HubSpot private app token, and the field mapping.',
            'milestone' => 'Next up, alongside the source adapter.',
        ],
        'properties' => [
            'title'     => 'Properties',
            'subtitle'  => 'Which properties sync, and how they are mapped',
            'body'      => 'The properties your credentials can reach, with per-property sync on or off, a WordPress slug, and a pause that keeps a property without syncing it.',
            'milestone' => 'Arrives with the data model.',
        ],
        'sync'       => [
            'title'     => 'Sync schedule',
            'subtitle'  => 'How often listings refresh',
            'body'      => 'Schedule controls showing the ceiling Yardi allows for each endpoint, a full import, and live progress while a run is going.',
            'milestone' => 'Arrives with the sync engine.',
        ],
        'runs'       => [
            'title'     => 'Sync runs',
            'subtitle'  => 'Every run and what it changed',
            'body'      => 'A row per run with its counts, the reason on the row for anything that failed, a retry, and a drill-down to each record touched.',
            'milestone' => 'Arrives with the sync engine.',
        ],
        'leads'      => [
            'title'     => 'Leads',
            'subtitle'  => 'Every submission and where it went',
            'body'      => 'Each lead with its Yardi and HubSpot delivery status tracked separately, the retry history, and a resend for anything that did not land.',
            'milestone' => 'Arrives with the lead pipeline.',
        ],
        'forms'      => [
            'title'     => 'Forms',
            'subtitle'  => 'The built-in form and its delivery',
            'body'      => 'Fields, spam protection, the consent text recorded with each submission, notification recipients, and the Gravity Forms feed when that plugin is active.',
            'milestone' => 'Arrives with the lead pipeline.',
        ],
    ];

    /**
     * Page slug suffixes that have a placeholder.
     *
     * @return array<int, string>
     */
    public static function slugs(): array {
        return array_keys(self::PAGES);
    }

    /**
     * Menu label for a slug.
     *
     * @param string $slug Page slug suffix.
     */
    public static function label(string $slug): string {
        return self::PAGES[$slug]['title'] ?? $slug;
    }

    /**
     * Returns a render callback bound to one slug.
     *
     * @param  string $slug Page slug suffix.
     * @return callable():void
     */
    public static function renderer(string $slug): callable {
        return static function () use ($slug): void {
            self::render($slug);
        };
    }

    /**
     * Renders one placeholder screen.
     *
     * @param string $slug Page slug suffix.
     */
    private static function render(string $slug): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        $page = self::PAGES[$slug] ?? null;

        if (null === $page) {
            return;
        }

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::back_link();
        Admin_UI::header($page['title'], $page['subtitle']);

        Admin_UI::empty_state(
            __('This screen is not built yet', 'otm-yardi-connect'),
            $page['body'] . ' ' . $page['milestone'],
            sprintf(
                '<a class="button" href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=otm-yardi-connect')),
                esc_html__('Back to the dashboard', 'otm-yardi-connect')
            )
        );

        echo '</div></div>';
    }
}
