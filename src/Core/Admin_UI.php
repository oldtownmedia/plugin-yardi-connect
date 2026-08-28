<?php
/**
 * Shared markup helpers for the standard OTM screen anatomy.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Core;

defined('ABSPATH') || exit;

/**
 * Back link, header, environment banner, empty state, card meta, actions bar
 * and badges, so the admin screens stop hand-writing the same blocks.
 *
 * Ported from plugin-site-build-toolkit's Core\Admin_UI.
 *
 * Gold budget: gold appears at most once per screen. env_banner() spends the
 * slot on dev and staging, so a screen showing it must not also render an
 * .otm-btn-cta or a gold callout. The one thing that outranks the banner is a
 * repeated-failure callout: when both would show, keep the callout gold and
 * render nothing gold in the banner's place.
 */
final class Admin_UI {

    /**
     * Every sub-page links back to the hub above its title.
     *
     * @param string $label Link text. Defaults to the hub name.
     */
    public static function back_link(string $label = ''): void {
        printf(
            '<a class="otm-back" href="%s">&larr; %s</a>',
            esc_url(admin_url('admin.php?page=otm-yardi-connect')),
            esc_html('' !== $label ? $label : __('Yardi Connect', 'otm-yardi-connect'))
        );
    }

    /**
     * Screen header: title, optional subtitle, optional right-aligned actions.
     *
     * @param string $title        Screen title.
     * @param string $subtitle     Optional one-line description.
     * @param string $actions_html Pre-escaped HTML for the right side.
     */
    public static function header(string $title, string $subtitle = '', string $actions_html = ''): void {
        echo '<div class="otm-header"><div>';
        echo '<h1 class="otm-title">' . esc_html($title) . '</h1>';

        if ('' !== $subtitle) {
            echo '<div class="otm-subtitle">' . esc_html($subtitle) . '</div>';
        }

        echo '</div>';

        if ('' !== $actions_html) {
            echo '<div>' . $actions_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- caller escapes.
        }

        echo '</div>';

        /*
         * WordPress relocates every .notice on the page to sit just after the
         * first h1 it finds, unless a .wp-header-end marker says otherwise.
         * Without this, core drops notices inside .otm-header between the title
         * and the subtitle, which splits the header's flex row in half and
         * leaves the subtitle stranded below the notice. The marker is the
         * documented way to say "notices go here", and it renders as nothing.
         */
        echo '<hr class="wp-header-end">';
    }

    /**
     * Environment banner for screens whose tools write destructively.
     *
     * @param string $consequence One sentence naming what writes to this install.
     */
    public static function env_banner(string $consequence = ''): void {
        $env  = function_exists('wp_get_environment_type') ? wp_get_environment_type() : 'production';
        $host = (string) wp_parse_url(home_url(), PHP_URL_HOST);

        printf(
            '<div class="otm-env%s"><span>%s %s</span></div>',
            'production' === $env ? ' otm-env--production' : '',
            sprintf(
                /* translators: %s: site host name. */
                esc_html__('This install is %s.', 'otm-yardi-connect'),
                '<strong>' . esc_html($host) . '</strong>'
            ),
            esc_html($consequence)
        );
    }

    /**
     * Empty state: one sentence saying what will appear, plus at most one action.
     *
     * @param string $title       What is empty.
     * @param string $text        One sentence on what will appear here.
     * @param string $action_html Pre-escaped action HTML.
     */
    public static function empty_state(string $title, string $text = '', string $action_html = ''): void {
        echo '<div class="otm-empty">';
        echo '<div class="otm-empty-title">' . esc_html($title) . '</div>';

        if ('' !== $text) {
            echo '<div class="otm-empty-text">' . esc_html($text) . '</div>';
        }

        if ('' !== $action_html) {
            echo '<div class="otm-empty-action">' . $action_html . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput -- caller escapes.
        }

        echo '</div>';
    }

    /**
     * Card footer strip carrying last-run text and an optional right-aligned link.
     *
     * @param string $text      Status or last-run text.
     * @param string $link_html Pre-escaped HTML, for example an Open link.
     */
    public static function card_meta(string $text, string $link_html = ''): void {
        echo '<div class="otm-card-meta"><span>' . esc_html($text) . '</span>';

        if ('' !== $link_html) {
            echo '<span>' . $link_html . '</span>'; // phpcs:ignore WordPress.Security.EscapeOutput -- caller escapes.
        }

        echo '</div>';
    }

    /**
     * Actions bar attached to the bottom of a form card.
     *
     * The note is required on destructive tools: it states what the primary
     * button will and will not do.
     *
     * @param string $buttons_html Pre-escaped button HTML.
     * @param string $note         Consequence line shown beside the buttons.
     */
    public static function actions_bar(string $buttons_html, string $note = ''): void {
        echo '<div class="otm-actions">' . $buttons_html; // phpcs:ignore WordPress.Security.EscapeOutput -- caller escapes.

        if ('' !== $note) {
            echo '<span class="otm-actions-note">' . esc_html($note) . '</span>';
        }

        echo '</div>';
    }

    /**
     * Status badge.
     *
     * @param string $label   Badge text.
     * @param string $variant One of neutral, success, warning, error, info, running.
     */
    public static function badge(string $label, string $variant = 'neutral'): string {
        $allowed = ['neutral', 'success', 'warning', 'error', 'info', 'running'];

        if (! in_array($variant, $allowed, true)) {
            $variant = 'neutral';
        }

        return sprintf(
            '<span class="otm-badge otm-badge--%s">%s</span>',
            esc_attr($variant),
            esc_html($label)
        );
    }

    /**
     * Maps an internal status onto a badge variant and label.
     *
     * @param string $status Internal status key.
     */
    public static function status_badge(string $status): string {
        $map = [
            'pending'       => ['neutral', __('Queued', 'otm-yardi-connect')],
            'running'       => ['running', __('Running', 'otm-yardi-connect')],
            'complete'      => ['success', __('Complete', 'otm-yardi-connect')],
            'ok'            => ['success', __('OK', 'otm-yardi-connect')],
            'unchanged'     => ['neutral', __('No change', 'otm-yardi-connect')],
            'skipped'       => ['warning', __('Skipped', 'otm-yardi-connect')],
            'not_permitted' => ['neutral', __('Not available', 'otm-yardi-connect')],
            'partial'       => ['warning', __('Partial', 'otm-yardi-connect')],
            'failed'        => ['error', __('Failed', 'otm-yardi-connect')],
            'cancelled'     => ['neutral', __('Cancelled', 'otm-yardi-connect')],
            'delivered'     => ['success', __('Delivered', 'otm-yardi-connect')],
            'abandoned'     => ['error', __('Not delivered', 'otm-yardi-connect')],
            'never'         => ['neutral', __('Never run', 'otm-yardi-connect')],
        ];

        [$variant, $label] = $map[$status] ?? ['neutral', ucfirst(str_replace('_', ' ', $status))];

        return self::badge($label, $variant);
    }

    /**
     * Inline callout for tips and context.
     *
     * System state belongs in a native .notice instead. Gold marks a warning
     * that needs the operator's attention and spends the screen's gold budget.
     *
     * @param string $html    Pre-sanitized callout body.
     * @param string $variant One of default, gold, teal.
     */
    public static function callout(string $html, string $variant = 'default'): void {
        $class = 'otm-callout';

        if ('gold' === $variant || 'teal' === $variant) {
            $class .= ' otm-callout--' . $variant;
        }

        printf(
            '<div class="%s">%s</div>',
            esc_attr($class),
            wp_kses_post($html)
        );
    }

    /**
     * Determinate progress bar with a counts line.
     *
     * A run must never be invisible until it lands in a history table, so every
     * screen that starts background work renders this while the job runs.
     *
     * @param string $id      DOM id prefix for the bar and its meta line.
     * @param int    $percent Completion, 0 to 100.
     * @param string $counts  For example "59 of 129 records, 57 updated, 2 skipped".
     * @param string $note    Estimate plus whether it is safe to leave the page.
     */
    public static function progress(string $id, int $percent, string $counts = '', string $note = ''): void {
        $percent = max(0, min(100, $percent));

        printf(
            '<div class="otm-progress" id="%1$s-track" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="%2$d">'
                . '<div class="otm-progress-bar" id="%1$s-bar" style="width:%2$d%%;"></div></div>',
            esc_attr($id),
            (int) $percent
        );

        echo '<div class="otm-progress-meta">';
        echo '<span id="' . esc_attr($id) . '-counts">' . esc_html($counts) . '</span>';
        echo '<span id="' . esc_attr($id) . '-note">' . esc_html($note) . '</span>';
        echo '</div>';
    }
}
