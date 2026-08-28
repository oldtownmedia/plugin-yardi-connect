<?php
/**
 * Encryption at rest for stored credentials.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Services;

defined('ABSPATH') || exit;

/**
 * Symmetric encryption for credentials held in the options table.
 *
 * Ported from plugin-connexion-freshworks-bridge's includes/helpers.php, with
 * one addition: that version returns an empty string on any failure, so a
 * tampered value and "nothing stored" are indistinguishable. An HMAC tag over
 * the IV and ciphertext, checked with hash_equals before decrypting, makes it
 * fail closed and detectable instead.
 *
 * The key derives from wp_salt('auth'), which already lives in wp-config.php,
 * so there is no second secret to manage. The consequence is that rotating the
 * WordPress salts invalidates every stored credential: is_unreadable() exists
 * so the admin can say so plainly rather than reporting a confusing auth error.
 */
final class Secrets {

    private const CIPHER = 'aes-256-cbc';

    /** Bytes of HMAC-SHA256 kept as the tag. */
    private const TAG_LENGTH = 32;

    /**
     * Encrypts a value for storage.
     *
     * Layout is iv . tag . ciphertext, base64 encoded. The IV is fixed length
     * for the cipher and the tag is fixed length for the hash, so both can be
     * sliced back off without a delimiter that could collide with the payload.
     *
     * @param string $plaintext Value to encrypt.
     */
    public static function encrypt(string $plaintext): string {
        if ('' === $plaintext) {
            return '';
        }

        $iv_length = (int) openssl_cipher_iv_length(self::CIPHER);
        $iv        = openssl_random_pseudo_bytes($iv_length);

        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, self::encryption_key(), OPENSSL_RAW_DATA, $iv);

        if (false === $ciphertext) {
            return '';
        }

        $tag = hash_hmac('sha256', $iv . $ciphertext, self::signing_key(), true);

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- envelope encoding for ciphertext, not obfuscation.
        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypts a stored value.
     *
     * @param  string $stored Base64 envelope produced by encrypt().
     * @return string Empty string when there is nothing stored or the value is unreadable.
     */
    public static function decrypt(string $stored): string {
        if ('' === $stored) {
            return '';
        }

        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- envelope decoding for ciphertext, not obfuscation.
        $raw = base64_decode($stored, true);

        if (false === $raw) {
            return '';
        }

        $iv_length = (int) openssl_cipher_iv_length(self::CIPHER);

        if (strlen($raw) <= $iv_length + self::TAG_LENGTH) {
            return '';
        }

        $iv         = substr($raw, 0, $iv_length);
        $tag        = substr($raw, $iv_length, self::TAG_LENGTH);
        $ciphertext = substr($raw, $iv_length + self::TAG_LENGTH);

        $expected = hash_hmac('sha256', $iv . $ciphertext, self::signing_key(), true);

        // Fail closed on a tampered or salt-rotated value rather than
        // decrypting to garbage and sending it to an API as a credential.
        if (! hash_equals($expected, $tag)) {
            return '';
        }

        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, self::encryption_key(), OPENSSL_RAW_DATA, $iv);

        return false === $plaintext ? '' : $plaintext;
    }

    /**
     * Is something stored that we can no longer read?
     *
     * True means the salts changed or the row was corrupted, which needs a
     * "re-enter your credentials" notice, not an authentication error.
     *
     * @param string $stored Stored envelope.
     */
    public static function is_unreadable(string $stored): bool {
        return '' !== $stored && '' === self::decrypt($stored);
    }

    /**
     * Reads a credential, preferring a wp-config constant over the database.
     *
     * A constant keeps the secret out of database backups and staging clones,
     * which is why it is the documented place for OTM's own vendor-portal
     * credentials on a client server.
     *
     * @param string $option_name   Option holding the encrypted value.
     * @param string $constant_name Optional wp-config constant that wins if defined.
     */
    public static function get(string $option_name, string $constant_name = ''): string {
        if ('' !== $constant_name && defined($constant_name)) {
            $value = (string) constant($constant_name);

            if ('' !== $value) {
                return $value;
            }
        }

        return self::decrypt((string) get_option($option_name, ''));
    }

    /**
     * Is this credential supplied by a wp-config constant?
     *
     * @param string $constant_name Constant to check.
     */
    public static function is_from_constant(string $constant_name): bool {
        return '' !== $constant_name && defined($constant_name) && '' !== (string) constant($constant_name);
    }

    /**
     * 32-byte key for the cipher.
     */
    private static function encryption_key(): string {
        return hash('sha256', wp_salt('auth'), true);
    }

    /**
     * Separate key for the HMAC, so the same bytes never serve two purposes.
     */
    private static function signing_key(): string {
        return hash('sha256', wp_salt('secure_auth') . '|oyc-tag', true);
    }
}
