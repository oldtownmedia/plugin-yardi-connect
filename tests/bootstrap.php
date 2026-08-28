<?php
/**
 * PHPUnit bootstrap for the pure-PHP unit tests.
 *
 * These tests deliberately do not load WordPress. Everything under test here is
 * self-contained logic (crypto, parsing, backoff maths), and the handful of
 * WordPress functions it touches are stubbed below. Integration tests that need
 * a real database live separately and run under wp-env.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');

require_once dirname(__DIR__) . '/vendor/autoload.php';

if (! function_exists('wp_salt')) {
    /**
     * Deterministic stand-in for WordPress salts.
     *
     * @param string $scheme Salt scheme.
     */
    function wp_salt(string $scheme = 'auth'): string {
        return 'test-salt-for-' . $scheme;
    }
}

if (! function_exists('__')) {
    /**
     * Pass-through translation stub.
     *
     * @param string $text   Text.
     * @param string $domain Text domain.
     */
    function __(string $text, string $domain = 'default'): string {
        return $text;
    }
}
