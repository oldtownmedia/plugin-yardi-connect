<?php
/**
 * Plugin Name:       OTM Yardi Connect
 * Plugin URI:        https://github.com/oldtownmedia/plugin-yardi-connect
 * Description:       Syncs property, floor plan, unit, pricing, availability, specials and fee data from Yardi RentCafe into native WordPress content, and delivers leads to Yardi guest cards, HubSpot and a local log with in-plugin retry.
 * Version:           0.2.2
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Old Town Media
 * Author URI:        https://oldtownmediainc.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       otm-yardi-connect
 * Domain Path:       /languages
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC;

defined('ABSPATH') || exit;

/*
 * Double-load guard.
 *
 * A GitHub release zip extracts to "plugin-yardi-connect/" while a "Download
 * ZIP" of the branch extracts to "plugin-yardi-connect-main/". Both can end up
 * in wp-content/plugins at once, and activating the second one fatals on the
 * redeclared classes. Bail with a notice that names both directories instead.
 */
if (defined(__NAMESPACE__ . '\\PLUGIN_FILE')) {
    add_action('admin_notices', static function (): void {
        printf(
            '<div class="notice notice-error"><p>%s</p><p><code>%s</code><br><code>%s</code></p></div>',
            esc_html__('OTM Yardi Connect is installed twice. Deactivate and delete one of these copies, then reload.', 'otm-yardi-connect'),
            esc_html(dirname(constant(__NAMESPACE__ . '\\PLUGIN_FILE'))),
            esc_html(__DIR__)
        );
    });

    return;
}

const PLUGIN_FILE = __FILE__;

define(__NAMESPACE__ . '\\PLUGIN_DIR', __DIR__);

/**
 * The version lives in the plugin header and nowhere else.
 *
 * The release workflow verifies that the pushed tag matches this header, so a
 * hardcoded duplicate here would be a second source of truth that can silently
 * drift. Read it back out instead.
 */
define(
    __NAMESPACE__ . '\\VERSION',
    (string) (get_file_data(__FILE__, ['Version' => 'Version'], 'plugin')['Version'] ?: '0.0.0')
);

/** Schema version. Bump when a table changes; Installer::maybe_upgrade() compares it. */
const DB_VERSION = 1;

/** Capability for sync, credentials and destructive tools. */
const CAPABILITY = 'manage_yardi_connect';

/** Capability for editing synced content and specials without touching sync settings. */
const CAPABILITY_CONTENT = 'edit_yardi_content';

/** Prefix for post meta. Leading underscore keeps these out of the custom fields UI. */
const META_PREFIX = '_oyc_';

/** Action Scheduler group. Deactivation cancels by group, so this must be stable. */
const AS_GROUP = 'oyc';

require_once __DIR__ . '/vendor/autoload.php';

/*
 * Template tags are required here rather than through Composer's "files"
 * autoload. That entry runs the moment vendor/autoload.php is loaded, and the
 * file begins with the standard ABSPATH guard, so on the CLI it silently exits
 * the whole process. That takes PHPStan, PHPUnit and any tooling down with it,
 * with no output and a zero exit code, which is a genuinely awful thing to
 * debug. Loading it from here keeps the guard honest and the tooling working.
 */
require_once __DIR__ . '/includes/template-tags.php';

/*
 * Action Scheduler has no Composer "files" autoload entry, so requiring the
 * autoloader is not enough: its bootstrap has to be pulled in explicitly, and
 * only after the autoloader so its own classes resolve. Guarded because another
 * plugin (WooCommerce, or another OTM toolkit) may have loaded it first, in
 * which case the highest version registered wins and this one steps aside.
 */
if (! class_exists('ActionScheduler_Versions', false)) {
    $oyc_action_scheduler = __DIR__ . '/vendor/woocommerce/action-scheduler/action-scheduler.php';

    if (file_exists($oyc_action_scheduler)) {
        require_once $oyc_action_scheduler;
    }

    unset($oyc_action_scheduler);
}

register_activation_hook(__FILE__, [Core\Installer::class, 'activate']);
register_deactivation_hook(__FILE__, [Core\Installer::class, 'deactivate']);

add_action('plugins_loaded', static function (): void {
    Core\Plugin::instance()->init();
});
