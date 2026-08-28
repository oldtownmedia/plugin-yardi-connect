<?php
/**
 * HTTP client with retry, backoff and gzip handling.
 *
 * @package OTM\YC
 */

declare(strict_types=1);

namespace OTM\YC\Services;

use WP_Error;

use const OTM\YC\VERSION;

defined('ABSPATH') || exit;

/**
 * Thin wrapper around the WordPress HTTP API.
 *
 * Ported from plugin-site-build-toolkit's Services\Http_Client, with one fix:
 * there, get() used a flat one-second sleep and ignored 429 and Retry-After
 * while post_json() handled both correctly. Both verbs now share one request
 * path, so the retry behaviour cannot drift between them again.
 */
final class Http_Client {

    /**
     * Seconds to wait for a response.
     *
     * @var int
     */
    private int $timeout;

    /**
     * Retries after the first attempt.
     *
     * @var int
     */
    private int $retries;

    /**
     * Constructor.
     *
     * @param int $timeout Seconds to wait for a response.
     * @param int $retries Retries after the first attempt.
     */
    public function __construct(int $timeout = 15, int $retries = 2) {
        $this->timeout = $timeout;
        $this->retries = $retries;
    }

    /**
     * Performs a GET request.
     *
     * @param string               $url        URL to request.
     * @param array<string, mixed> $extra_args Passed through to wp_remote_request.
     * @return array{code: int, body: string, headers: array<string, mixed>}|WP_Error
     */
    public function get(string $url, array $extra_args = []) {
        return $this->request('GET', $url, $extra_args);
    }

    /**
     * POSTs a JSON body.
     *
     * @param string                $url        URL to request.
     * @param array<string, mixed>  $body       Payload, JSON-encoded before sending.
     * @param array<string, string> $headers    Extra request headers.
     * @param array<string, mixed>  $extra_args Passed through to wp_remote_request.
     * @return array{code: int, body: string, headers: array<string, mixed>}|WP_Error
     */
    public function post_json(string $url, array $body, array $headers = [], array $extra_args = []) {
        return $this->request('POST', $url, array_merge(
            [
                'headers' => array_merge(['Content-Type' => 'application/json'], $headers),
                'body'    => wp_json_encode($body),
            ],
            $extra_args
        ));
    }

    /**
     * POSTs a form-encoded body. Used for OAuth token grants.
     *
     * @param string                $url     URL to request.
     * @param array<string, scalar> $body    Fields, form-encoded before sending.
     * @param array<string, string> $headers Extra request headers.
     * @return array{code: int, body: string, headers: array<string, mixed>}|WP_Error
     */
    public function post_form(string $url, array $body, array $headers = []) {
        return $this->request('POST', $url, [
            'headers' => array_merge(['Content-Type' => 'application/x-www-form-urlencoded'], $headers),
            'body'    => $body,
        ]);
    }

    /**
     * Issues the request, retrying transient failures.
     *
     * Retries connection errors, 429 and 5xx. Every other 4xx returns
     * immediately: retrying a malformed or unauthorized request never helps,
     * and against a metered API it costs a paid transaction to learn nothing.
     *
     * @param string               $method     HTTP method.
     * @param string               $url        URL to request.
     * @param array<string, mixed> $extra_args Passed through to wp_remote_request.
     * @return array{code: int, body: string, headers: array<string, mixed>}|WP_Error
     */
    private function request(string $method, string $url, array $extra_args = []) {
        $args = array_merge(
            [
                'method'     => $method,
                'timeout'    => $this->timeout,
                'user-agent' => 'OTMYardiConnect/' . VERSION . ' (WordPress)',
            ],
            $extra_args
        );

        $args['headers'] = array_merge(
            ['Accept-Encoding' => 'gzip, deflate'],
            $extra_args['headers'] ?? []
        );

        $last_error = null;

        for ($attempt = 0; $attempt <= $this->retries; $attempt++) {
            $response = wp_remote_request($url, $args);

            if (is_wp_error($response)) {
                $last_error = $response;

                if ($attempt < $this->retries) {
                    sleep($this->backoff_seconds($attempt));
                }

                continue;
            }

            $code = (int) wp_remote_retrieve_response_code($response);

            if (($code === 429 || $code >= 500) && $attempt < $this->retries) {
                $last_error = new WP_Error(
                    429 === $code ? 'rate_limited' : 'server_error',
                    sprintf('HTTP %d from %s', $code, $url)
                );

                $retry_after = (int) wp_remote_retrieve_header($response, 'retry-after');

                sleep($retry_after > 0 ? min($retry_after, 30) : $this->backoff_seconds($attempt));

                continue;
            }

            return [
                'code'    => $code,
                'body'    => $this->body($response),
                'headers' => wp_remote_retrieve_headers($response)->getAll(),
            ];
        }

        return $last_error ?? new WP_Error('http_failed', 'Request failed.');
    }

    /**
     * Retrieves the body, decoding gzip when the server sent it encoded.
     *
     * @param array<string, mixed>|\WP_HTTP_Requests_Response $response Response.
     */
    private function body($response): string {
        $body = wp_remote_retrieve_body($response);

        $encoding = strtolower((string) wp_remote_retrieve_header($response, 'content-encoding'));

        if (str_contains($encoding, 'gzip') && function_exists('gzdecode')) {
            $decoded = gzdecode($body);

            if (false !== $decoded) {
                $body = $decoded;
            }
        }

        return $body;
    }

    /**
     * Exponential backoff: 1s, 2s, 4s, capped at 8s.
     *
     * @param int $attempt Zero-based attempt number.
     */
    private function backoff_seconds(int $attempt): int {
        return (int) min(8, 2 ** $attempt);
    }
}
