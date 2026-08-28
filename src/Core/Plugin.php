<?php
/**
 * Plugin bootstrap and admin menu.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Core;

use OTM\YC\Admin\Activity_Page;
use OTM\YC\Admin\Connection_Page;
use OTM\YC\Admin\Forms_Page;
use OTM\YC\Admin\Hub_Page;
use OTM\YC\Admin\Leads_Page;
use OTM\YC\Admin\Properties_Page;
use OTM\YC\Admin\REST_Controller;
use OTM\YC\Admin\Runs_Page;
use OTM\YC\Admin\Sync_Page;
use OTM\YC\Content\Post_Types;
use OTM\YC\Services\Job_Maintenance;
use OTM\YC\Sync\Job_Handler;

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
        Post_Types::register_hooks();
        Job_Handler::register_hooks();
        REST_Controller::register_hooks();
        Connection_Page::register_hooks();
        Properties_Page::register_hooks();
        Sync_Page::register_hooks();
        Runs_Page::register_hooks();
        Forms_Page::register_hooks();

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

        $screens = [
            'connection' => [__('Connection', 'otm-yardi-connect'), [Connection_Page::class, 'render']],
            'properties' => [__('Properties', 'otm-yardi-connect'), [Properties_Page::class, 'render']],
            'sync'       => [__('Sync schedule', 'otm-yardi-connect'), [Sync_Page::class, 'render']],
            'runs'       => [__('Sync runs', 'otm-yardi-connect'), [Runs_Page::class, 'render']],
            'leads'      => [__('Leads', 'otm-yardi-connect'), [Leads_Page::class, 'render']],
            'forms'      => [__('Forms', 'otm-yardi-connect'), [Forms_Page::class, 'render']],
        ];

        foreach ($screens as $slug => [$label, $callback]) {
            $hook = add_submenu_page(
                self::MENU_SLUG,
                $label,
                $label,
                CAPABILITY,
                self::MENU_SLUG . '-' . $slug,
                $callback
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

        wp_enqueue_script(
            'oyc-admin',
            plugins_url('assets/oyc-admin.js', PLUGIN_FILE),
            [],
            VERSION,
            true
        );

        wp_localize_script('oyc-admin', 'oycAdmin', [
            'ajaxUrl'     => admin_url('admin-ajax.php'),
            'restUrl'     => rest_url('oyc/v1/'),
            'restNonce'   => wp_create_nonce('wp_rest'),
            'testing'     => __('Testing...', 'otm-yardi-connect'),
            'failed'      => __('The test could not be completed.', 'otm-yardi-connect'),
            'lostContact' => __('Lost contact with the server. Reload to see where the run got to.', 'otm-yardi-connect'),
            /* translators: 1: processed, 2: total, 3: updated, 4: unchanged, 5: skipped, 6: failed. */
            'counts'      => __('%1$d of %2$d properties. %3$d updated, %4$d unchanged, %5$d skipped, %6$d failed.', 'otm-yardi-connect'),
        ]);
    }
}
