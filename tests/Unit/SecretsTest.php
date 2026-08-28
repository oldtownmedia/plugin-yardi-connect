<?php
/**
 * Tests for credential encryption at rest.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Tests\Unit;

use OTM\YC\Services\Secrets;
use PHPUnit\Framework\TestCase;

/**
 * Covers the round trip and, more importantly, the failure modes.
 */
final class SecretsTest extends TestCase {

    /**
     * A value survives a round trip intact.
     */
    public function test_round_trip_returns_the_original_value(): void {
        $secret = 'c0cd6176-4f2a-4c39-9c1e-0b5a1f2d3e4f';

        $this->assertSame($secret, Secrets::decrypt(Secrets::encrypt($secret)));
    }

    /**
     * Encrypting twice must not produce the same ciphertext.
     *
     * A random IV per encryption is what stops an observer with database access
     * from spotting that two sites, or two fields, hold the same credential.
     */
    public function test_encryption_is_not_deterministic(): void {
        $secret = 'same-token-both-times';

        $this->assertNotSame(Secrets::encrypt($secret), Secrets::encrypt($secret));
    }

    /**
     * An empty value stays empty rather than encrypting to a non-empty blob.
     */
    public function test_empty_input_round_trips_as_empty(): void {
        $this->assertSame('', Secrets::encrypt(''));
        $this->assertSame('', Secrets::decrypt(''));
    }

    /**
     * A tampered ciphertext fails closed.
     *
     * This is the reason for the HMAC tag. The implementation this was ported
     * from returns whatever the cipher produced, so a flipped byte yields
     * garbage that then gets sent to an API as if it were a credential.
     */
    public function test_tampered_ciphertext_is_rejected(): void {
        $envelope = Secrets::encrypt('a-real-credential');

        $raw = base64_decode($envelope, true);
        $this->assertIsString($raw);

        // Flip a bit in the final byte, which is inside the ciphertext.
        $raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 0x01);

        $this->assertSame('', Secrets::decrypt(base64_encode($raw)));
    }

    /**
     * A tampered IV fails closed, which is the case only the HMAC catches.
     *
     * This is the sharper version of the test above. Corrupting the ciphertext
     * usually breaks CBC padding, so even an unauthenticated implementation
     * happens to return empty. Corrupting the IV does not: padding stays valid,
     * openssl_decrypt succeeds, and it hands back a plaintext whose first block
     * is garbage and whose remainder is the real credential. Without the tag
     * that garbage would be sent to Yardi as a token. With it, this returns ''.
     */
    public function test_tampered_iv_is_rejected(): void {
        $envelope = Secrets::encrypt('an-api-token-long-enough-to-span-two-blocks');

        $raw = base64_decode($envelope, true);
        $this->assertIsString($raw);

        // Flip a bit inside the IV, which is the first 16 bytes for AES-CBC.
        $raw[0] = chr(ord($raw[0]) ^ 0x01);

        $this->assertSame('', Secrets::decrypt(base64_encode($raw)));
    }

    /**
     * A truncated envelope is rejected rather than read out of bounds.
     */
    public function test_truncated_envelope_is_rejected(): void {
        $envelope = Secrets::encrypt('a-real-credential');
        $raw      = (string) base64_decode($envelope, true);

        $this->assertSame('', Secrets::decrypt(base64_encode(substr($raw, 0, 8))));
    }

    /**
     * Garbage that is not even base64 is rejected.
     */
    public function test_non_base64_input_is_rejected(): void {
        $this->assertSame('', Secrets::decrypt('!!! not base64 !!!'));
    }

    /**
     * "Nothing stored" and "stored but unreadable" are distinguishable.
     *
     * Rotating the WordPress salts silently invalidates every stored
     * credential. Without this distinction the admin can only report a
     * confusing authentication failure instead of "re-enter your credentials".
     */
    public function test_unreadable_is_distinguished_from_empty(): void {
        $this->assertFalse(Secrets::is_unreadable(''), 'Nothing stored is not unreadable.');
        $this->assertTrue(Secrets::is_unreadable('this-was-encrypted-with-different-salts'));
        $this->assertFalse(Secrets::is_unreadable(Secrets::encrypt('readable')));
    }

    /**
     * Binary-unsafe values survive, since tokens are not always ASCII.
     */
    public function test_multibyte_and_binary_values_survive(): void {
        $secret = "token\x00with\xC3\xA9 nulls and accents \n\t";

        $this->assertSame($secret, Secrets::decrypt(Secrets::encrypt($secret)));
    }
}
