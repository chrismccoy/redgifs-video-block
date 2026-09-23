<?php
/**
 * RedGifs API client.
 *
 * Handles authentication and data retrieval from the RedGifs v2 API.
 * Auth tokens are cached as WordPress transients
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Communicates with the RedGifs v2 REST API.
 */
class Redgifs_Api_Client
{
    /**
     * Base URL for all RedGifs API v2 endpoints.
     */
    private const API_BASE = 'https://api.redgifs.com/v2/';

    /**
     * WordPress transient key used to cache the bearer token.
     */
    private const TOKEN_TRANSIENT = 'redgifs_auth_token';

    /**
     * How long (in seconds) the cached token is considered valid.
     *
     * RedGifs temporary tokens typically last 24 hours.
     */
    private const TOKEN_EXPIRY = DAY_IN_SECONDS;

    /**
     * Object cache group and key used as a cross-request lock while a
     * token is fetched.
     */
    private const CACHE_GROUP = 'redgifs_video_block';

    /**
     * Object cache key holding the token-fetch lock.
     */
    private const TOKEN_LOCK_KEY = 'token_lock';

    /**
     * Seconds after which a held token lock expires on its own.
     *
     * Guards against a lock leaking when a worker dies mid-request.
     */
    private const TOKEN_LOCK_TTL = 15;

    /**
     * Microseconds to wait for the lock holder before giving up and
     * fetching a token independently.
     */
    private const TOKEN_LOCK_WAIT = 250000;

    /**
     * Transient key prefix for cached per-video media URL sets.
     */
    private const GIF_TRANSIENT_PREFIX = 'redgifs_gif_';

    /**
     * How long cached media URLs stay valid.
     *
     * Deliberately short: RedGifs CDN URLs are time-limited, so caching
     * them for long would hand out links that 403 on download.
     */
    private const GIF_EXPIRY = 10 * MINUTE_IN_SECONDS;

    /**
     * HTTP request timeout in seconds for upstream API calls.
     */
    private const HTTP_TIMEOUT = 5;

    /**
     * Logs a message via error_log only when WP_DEBUG is enabled.
     */
    private function log(string $message): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log($message);
        }
    }

    /**
     * Retrieves a temporary bearer token from the RedGifs API.
     */
    public function getToken(): string|WP_Error
    {
        $cached = get_transient(self::TOKEN_TRANSIENT);

        if (is_string($cached) && '' !== $cached) {
            return $cached;
        }

        $holdsLock = false;

        if (wp_using_ext_object_cache()) {
            $holdsLock = (bool) wp_cache_add(
                self::TOKEN_LOCK_KEY,
                1,
                self::CACHE_GROUP,
                self::TOKEN_LOCK_TTL
            );

            if (! $holdsLock) {
                usleep(self::TOKEN_LOCK_WAIT);

                $cached = get_transient(self::TOKEN_TRANSIENT);

                if (is_string($cached) && '' !== $cached) {
                    return $cached;
                }
            }
        }

        try {
            return $this->fetchToken();
        } finally {
            if ($holdsLock) {
                $this->releaseTokenLock();
            }
        }
    }

    /**
     * Performs the uncached token request and stores the result.
     */
    private function fetchToken(): string|WP_Error
    {
        $response = wp_remote_get(
            self::API_BASE . 'auth/temporary',
            ['timeout' => self::HTTP_TIMEOUT]
        );

        if (is_wp_error($response)) {
            $this->log(
                '[RedGifs Block] Token request failed: '
                . $response->get_error_message()
            );

            return new WP_Error(
                'token_error',
                __('Could not retrieve auth token.', 'redgifs-video-block')
            );
        }

        if (200 !== wp_remote_retrieve_response_code($response)) {
            $this->log(
                '[RedGifs Block] Token request returned HTTP '
                . wp_remote_retrieve_response_code($response)
            );

            return new WP_Error(
                'token_error',
                __('Could not retrieve auth token.', 'redgifs-video-block')
            );
        }

        $body  = json_decode(wp_remote_retrieve_body($response), true);
        $token = $body['token'] ?? null;

        if (! is_string($token) || '' === $token) {
            $this->log(
                '[RedGifs Block] Token response did not contain a valid token.'
            );

            return new WP_Error(
                'token_invalid',
                __('Invalid auth token received.', 'redgifs-video-block')
            );
        }

        set_transient(self::TOKEN_TRANSIENT, $token, self::TOKEN_EXPIRY);

        return $token;
    }

    /**
     * Releases the token-fetch lock.
     */
    private function releaseTokenLock(): void
    {
        wp_cache_delete(self::TOKEN_LOCK_KEY, self::CACHE_GROUP);
    }

    /**
     * Deletes the cached bearer token.
     */
    public function clearToken(): void
    {
        delete_transient(self::TOKEN_TRANSIENT);
    }

    /**
     * Retrieves the media URLs for a given RedGifs video ID.
     */
    public function getGifData(string $id): array|WP_Error
    {
        $transientKey = self::GIF_TRANSIENT_PREFIX . md5($id);
        $cached       = get_transient($transientKey);

        if (is_array($cached) && ! empty($cached)) {
            return $cached;
        }

        $token = $this->getToken();

        if (is_wp_error($token)) {
            return $token;
        }

        $response = $this->requestGif($id, $token);

        if (is_wp_error($response)) {
            return $response;
        }

        /*
         * If the token has expired the API returns a 401. Clear the
         * cached token and retry the request once with a new one.
         */
        if (401 === wp_remote_retrieve_response_code($response)) {
            $this->clearToken();

            $token = $this->getToken();

            if (is_wp_error($token)) {
                return $token;
            }

            $response = $this->requestGif($id, $token);

            if (is_wp_error($response)) {
                return $response;
            }
        }

        $statusCode = wp_remote_retrieve_response_code($response);

        if (200 !== $statusCode) {
            $this->log(
                '[RedGifs Block] GIF data request for "'
                . $id . '" returned HTTP ' . $statusCode
            );

            return new WP_Error(
                'video_not_found',
                __('Could not retrieve video data.', 'redgifs-video-block')
            );
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $urls = $body['gif']['urls'] ?? null;

        if (! is_array($urls) || empty($urls)) {
            $this->log(
                '[RedGifs Block] No media URLs found in response for "'
                . $id . '".'
            );

            return new WP_Error(
                'urls_missing',
                __(
                    'Media URLs not found in API response.',
                    'redgifs-video-block'
                )
            );
        }

        set_transient($transientKey, $urls, self::GIF_EXPIRY);

        return $urls;
    }

    /**
     * Issues a single authenticated request for one video's metadata.
     */
    private function requestGif(string $id, string $token): array|WP_Error
    {
        $response = wp_remote_get(self::API_BASE . 'gifs/' . $id, [
            'headers' => ['Authorization' => 'Bearer ' . $token],
            'timeout' => self::HTTP_TIMEOUT,
        ]);

        if (is_wp_error($response)) {
            $this->log(
                '[RedGifs Block] GIF data request failed for "'
                . $id . '": ' . $response->get_error_message()
            );

            return new WP_Error(
                'video_not_found',
                __('Could not retrieve video data.', 'redgifs-video-block')
            );
        }

        return $response;
    }
}
