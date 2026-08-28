<?php
/**
 * Plugin bootstrap and admin menu.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Core;

use OTM\YC\Admin\Activity_Page;
use OTM\YC\Admin\Hub_Page;
use OTM\YC\Admin\Placeholder_Page;
use OTM\YC\Services\Job_Maintenance;

use const OTM\YC\CAPABILITY;
use const OTM\YC\PLUGIN_FILE;
use const OTM\YC\VERSION;

defined('ABSPATH') || exit;

/**
 * Wires the plugin together.
 */
final class Plugin {

    /** Hub menu slug. Every sub-page hangs off this. */
    public const MENU_SLUG = 'otm-yardi-connect';

    /**
     * Singleton instance.
     *
     * @var self|null
     */
    private static ?self $instance = null;

    /**
     * Screen hook suffixes for our own pages.
     *
     * The admin stylesheet is enqueued only when the current hook is in here,
     * so nothing this plugin ships can leak into the rest of wp-admin.
     *
     * @var array<string, string>
     */
    private array $page_hooks = [];

    /**
     * Singleton accessor.
     */
    public static function instance(): self {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Private: use instance().
     */
    private function __construct() {}

    /**
     * Registers hooks.
     */
    public function init(): void {
        load_plugin_textdomain('otm-yardi-connect', false, dirname(plugin_basename(PLUGIN_FILE)) . '/languages');

        Job_Maintenance::register_hooks();

        add_action('admin_init', [Installer::class, 'maybe_upgrade']);
        add_action('admin_menu', [$this, 'register_admin_menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_assets']);
    }

    /**
     * Registers the hub and its sub-pages.
     */
    public function register_admin_menu(): void {
        $this->page_hooks['hub'] = (string) add_menu_page(
            __('Yardi Connect', 'otm-yardi-connect'),
            __('Yardi Connect', 'otm-yardi-connect'),
            CAPABILITY,
            self::MENU_SLUG,
            [Hub_Page::class, 'render'],
            'dashicons-building',
            58
        );

        // Rename the auto-created first submenu so it does not repeat the menu label.
        add_submenu_page(
            self::MENU_SLUG,
            __('Yardi Connect', 'otm-yardi-connect'),
            __('Dashboard', 'otm-yardi-connect'),
            CAPABILITY,
            self::MENU_SLUG,
            [Hub_Page::class, 'render']
        );

        /*
         * Every hub destination is registered, including the ones that are not
         * built yet. An unregistered page slug does not degrade gracefully:
         * admin.php hard-stops with "Sorry, you are not allowed to access this
         * page", which reads as a permissions fault. A registered page that
         * says plainly what will live there is the honest version.
         */
        foreach (Placeholder_Page::slugs() as $slug) {
            $hook = add_submenu_page(
                self::MENU_SLUG,
                Placeholder_Page::label($slug),
                Placeholder_Page::label($slug),
                CAPABILITY,
                self::MENU_SLUG . '-' . $slug,
                Placeholder_Page::renderer($slug)
            );

            if (is_string($hook)) {
                $this->page_hooks[$slug] = $hook;
            }
        }

        /*
         * The activity log stays a real submenu item.
         *
         * The tempting pattern is to register it and then call
         * remove_submenu_page(), so it gets a hook suffix and our stylesheet
         * while staying out of the nav. That breaks it: admin.php resolves the
         * capability for a page by walking the $submenu global, so a page
         * removed from $submenu fails user_can_access_admin_page() and answers
         * a direct hit with "Sorry, you are not allowed to access this page".
         * The hub's own View all activity link is a direct hit, so the link
         * would 403 for an administrator.
         *
         * A visible nav item is a smaller cost than a broken link. The hub
         * still treats activity as a drill-down: five rows and a link, not a
         * full log.
         */
        $activity = add_submenu_page(
            self::MENU_SLUG,
            __('Activity log', 'otm-yardi-connect'),
            __('Activity log', 'otm-yardi-connect'),
            CAPABILITY,
            self::MENU_SLUG . '-activity',
            [Activity_Page::class, 'render']
        );

        if (is_string($activity)) {
            $this->page_hooks['activity'] = $activity;
        }
    }

    /**
     * Registers a sub-page hook so its screen receives our assets.
     *
     * @param string $id   Internal page id.
     * @param string $hook Screen hook suffix returned by add_submenu_page().
     */
    public function register_page_hook(string $id, string $hook): void {
        $this->page_hooks[$id] = $hook;
    }

    /**
     * Enqueues admin assets, on our screens only.
     *
     * @param string $hook Current screen hook suffix.
     */
    public function enqueue_admin_assets(string $hook): void {
        if (! in_array($hook, $this->page_hooks, true)) {
            return;
        }

        wp_enqueue_style(
            'otm-wp-admin',
            plugins_url('assets/otm-wp-admin.css', PLUGIN_FILE),
            [],
            VERSION
        );

        wp_enqueue_style(
            'oyc-admin',
            plugins_url('assets/oyc-admin.css', PLUGIN_FILE),
            ['otm-wp-admin'],
            VERSION
        );
    }
}
