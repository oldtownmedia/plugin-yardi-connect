<?php
/**
 * The connection screen.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Admin;

use OTM\YC\Core\Admin_UI;
use OTM\YC\Services\Audit_Logger;
use OTM\YC\Services\Secrets;
use OTM\YC\Sources\Capability;
use OTM\YC\Sources\Fixture\Fixture_Adapter;
use OTM\YC\Sources\Source_Registry;

use const OTM\YC\CAPABILITY;

defined('ABSPATH') || exit;

/**
 * Chooses the data source, holds credentials, and tests them.
 */
final class Connection_Page {

    public const OPTION_HUBSPOT_TOKEN = 'oyc_hubspot_token';

    /** Yardi credential options, all encrypted at rest. */
    private const YARDI_SECRETS = [
        'oyc_yardi_api_token'   => 'OYC_YARDI_API_TOKEN',
        'oyc_yardi_vendor_user' => 'OYC_YARDI_VENDOR_USER',
        'oyc_yardi_vendor_pass' => 'OYC_YARDI_VENDOR_PASS',
    ];

    /**
     * Registers the save handler.
     */
    public static function register_hooks(): void {
        add_action('admin_post_oyc_save_connection', [self::class, 'handle_save']);
        add_action('wp_ajax_oyc_test_connection', [self::class, 'ajax_test']);
    }

    /**
     * Renders the screen.
     */
    public static function render(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        $active = Source_Registry::active_id();

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::back_link();
        Admin_UI::header(
            __('Connection', 'otm-yardi-connect'),
            __('Choose a data source and test that it can reach your properties', 'otm-yardi-connect')
        );

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by our own redirect.
        if (isset($_GET['saved'])) {
            printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__('Settings saved.', 'otm-yardi-connect'));
        }

        echo '<div class="otm-layout"><div class="otm-main">';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('oyc_save_connection');
        echo '<input type="hidden" name="action" value="oyc_save_connection">';

        echo '<div class="otm-card otm-card--accent">';
        echo '<div class="otm-card-title">' . esc_html__('Data source', 'otm-yardi-connect') . '</div>';
        echo '<table class="form-table" role="presentation"><tbody>';

        echo '<tr><th scope="row"><label for="oyc-source">' . esc_html__('Source', 'otm-yardi-connect') . '</label></th><td>';
        echo '<select name="oyc_source" id="oyc-source">';
        printf('<option value="">%s</option>', esc_html__('Not set', 'otm-yardi-connect'));

        foreach (Source_Registry::all() as $id => $adapter) {
            printf(
                '<option value="%s"%s>%s</option>',
                esc_attr($id),
                selected($active, $id, false),
                esc_html($adapter->get_label())
            );
        }

        echo '</select>';
        echo '<p class="description">' . esc_html__('Sample data lets you build and review the whole site before Yardi credentials exist. It runs through exactly the same parsing the live connection will.', 'otm-yardi-connect') . '</p>';
        echo '</td></tr>';

        echo '</tbody></table></div>';

        Admin_UI::actions_bar(
            '<button type="submit" class="button otm-btn-primary">' . esc_html__('Save settings', 'otm-yardi-connect') . '</button>',
            __('Saving does not contact Yardi or change any content. Use Test connection to check credentials.', 'otm-yardi-connect')
        );

        self::render_yardi_card();
        self::render_hubspot_card();

        echo '</form>';

        echo '</div>';

        self::render_aside();

        echo '</div></div></div>';
    }

    /**
     * Yardi credentials card.
     */
    private static function render_yardi_card(): void {
        echo '<div class="otm-card">';
        echo '<div class="otm-card-title">' . esc_html__('Yardi RentCafe', 'otm-yardi-connect') . '</div>';

        Admin_UI::callout(
            '<strong>' . esc_html__('Not usable yet.', 'otm-yardi-connect') . '</strong> '
            . esc_html__('RentCafe API V2 needs Old Town Media to be an approved Yardi vendor before a client can name us on their token. Until that partnership exists these fields cannot authenticate, so leave the source on sample data.', 'otm-yardi-connect'),
            'gold'
        );

        echo '<table class="form-table" role="presentation"><tbody>';

        self::secret_row('oyc_yardi_api_token', __('API token', 'otm-yardi-connect'), __('From RentCafe Site Manager, Company Level Settings, API Settings.', 'otm-yardi-connect'));

        self::text_row('oyc_yardi_company_code', __('Company code', 'otm-yardi-connect'), __('Starts with a C followed by eleven digits.', 'otm-yardi-connect'));
        self::text_row('oyc_yardi_property_codes', __('Property codes', 'otm-yardi-connect'), __('Comma separated, in the form p012345.', 'otm-yardi-connect'));
        self::text_row('oyc_yardi_vendor_email', __('Vendor identity', 'otm-yardi-connect'), __('The email Yardi has on file for Old Town Media as an approved vendor.', 'otm-yardi-connect'));

        self::secret_row('oyc_yardi_vendor_user', __('Vendor portal user', 'otm-yardi-connect'), __('Old Town Media credentials, not the client\'s. Best kept in wp-config.php.', 'otm-yardi-connect'));
        self::secret_row('oyc_yardi_vendor_pass', __('Vendor portal password', 'otm-yardi-connect'), __('Best kept in wp-config.php so it never reaches a database backup.', 'otm-yardi-connect'));

        echo '</tbody></table>';
        self::test_button('yardi', __('Test Yardi connection', 'otm-yardi-connect'));
        echo '</div>';
    }

    /**
     * HubSpot credentials card.
     */
    private static function render_hubspot_card(): void {
        echo '<div class="otm-card">';
        echo '<div class="otm-card-title">' . esc_html__('HubSpot', 'otm-yardi-connect') . '</div>';
        echo '<table class="form-table" role="presentation"><tbody>';

        self::secret_row(self::OPTION_HUBSPOT_TOKEN, __('Private app token', 'otm-yardi-connect'), __('Needs the crm.objects.contacts read and write scopes.', 'otm-yardi-connect'));

        echo '</tbody></table>';
        self::test_button('hubspot', __('Test HubSpot connection', 'otm-yardi-connect'));
        echo '</div>';
    }

    /**
     * Supporting column.
     */
    private static function render_aside(): void {
        echo '<div class="otm-aside">';

        echo '<div class="otm-card"><div class="otm-card-title">' . esc_html__('How this works', 'otm-yardi-connect') . '</div>';
        echo '<ol style="margin:0;padding-left:18px;">';
        echo '<li>' . esc_html__('Pick a source and save.', 'otm-yardi-connect') . '</li>';
        echo '<li>' . esc_html__('Test the connection to see which properties it can reach.', 'otm-yardi-connect') . '</li>';
        echo '<li>' . esc_html__('Import them on the Properties screen.', 'otm-yardi-connect') . '</li>';
        echo '<li>' . esc_html__('Set the refresh schedule on the Sync screen.', 'otm-yardi-connect') . '</li>';
        echo '</ol></div>';

        $active = Source_Registry::active();

        if (null !== $active) {
            echo '<div class="otm-card"><div class="otm-card-title">' . esc_html__('This source provides', 'otm-yardi-connect') . '</div>';
            echo '<div class="oyc-endpoints">';

            foreach (Capability::cases() as $capability) {
                echo Admin_UI::badge( // phpcs:ignore WordPress.Security.EscapeOutput -- badge() escapes.
                    $capability->label(),
                    $active->supports($capability) ? 'success' : 'neutral'
                );
            }

            echo '</div>';
            echo '<p class="oyc-muted" style="margin-top:10px;">' . esc_html__('Anything greyed out has no endpoint on this source and is entered by hand in WordPress instead.', 'otm-yardi-connect') . '</p>';
            echo '</div>';
        }

        echo '</div>';
    }

    /**
     * Renders a plain text setting row.
     *
     * @param string $option Option name.
     * @param string $label  Field label.
     * @param string $help   One line of help text.
     */
    private static function text_row(string $option, string $label, string $help): void {
        printf(
            '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>'
                . '<input type="text" class="regular-text" id="%1$s" name="%1$s" value="%3$s">'
                . '<p class="description">%4$s</p></td></tr>',
            esc_attr($option),
            esc_html($label),
            esc_attr((string) get_option($option, '')),
            esc_html($help)
        );
    }

    /**
     * Renders a secret row that never echoes the stored value back.
     *
     * @param string $option Option name.
     * @param string $label  Field label.
     * @param string $help   One line of help text.
     */
    private static function secret_row(string $option, string $label, string $help): void {
        $constant   = self::YARDI_SECRETS[$option] ?? ('oyc_hubspot_token' === $option ? 'OYC_HUBSPOT_TOKEN' : '');
        $from_const = '' !== $constant && Secrets::is_from_constant($constant);
        $stored     = (string) get_option($option, '');
        $unreadable = Secrets::is_unreadable($stored);

        echo '<tr><th scope="row"><label for="' . esc_attr($option) . '">' . esc_html($label) . '</label></th><td>';

        if ($from_const) {
            printf(
                '<input type="password" class="regular-text" disabled autocomplete="off" placeholder="%s">',
                esc_attr__('Set in wp-config.php', 'otm-yardi-connect')
            );
        } else {
            printf(
                '<input type="password" class="regular-text" id="%1$s" name="%1$s" value="" autocomplete="off" placeholder="%2$s">',
                esc_attr($option),
                esc_attr('' !== $stored ? __('Saved. Leave blank to keep it.', 'otm-yardi-connect') : __('Not set', 'otm-yardi-connect'))
            );
        }

        echo '<p class="description">' . esc_html($help) . '</p>';

        if ($unreadable) {
            printf(
                '<p class="description" style="color:var(--otm-error);">%s</p>',
                esc_html__('This value can no longer be decrypted, which usually means the site salts were rotated. Enter it again.', 'otm-yardi-connect')
            );
        }

        echo '</td></tr>';
    }

    /**
     * Renders a test button wired to the AJAX handler.
     *
     * @param string $target yardi or hubspot.
     * @param string $label  Button text.
     */
    private static function test_button(string $target, string $label): void {
        printf(
            '<p><button type="button" class="button oyc-test" data-target="%1$s" data-nonce="%2$s">%3$s</button> '
                . '<span class="oyc-test-result oyc-muted" data-for="%1$s" role="status" aria-live="polite"></span></p>',
            esc_attr($target),
            esc_attr(wp_create_nonce('oyc_test_connection')),
            esc_html($label)
        );
    }

    /**
     * Saves the form.
     */
    public static function handle_save(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to do this.', 'otm-yardi-connect'));
        }

        check_admin_referer('oyc_save_connection');

        $source = isset($_POST['oyc_source']) ? sanitize_key(wp_unslash($_POST['oyc_source'])) : '';

        if ('' === $source || null !== Source_Registry::get($source)) {
            update_option(Source_Registry::OPTION, $source, false);
        }

        foreach (['oyc_yardi_company_code', 'oyc_yardi_property_codes', 'oyc_yardi_vendor_email'] as $option) {
            if (isset($_POST[$option])) {
                update_option($option, sanitize_text_field(wp_unslash($_POST[$option])), false);
            }
        }

        foreach (array_merge(array_keys(self::YARDI_SECRETS), [self::OPTION_HUBSPOT_TOKEN]) as $option) {
            if (! isset($_POST[$option])) {
                continue;
            }

            $value = sanitize_text_field(wp_unslash($_POST[$option]));

            // An empty submission means "keep what is stored", so saving one
            // tab cannot silently wipe a credential entered on another.
            if ('' === $value) {
                continue;
            }

            update_option($option, Secrets::encrypt($value), false);
        }

        Audit_Logger::log('connection', 'settings_saved', 0, __('Connection settings were saved.', 'otm-yardi-connect'));

        wp_safe_redirect(add_query_arg('saved', '1', admin_url('admin.php?page=otm-yardi-connect-connection')));
        exit;
    }

    /**
     * Tests a connection over AJAX.
     */
    public static function ajax_test(): void {
        check_ajax_referer('oyc_test_connection', 'nonce');

        if (! current_user_can(CAPABILITY)) {
            wp_send_json_error(['message' => __('You do not have permission to do this.', 'otm-yardi-connect')], 403);
        }

        $target = isset($_POST['target']) ? sanitize_key(wp_unslash($_POST['target'])) : '';

        if ('hubspot' === $target) {
            $token = Secrets::get(self::OPTION_HUBSPOT_TOKEN, 'OYC_HUBSPOT_TOKEN');

            if ('' === $token) {
                wp_send_json_error(['message' => __('No HubSpot token is saved yet.', 'otm-yardi-connect')]);
            }

            wp_send_json_error(['message' => __('HubSpot delivery is not built yet, so there is nothing to test against.', 'otm-yardi-connect')]);
        }

        $adapter = Source_Registry::active();

        if (null === $adapter) {
            wp_send_json_error(['message' => __('Choose a source and save before testing.', 'otm-yardi-connect')]);
        }

        $result = $adapter->test_connection();

        if (! $result->ok) {
            wp_send_json_error(['message' => $result->error_message]);
        }

        $names = (array) ($result->meta['properties'] ?? []);

        wp_send_json_success([
            'message'    => (string) ($result->meta['message'] ?? __('Connection succeeded.', 'otm-yardi-connect')),
            'properties' => array_map('strval', $names),
        ]);
    }

    /**
     * Fixture scenarios available, for the source picker.
     *
     * @return array<int, string>
     */
    public static function scenarios(): array {
        return [Fixture_Adapter::OPTION_SCENARIO];
    }
}
