<?php
/**
 * The forms screen.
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
 * Settings for the built-in lead form and its notifications.
 */
final class Forms_Page {

    public const OPTION_RECIPIENT   = 'oyc_lead_recipient';
    public const OPTION_CONSENT     = 'oyc_lead_consent_text';
    public const OPTION_SUCCESS     = 'oyc_lead_success_text';
    public const OPTION_HONEYPOT    = 'oyc_lead_honeypot';
    public const OPTION_MIN_SECONDS = 'oyc_lead_min_seconds';

    /**
     * Registers the save handler.
     */
    public static function register_hooks(): void {
        add_action('admin_post_oyc_save_forms', [self::class, 'handle_save']);
    }

    /**
     * Default consent wording.
     */
    public static function default_consent(): string {
        return __('I agree to be contacted about availability and leasing at this community.', 'otm-yardi-connect');
    }

    /**
     * Renders the screen.
     */
    public static function render(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to view this page.', 'otm-yardi-connect'));
        }

        echo '<div class="wrap"><div class="otm-wp">';

        Admin_UI::back_link();
        Admin_UI::header(
            __('Forms', 'otm-yardi-connect'),
            __('The built-in lead form, its consent wording and where failures are emailed', 'otm-yardi-connect')
        );

        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag set by our own redirect.
        if (isset($_GET['saved'])) {
            printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html__('Settings saved.', 'otm-yardi-connect'));
        }

        echo '<div class="otm-layout"><div class="otm-main">';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('oyc_save_forms');
        echo '<input type="hidden" name="action" value="oyc_save_forms">';

        echo '<div class="otm-card otm-card--accent">';
        echo '<div class="otm-card-title">' . esc_html__('Where leads go', 'otm-yardi-connect') . '</div>';
        echo '<table class="form-table" role="presentation"><tbody>';

        printf(
            '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>'
                . '<input type="email" class="regular-text" id="%1$s" name="%1$s" value="%3$s">'
                . '<p class="description">%4$s</p></td></tr>',
            esc_attr(self::OPTION_RECIPIENT),
            esc_html__('Fallback email', 'otm-yardi-connect'),
            esc_attr((string) get_option(self::OPTION_RECIPIENT, (string) get_option('admin_email'))),
            esc_html__('Where a lead is sent if delivery to Yardi and HubSpot has been retried and still failed.', 'otm-yardi-connect')
        );

        echo '</tbody></table></div>';

        echo '<div class="otm-card">';
        echo '<div class="otm-card-title">' . esc_html__('What the visitor sees', 'otm-yardi-connect') . '</div>';
        echo '<table class="form-table" role="presentation"><tbody>';

        printf(
            '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>'
                . '<textarea class="large-text" rows="2" id="%1$s" name="%1$s">%3$s</textarea>'
                . '<p class="description">%4$s</p></td></tr>',
            esc_attr(self::OPTION_CONSENT),
            esc_html__('Consent wording', 'otm-yardi-connect'),
            esc_textarea((string) get_option(self::OPTION_CONSENT, self::default_consent())),
            esc_html__('Stored word for word with each submission, so what someone agreed to is reproducible later.', 'otm-yardi-connect')
        );

        printf(
            '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>'
                . '<input type="text" class="large-text" id="%1$s" name="%1$s" value="%3$s">'
                . '<p class="description">%4$s</p></td></tr>',
            esc_attr(self::OPTION_SUCCESS),
            esc_html__('Thank you message', 'otm-yardi-connect'),
            esc_attr((string) get_option(self::OPTION_SUCCESS, __('Thanks. The leasing team will be in touch shortly.', 'otm-yardi-connect'))),
            esc_html__('Shown as soon as the lead is safely stored, without waiting on Yardi or HubSpot.', 'otm-yardi-connect')
        );

        echo '</tbody></table></div>';

        echo '<div class="otm-card">';
        echo '<div class="otm-card-title">' . esc_html__('Spam protection', 'otm-yardi-connect') . '</div>';
        echo '<table class="form-table" role="presentation"><tbody>';

        printf(
            '<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="%2$s" value="1"%3$s> %4$s</label>'
                . '<p class="description">%5$s</p></td></tr>',
            esc_html__('Honeypot', 'otm-yardi-connect'),
            esc_attr(self::OPTION_HONEYPOT),
            checked((bool) get_option(self::OPTION_HONEYPOT, true), true, false),
            esc_html__('Add a hidden field that bots fill in', 'otm-yardi-connect'),
            esc_html__('Suspected spam is stored and flagged rather than discarded, so a real inquiry is never silently thrown away.', 'otm-yardi-connect')
        );

        printf(
            '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>'
                . '<input type="number" min="0" max="30" class="small-text" id="%1$s" name="%1$s" value="%3$d">'
                . '<p class="description">%4$s</p></td></tr>',
            esc_attr(self::OPTION_MIN_SECONDS),
            esc_html__('Minimum fill time', 'otm-yardi-connect'),
            (int) get_option(self::OPTION_MIN_SECONDS, 3),
            esc_html__('Seconds. A form submitted faster than a person could type is treated as spam.', 'otm-yardi-connect')
        );

        echo '</tbody></table></div>';

        Admin_UI::actions_bar(
            '<button type="submit" class="button otm-btn-primary">' . esc_html__('Save settings', 'otm-yardi-connect') . '</button>',
            __('These settings apply to the built-in form. They do not change any Gravity Form on this site.', 'otm-yardi-connect')
        );

        echo '</form>';

        echo '</div><div class="otm-aside">';

        echo '<div class="otm-card"><div class="otm-card-title">' . esc_html__('Gravity Forms', 'otm-yardi-connect') . '</div>';

        if (class_exists('GFForms')) {
            Admin_UI::callout(
                esc_html__('Gravity Forms is active on this site. A Yardi Connect feed will be available on each form once lead delivery is built.', 'otm-yardi-connect'),
                'teal'
            );
        } else {
            echo '<p class="oyc-muted">' . esc_html__('Gravity Forms is not active. The built-in form covers lead capture on its own.', 'otm-yardi-connect') . '</p>';
        }

        echo '<p class="oyc-muted">' . esc_html__('The integration reads your forms and adds a feed. It never rewrites a form you built.', 'otm-yardi-connect') . '</p>';
        echo '</div>';

        echo '</div></div></div></div>';
    }

    /**
     * Saves the form.
     */
    public static function handle_save(): void {
        if (! current_user_can(CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to do this.', 'otm-yardi-connect'));
        }

        check_admin_referer('oyc_save_forms');

        update_option(
            self::OPTION_RECIPIENT,
            isset($_POST[self::OPTION_RECIPIENT]) ? sanitize_email(wp_unslash($_POST[self::OPTION_RECIPIENT])) : '',
            false
        );

        update_option(
            self::OPTION_CONSENT,
            isset($_POST[self::OPTION_CONSENT]) ? sanitize_textarea_field(wp_unslash($_POST[self::OPTION_CONSENT])) : '',
            false
        );

        update_option(
            self::OPTION_SUCCESS,
            isset($_POST[self::OPTION_SUCCESS]) ? sanitize_text_field(wp_unslash($_POST[self::OPTION_SUCCESS])) : '',
            false
        );

        update_option(self::OPTION_HONEYPOT, isset($_POST[self::OPTION_HONEYPOT]), false);

        update_option(
            self::OPTION_MIN_SECONDS,
            isset($_POST[self::OPTION_MIN_SECONDS]) ? max(0, min(30, (int) $_POST[self::OPTION_MIN_SECONDS])) : 3,
            false
        );

        Audit_Logger::log('forms', 'settings_saved', 0, __('Form settings were saved.', 'otm-yardi-connect'));

        wp_safe_redirect(add_query_arg('saved', '1', admin_url('admin.php?page=otm-yardi-connect-forms')));
        exit;
    }
}
