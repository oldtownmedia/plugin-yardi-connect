<?php
/**
 * The envelope every source fetch returns.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Sources;

defined('ABSPATH') || exit;

/**
 * Carries items plus the authority to act on their absence.
 *
 * The load-bearing field is $delete_safe. RentCafe returns an empty body for a
 * property that is merely not web visible or not attached to the token, a 304
 * to mean "nothing changed", and a 200 carrying an error code in the body. A
 * reader that treats any of those as "there are no records" will delete a
 * client's entire inventory the first time the API hiccups. So absence is only
 * actionable when we positively decoded the expected collection.
 */
final class Fetch_Result {

    /**
     * Constructor.
     *
     * @param bool                 $ok            Did the call succeed.
     * @param bool                 $delete_safe   May absence be acted on.
     * @param bool                 $unchanged     Server said nothing changed.
     * @param array<int, mixed>    $items         Normalized DTOs.
     * @param string               $error_code    Machine-readable failure code.
     * @param string               $error_message Human-readable failure reason.
     * @param int                  $http_status   HTTP status observed.
     * @param array<string, mixed> $meta          Diagnostics: repairs, counts, excerpts.
     */
    private function __construct(
        public readonly bool $ok,
        public readonly bool $delete_safe,
        public readonly bool $unchanged,
        public readonly array $items,
        public readonly string $error_code = '',
        public readonly string $error_message = '',
        public readonly int $http_status = 0,
        public readonly array $meta = []
    ) {}

    /**
     * A decoded response containing the expected collection.
     *
     * This is the only constructor that grants delete authority.
     *
     * @param array<int, mixed>    $items Normalized DTOs.
     * @param array<string, mixed> $meta  Diagnostics.
     */
    public static function success(array $items, array $meta = []): self {
        return new self(true, true, false, $items, '', '', 200, $meta);
    }

    /**
     * A 204 or an empty body.
     *
     * Not a failure, but not authority either: an unattached or non-web-visible
     * property answers exactly like a genuinely empty one.
     *
     * @param array<string, mixed> $meta Diagnostics.
     */
    public static function empty_response(array $meta = []): self {
        return new self(true, false, false, [], '', '', 204, $meta);
    }

    /**
     * A 304. Keep everything already stored and write nothing.
     *
     * @param array<string, mixed> $meta Diagnostics.
     */
    public static function not_modified(array $meta = []): self {
        return new self(true, false, true, [], '', '', 304, $meta);
    }

    /**
     * A failure of any kind.
     *
     * @param string               $code    Machine-readable code.
     * @param string               $message Human-readable reason.
     * @param int                  $status  HTTP status.
     * @param array<string, mixed> $meta    Diagnostics.
     */
    public static function failure(string $code, string $message, int $status = 0, array $meta = []): self {
        return new self(false, false, false, [], $code, $message, $status, $meta);
    }

    /**
     * Was a rate limit or policy the reason nothing happened?
     */
    public function is_skipped(): bool {
        return 'rate_limited' === $this->error_code || 'not_permitted' === $this->error_code;
    }

    /**
     * Status string for a sync item row.
     */
    public function status(): string {
        if ($this->is_skipped()) {
            return 'not_permitted' === $this->error_code ? 'not_permitted' : 'skipped';
        }

        if (! $this->ok) {
            return 'failed';
        }

        return $this->unchanged ? 'unchanged' : 'ok';
    }
}
