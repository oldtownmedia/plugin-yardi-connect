<?php
/**
 * Activation, schema creation and in-place upgrades.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Core;

use OTM\YC\Content\Post_Types;
use OTM\YC\Services\Job_Maintenance;

use const OTM\YC\AS_GROUP;
use const OTM\YC\CAPABILITY;
use const OTM\YC\CAPABILITY_CONTENT;
use const OTM\YC\DB_VERSION;
use const OTM\YC\VERSION;

defined('ABSPATH') || exit;

/**
 * Creates and migrates the plugin's tables and capabilities.
 */
final class Installer {

    /** Option holding the installed schema version. */
    public const OPTION_DB_VERSION = 'oyc_db_version';

    /** Option holding the plugin version whose rewrite rules were last flushed. */
    public const OPTION_REWRITE_VERSION = 'oyc_rewrite_version';

    /**
     * Runs on activation.
     */
    public static function activate(): void {
        self::install_tables();
        self::grant_capabilities();

        update_option(self::OPTION_DB_VERSION, DB_VERSION, false);

        Job_Maintenance::schedule();

        // Register the content types before flushing, or their rewrite rules
        // are not in the set being written and every property URL 404s until
        // permalinks are saved by hand.
        Post_Types::register();
        flush_rewrite_rules();

        update_option(self::OPTION_REWRITE_VERSION, VERSION, false);
    }

    /**
     * Runs on deactivation.
     *
     * Cancels by Action Scheduler group rather than by hook. Cancelling by hook
     * misses any follow-up tick a running job scheduled for itself, which is
     * exactly the state a sync is usually in when someone deactivates.
     */
    public static function deactivate(): void {
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions('', [], AS_GROUP);
        }

        flush_rewrite_rules();
    }

    /**
     * Applies pending schema changes without needing a deactivate/reactivate cycle.
     *
     * Hooked on admin_init so a plugin updated by uploading a new zip, which
     * never fires the activation hook, still migrates.
     */
    public static function maybe_upgrade(): void {
        self::maybe_flush_rewrites();

        $installed = (int) get_option(self::OPTION_DB_VERSION, 0);

        if ($installed === DB_VERSION) {
            return;
        }

        global $wpdb;

        /*
         * Schema 2 re-keys the endpoint ledger from property_post_id to
         * property_code. dbDelta can add a column but will not drop one or
         * rebuild a unique index, and this table holds only derived call
         * counters, so recreating it is both simpler and safe: the worst case
         * is that a property's daily budget resets once.
         */
        if ($installed > 0 && $installed < 2) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- internal table name, one-time migration.
            $wpdb->query("DROP TABLE IF EXISTS {$wpdb->prefix}oyc_endpoint_state");
        }

        self::install_tables();
        self::grant_capabilities();

        update_option(self::OPTION_DB_VERSION, DB_VERSION, false);

        // Re-arm in case the recurring action was lost to a cancelled group.
        Job_Maintenance::schedule();
    }

    /**
     * Flushes rewrite rules once per plugin version.
     *
     * Activation flushes, but updating a plugin by uploading a new zip never
     * fires the activation hook, so the content types register after the rules
     * were last written and every property and floor plan URL answers 404
     * until someone happens to open Settings, Permalinks. Keying the flush on
     * the plugin version makes it happen once per update, on an admin request,
     * rather than never or on every page load.
     */
    private static function maybe_flush_rewrites(): void {
        if ((string) get_option(self::OPTION_REWRITE_VERSION, '') === VERSION) {
            return;
        }

        flush_rewrite_rules();

        update_option(self::OPTION_REWRITE_VERSION, VERSION, false);
    }

    /**
     * Grants the plugin capabilities to administrators.
     */
    private static function grant_capabilities(): void {
        $admin = get_role('administrator');

        if (! $admin instanceof \WP_Role) {
            return;
        }

        $admin->add_cap(CAPABILITY);
        $admin->add_cap(CAPABILITY_CONTENT);

        // Editors can maintain specials and unlock fields, but not credentials.
        $editor = get_role('editor');

        if ($editor instanceof \WP_Role) {
            $editor->add_cap(CAPABILITY_CONTENT);
        }
    }

    /**
     * Creates or migrates every table via dbDelta.
     */
    private static function install_tables(): void {
        global $wpdb;

        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $charset = $wpdb->get_charset_collate();
        $p       = $wpdb->prefix;

        /*
         * Note on varchar(191) for every external identifier: these columns sit
         * in unique and lookup indexes, and utf8mb4 uses four bytes per
         * character, so 191 is the longest a single indexed column can be on
         * the 767-byte index limit older MySQL installs still enforce.
         */
        $schema = [];

        // Generic Action Scheduler job state, polled by the progress UI.
        $schema[] = "CREATE TABLE {$p}oyc_jobs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(64) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            progress longtext NOT NULL,
            payload longtext NOT NULL,
            hook varchar(128) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY type_status (type, status),
            KEY updated_at (updated_at)
        ) $charset;";

        $schema[] = "CREATE TABLE {$p}oyc_activity_log (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            user_id bigint(20) unsigned NOT NULL DEFAULT 0,
            context varchar(64) NOT NULL DEFAULT '',
            action varchar(64) NOT NULL DEFAULT '',
            object_id bigint(20) unsigned NOT NULL DEFAULT 0,
            detail text NOT NULL,
            ip varchar(45) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY context_action (context, action),
            KEY created_at (created_at)
        ) $charset;";

        // One row per sync invocation.
        $schema[] = "CREATE TABLE {$p}oyc_sync_runs (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            type varchar(32) NOT NULL DEFAULT '',
            trigger_source varchar(20) NOT NULL DEFAULT '',
            scope longtext NOT NULL,
            status varchar(20) NOT NULL DEFAULT 'pending',
            total_steps int(10) unsigned NOT NULL DEFAULT 0,
            processed_steps int(10) unsigned NOT NULL DEFAULT 0,
            ok_count int(10) unsigned NOT NULL DEFAULT 0,
            unchanged_count int(10) unsigned NOT NULL DEFAULT 0,
            skipped_count int(10) unsigned NOT NULL DEFAULT 0,
            error_count int(10) unsigned NOT NULL DEFAULT 0,
            media_count int(10) unsigned NOT NULL DEFAULT 0,
            delete_safe_all tinyint(1) NOT NULL DEFAULT 1,
            job_id bigint(20) unsigned NOT NULL DEFAULT 0,
            created_by bigint(20) unsigned NOT NULL DEFAULT 0,
            summary text NOT NULL,
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            started_at datetime DEFAULT NULL,
            completed_at datetime DEFAULT NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY created_at (created_at)
        ) $charset;";

        /*
         * One row per step. The fetch phase stages its normalized DTOs in
         * `payload` so the apply phase, and any later retry of it, never has to
         * re-call a rate-limited endpoint. `payload` is cleared on success.
         */
        $schema[] = "CREATE TABLE {$p}oyc_sync_items (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            run_id bigint(20) unsigned NOT NULL DEFAULT 0,
            property_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            entity varchar(20) NOT NULL DEFAULT '',
            endpoint varchar(64) NOT NULL DEFAULT '',
            external_id varchar(191) NOT NULL DEFAULT '',
            object_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            phase varchar(10) NOT NULL DEFAULT 'fetch',
            status varchar(20) NOT NULL DEFAULT 'pending',
            action varchar(20) NOT NULL DEFAULT '',
            message text NOT NULL,
            error_code varchar(64) NOT NULL DEFAULT '',
            http_status smallint(5) unsigned NOT NULL DEFAULT 0,
            delete_safe tinyint(1) NOT NULL DEFAULT 0,
            payload longtext NOT NULL,
            previous longtext NOT NULL,
            duration_ms int(10) unsigned NOT NULL DEFAULT 0,
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            KEY run_status (run_id, status),
            KEY object_post_id (object_post_id),
            KEY property_endpoint (property_post_id, endpoint)
        ) $charset;";

        /*
         * The identity store. wp_postmeta cannot express a two-column unique
         * constraint, so meta is not authoritative for identity: this is. A
         * duplicate insert fails at the database rather than silently minting a
         * second property, which is the hole Rent Fetch leaves open by taking
         * [0] from an unconstrained meta_query.
         */
        $schema[] = "CREATE TABLE {$p}oyc_object_map (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            object_type varchar(20) NOT NULL DEFAULT '',
            source varchar(32) NOT NULL DEFAULT '',
            external_id varchar(191) NOT NULL DEFAULT '',
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            parent_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            payload_hash char(40) NOT NULL DEFAULT '',
            missing_runs smallint(5) unsigned NOT NULL DEFAULT 0,
            first_seen_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            last_seen_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY identity (object_type, source, external_id),
            KEY post_id (post_id),
            KEY parent_post_id (parent_post_id)
        ) $charset;";

        /*
         * The rate-limit ledger. Yardi publishes per-property ceilings that
         * differ by two orders of magnitude (twice a day for availability,
         * once a month for images, once ever for the deep-link endpoints), and
         * reserves the right to disable access for exceeding them. These
         * counters are what the limiter reads before every call.
         *
         * Keyed on the source's own property code rather than a WordPress post
         * id, because the ledger has to work before a property is imported. A
         * post id is zero until the first successful fetch, so keying on it
         * makes every unimported property share one counter and the first one
         * to run exhausts the budget for all of them.
         */
        $schema[] = "CREATE TABLE {$p}oyc_endpoint_state (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            property_code varchar(191) NOT NULL DEFAULT '',
            source varchar(32) NOT NULL DEFAULT '',
            endpoint varchar(64) NOT NULL DEFAULT '',
            state varchar(20) NOT NULL DEFAULT 'never',
            last_attempt_at datetime DEFAULT NULL,
            last_success_at datetime DEFAULT NULL,
            last_failure_at datetime DEFAULT NULL,
            last_error_code varchar(64) NOT NULL DEFAULT '',
            last_error_message text NOT NULL,
            consecutive_failures smallint(5) unsigned NOT NULL DEFAULT 0,
            calls_today smallint(5) unsigned NOT NULL DEFAULT 0,
            day_bucket date DEFAULT NULL,
            calls_this_month smallint(5) unsigned NOT NULL DEFAULT 0,
            month_bucket char(7) NOT NULL DEFAULT '',
            calls_ever int(10) unsigned NOT NULL DEFAULT 0,
            payload_hash char(40) NOT NULL DEFAULT '',
            PRIMARY KEY  (id),
            UNIQUE KEY prop_endpoint (property_code, source, endpoint),
            KEY state (state)
        ) $charset;";

        $schema[] = "CREATE TABLE {$p}oyc_fees (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            property_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source varchar(32) NOT NULL DEFAULT 'manual',
            external_id varchar(191) NOT NULL DEFAULT '',
            category varchar(32) NOT NULL DEFAULT '',
            name varchar(191) NOT NULL DEFAULT '',
            amount_min decimal(10,2) DEFAULT NULL,
            amount_max decimal(10,2) DEFAULT NULL,
            frequency varchar(32) NOT NULL DEFAULT '',
            is_refundable tinyint(1) NOT NULL DEFAULT 0,
            is_required tinyint(1) NOT NULL DEFAULT 1,
            applies_to varchar(20) NOT NULL DEFAULT 'property',
            applies_to_id bigint(20) unsigned NOT NULL DEFAULT 0,
            notes text NOT NULL,
            sort_order smallint(5) unsigned NOT NULL DEFAULT 0,
            updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY fee_identity (property_post_id, source, external_id),
            KEY property_post_id (property_post_id)
        ) $charset;";

        /*
         * Two-stage media dedupe. The URL hash avoids the download entirely for
         * a URL we have seen; the content hash catches the same image served
         * from two different URLs, which Yardi does routinely.
         */
        $schema[] = "CREATE TABLE {$p}oyc_media_map (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            url_hash char(40) NOT NULL DEFAULT '',
            content_hash char(40) NOT NULL DEFAULT '',
            attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
            source_url text NOT NULL,
            kind varchar(32) NOT NULL DEFAULT '',
            first_seen_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            last_seen_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY url_hash (url_hash),
            KEY content_hash (content_hash),
            KEY attachment_id (attachment_id)
        ) $charset;";

        /*
         * Slug history. post_name is written once at insert and never
         * regenerated from the API title, so a Yardi-side rename cannot
         * silently change a live URL. When a human does rename something, the
         * old path lands here and is served as a 301 on the next 404.
         */
        $schema[] = "CREATE TABLE {$p}oyc_slug_history (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            old_path varchar(191) NOT NULL DEFAULT '',
            new_path varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY old_path (old_path),
            KEY post_id (post_id)
        ) $charset;";

        /*
         * Leads are written here before any external call is made. If this
         * insert succeeds the visitor sees success, whatever Yardi or HubSpot
         * do afterwards. This table is the system of record.
         */
        $schema[] = "CREATE TABLE {$p}oyc_leads (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            uuid char(36) NOT NULL DEFAULT '',
            source varchar(32) NOT NULL DEFAULT '',
            form_id varchar(64) NOT NULL DEFAULT '',
            entry_id bigint(20) unsigned NOT NULL DEFAULT 0,
            property_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            floorplan_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            unit_post_id bigint(20) unsigned NOT NULL DEFAULT 0,
            first_name varchar(191) NOT NULL DEFAULT '',
            last_name varchar(191) NOT NULL DEFAULT '',
            email varchar(191) NOT NULL DEFAULT '',
            phone varchar(64) NOT NULL DEFAULT '',
            move_in_date date DEFAULT NULL,
            desired_beds decimal(3,1) DEFAULT NULL,
            desired_baths decimal(3,1) DEFAULT NULL,
            price_min int(10) unsigned DEFAULT NULL,
            price_max int(10) unsigned DEFAULT NULL,
            preferred_contact varchar(20) NOT NULL DEFAULT '',
            message text NOT NULL,
            consent_marketing tinyint(1) NOT NULL DEFAULT 0,
            consent_text text NOT NULL,
            consent_at datetime DEFAULT NULL,
            ip varchar(45) NOT NULL DEFAULT '',
            user_agent text NOT NULL,
            page_url text NOT NULL,
            referrer text NOT NULL,
            landing_page text NOT NULL,
            utm_source varchar(191) NOT NULL DEFAULT '',
            utm_medium varchar(191) NOT NULL DEFAULT '',
            utm_campaign varchar(191) NOT NULL DEFAULT '',
            utm_term varchar(191) NOT NULL DEFAULT '',
            utm_content varchar(191) NOT NULL DEFAULT '',
            click_id varchar(191) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'received',
            spam_score smallint(5) unsigned NOT NULL DEFAULT 0,
            is_spam tinyint(1) NOT NULL DEFAULT 0,
            raw longtext NOT NULL,
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY uuid (uuid),
            KEY email (email),
            KEY created_at (created_at),
            KEY property_post_id (property_post_id),
            KEY status_spam (status, is_spam)
        ) $charset;";

        /*
         * One row per destination per lead, each retried independently so a
         * HubSpot outage never blocks a Yardi guest card. The unique key is
         * what makes the claim-before-send update atomic, so two overlapping
         * Action Scheduler runners cannot double-post a metered guest card.
         */
        $schema[] = "CREATE TABLE {$p}oyc_lead_deliveries (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            lead_id bigint(20) unsigned NOT NULL DEFAULT 0,
            destination varchar(32) NOT NULL DEFAULT '',
            status varchar(20) NOT NULL DEFAULT 'pending',
            attempts smallint(5) unsigned NOT NULL DEFAULT 0,
            max_attempts smallint(5) unsigned NOT NULL DEFAULT 8,
            next_attempt_at datetime DEFAULT NULL,
            first_attempt_at datetime DEFAULT NULL,
            last_attempt_at datetime DEFAULT NULL,
            http_status smallint(5) unsigned NOT NULL DEFAULT 0,
            error_code varchar(64) NOT NULL DEFAULT '',
            error_message text NOT NULL,
            response_excerpt text NOT NULL,
            remote_id varchar(191) NOT NULL DEFAULT '',
            created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            updated_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
            PRIMARY KEY  (id),
            UNIQUE KEY lead_destination (lead_id, destination),
            KEY status_next (status, next_attempt_at)
        ) $charset;";

        foreach ($schema as $table) {
            dbDelta($table);
        }
    }
}
