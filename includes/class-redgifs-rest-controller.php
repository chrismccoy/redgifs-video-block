<?php
/**
 * REST API controller for RedGifs video imports.
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Handles the REST route for importing RedGifs videos.
 */
class Redgifs_Rest_Controller
{
    /**
     * REST API namespace for all routes registered by this controller.
     */
    private const ROUTE_NAMESPACE = 'redgifs-video-block/v1';

    /**
     * Regular expression for extracting a video ID from a full RedGifs URL.
     */
    private const URL_REGEX = '/(?:https?:\/\/)?(?:\w+\.)?redgifs\.com\/(?:watch|ifr)\/([A-Za-z]+)/';

    /**
     * Maximum allowed length for a RedGifs video ID.
     */
    private const MAX_ID_LENGTH = 60;

    private const IMPORT_BUDGET = 40;

    private const MIN_DOWNLOAD_TIMEOUT = 5;

    private const RATE_LIMIT = 10;

    private const RATE_WINDOW = MINUTE_IN_SECONDS;

    /**
     * Key prefix for per-user rate-limit counters.
     */
    private const RATE_PREFIX = 'redgifs_rl_';

    /**
     * Object cache group for rate-limit counters.
     */
    private const CACHE_GROUP = 'redgifs_video_block';

    private const EXECUTION_HEADROOM = 15;

    private float $startedAt = 0.0;

    /**
     * RedGifs API client instance.
     */
    private ?Redgifs_Api_Client $apiClient = null;

    /**
     * Media sideload handler instance.
     */
    private ?Redgifs_Media_Handler $mediaHandler = null;

    /**
     * Returns the API client
     */
    private function apiClient(): Redgifs_Api_Client
    {
        if (null === $this->apiClient) {
            $this->apiClient = new Redgifs_Api_Client();
        }

        return $this->apiClient;
    }

    /**
     * Returns the media handler, constructing it on first access.
     */
    private function mediaHandler(): Redgifs_Media_Handler
    {
        if (null === $this->mediaHandler) {
            $this->mediaHandler = new Redgifs_Media_Handler();
        }

        return $this->mediaHandler;
    }

    /**
     * Registers a single `POST` route at `/import` within the plugin's namespace.
     */
    public function registerRoutes(): void
    {
        register_rest_route(self::ROUTE_NAMESPACE, '/import', [
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => [$this, 'handleImport'],
            'permission_callback' => [$this, 'checkPermission'],
            'args'                => [
                'url' => [
                    'required'          => true,
                    'type'              => 'string',
                    'sanitize_callback' => [$this, 'sanitizeUrlArg'],
                    'validate_callback' => [$this, 'validateUrlArg'],
                    'description'       => __(
                        'A full RedGifs URL or a bare video ID.',
                        'redgifs-video-block'
                    ),
                ],
            ],
        ]);
    }

    /**
     * Permission callback for the import route.
     */
    public function checkPermission(): bool|WP_Error
    {
        if (! current_user_can('upload_files')) {
            return new WP_Error(
                'permission_denied',
                __(
                    'You do not have permission to upload files.',
                    'redgifs-video-block'
                ),
                ['status' => 403]
            );
        }

        return $this->checkRateLimit();
    }

    /**
     * Rejects the request when the rate limit is hit
     */
    private function checkRateLimit(): bool|WP_Error
    {
        $userId = get_current_user_id();

        if ($userId <= 0) {
            return true;
        }

        $count = $this->rateCount(self::RATE_PREFIX . $userId);

        if ($count >= self::RATE_LIMIT) {
            return new WP_Error(
                'rate_limited',
                sprintf(
                    __(
                        'Too many imports. Limit is %1$d per %2$d seconds.',
                        'redgifs-video-block'
                    ),
                    self::RATE_LIMIT,
                    self::RATE_WINDOW
                ),
                ['status' => 429]
            );
        }

        return true;
    }

    /**
     * Reads the current count for this window.
     */
    private function rateCount(string $key): int
    {
        if (wp_using_ext_object_cache()) {
            return (int) wp_cache_get($key, self::CACHE_GROUP);
        }

        $data = get_transient($key);

        if (! is_array($data) || ! isset($data['count'], $data['reset'])) {
            return 0;
        }

        return $data['reset'] > time() ? (int) $data['count'] : 0;
    }

    /**
     * Consumes one import slot for the current user.
     */
    private function consumeRateSlot(): void
    {
        $userId = get_current_user_id();

        if ($userId <= 0) {
            return;
        }

        $key = self::RATE_PREFIX . $userId;

        if (wp_using_ext_object_cache()) {
            if (! wp_cache_incr($key, 1, self::CACHE_GROUP)) {
                wp_cache_add($key, 1, self::CACHE_GROUP, self::RATE_WINDOW);
            }

            return;
        }

        $now  = time();
        $data = get_transient($key);

        if (
            ! is_array($data)
            || ! isset($data['count'], $data['reset'])
            || $data['reset'] <= $now
        ) {
            $data = ['count' => 0, 'reset' => $now + self::RATE_WINDOW];
        }

        ++$data['count'];

        set_transient($key, $data, max(1, $data['reset'] - $now));
    }

    /**
     * Extracts the RedGifs video ID from either a bare ID or a full URL.
     */
    private function extractId(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        $value = sanitize_text_field(trim($value));

        if ('' === $value) {
            return '';
        }

        if (preg_match('/^[A-Za-z]+$/', $value)) {
            return $value;
        }

        if (preg_match(self::URL_REGEX, $value, $matches)) {
            return $matches[1];
        }

        return '';
    }

    /**
     * Sanitizes the `url` parameter down to the bare video ID, so the
     * handler receives an already-extracted ID and skips re-parsing.
     */
    public function sanitizeUrlArg(mixed $value): string
    {
        return $this->extractId($value);
    }

    /**
     * Validates the raw `url` parameter by checking that a well-formed
     * video ID can be extracted from it.
     */
    public function validateUrlArg(mixed $value): bool
    {
        $id = $this->extractId($value);

        return '' !== $id
            && strlen($id) <= self::MAX_ID_LENGTH
            && (bool) preg_match('/^[A-Za-z]+$/', $id);
    }

    /**
     * Handles the import request.
     */
    public function handleImport(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $this->startedAt = microtime(true);

        if (function_exists('set_time_limit')) {
            @set_time_limit(self::IMPORT_BUDGET + self::EXECUTION_HEADROOM);
        }

        $id = (string) $request->get_param('url');

        $alreadyImported = $this->existingImport($id);

        if (null !== $alreadyImported) {
            return new WP_REST_Response($alreadyImported, 200);
        }

        $this->consumeRateSlot();

        $urls = $this->apiClient()->getGifData($id);

        if (is_wp_error($urls)) {
            return new WP_Error(
                $urls->get_error_code(),
                $urls->get_error_message(),
                ['status' => 502]
            );
        }

        $videoSrc = $urls['hd'] ?? null;

        if (! $videoSrc) {
            return new WP_Error(
                'hd_missing',
                __(
                    'HD video URL not found in API response.',
                    'redgifs-video-block'
                ),
                ['status' => 502]
            );
        }

        $videoTimeout = $this->remainingBudget();

        if (null === $videoTimeout) {
            return new WP_Error(
                'import_timeout',
                __(
                    'The RedGifs API took too long to respond. Please try again.',
                    'redgifs-video-block'
                ),
                ['status' => 504]
            );
        }

        $videoResult = $this->mediaHandler()->sideload(
            $videoSrc,
            $id . '-video',
            $id . '-video',
            $videoTimeout
        );

        if (is_wp_error($videoResult)) {
            return new WP_Error(
                'sideload_error',
                $videoResult->get_error_message(),
                ['status' => 500]
            );
        }

        $videoUrl = wp_get_attachment_url($videoResult);

        if (! is_string($videoUrl) || '' === $videoUrl) {
            return new WP_Error(
                'attachment_url_missing',
                __(
                    'The video was imported but its file could not be located.',
                    'redgifs-video-block'
                ),
                ['status' => 500]
            );
        }

        $posterUrl      = '';
        $posterId       = 0;
        $posterDeferred = false;

        if (empty($urls['poster'])) {
            $this->mediaHandler()->markNoPoster($videoResult);
        }

        if (! empty($urls['poster'])) {
            $posterTimeout = $this->remainingBudget();

            if (null === $posterTimeout) {
                $posterDeferred = true;

                $this->log(
                    '[RedGifs Block] Poster skipped for "' . $id
                    . '": import budget exhausted.'
                );
            } else {
                $posterResult = $this->mediaHandler()->sideload(
                    $urls['poster'],
                    $id . '-poster',
                    $id . '-poster',
                    $posterTimeout
                );

                if (! is_wp_error($posterResult)) {
                    $posterId  = $posterResult;
                    $posterUrl = (string) wp_get_attachment_url($posterId);
                } else {
                    $this->log(
                        '[RedGifs Block] Poster sideload failed: '
                        . $posterResult->get_error_message()
                    );
                }
            }
        }

        return new WP_REST_Response([
            'video_url'       => $videoUrl,
            'video_id'        => $videoResult,
            'poster_url'      => $posterUrl,
            'poster_id'       => $posterId,
            'poster_deferred' => $posterDeferred,
        ], 200);
    }

    /**
     * Returns the response for an ID already in the library
     */
    private function existingImport(string $id): ?array
    {
        $videoId = $this->mediaHandler()->findExisting($id . '-video');

        if (null === $videoId) {
            return null;
        }

        $videoUrl = wp_get_attachment_url($videoId);

        if (! is_string($videoUrl) || '' === $videoUrl) {
            return null;
        }

        $posterId  = $this->mediaHandler()->findExisting($id . '-poster');
        $posterUrl = '';

        if (null === $posterId) {
            if (! $this->mediaHandler()->hasNoPoster($videoId)) {
                return null;
            }

            $posterId = 0;
        } else {
            $posterUrl = (string) wp_get_attachment_url($posterId);
        }

        return [
            'video_url'       => $videoUrl,
            'video_id'        => $videoId,
            'poster_url'      => $posterUrl,
            'poster_id'       => $posterId,
            'poster_deferred' => false,
        ];
    }

    /**
     * Returns the seconds left in the import
     */
    private function remainingBudget(): ?int
    {
        $elapsed   = microtime(true) - $this->startedAt;
        $remaining = (int) floor(self::IMPORT_BUDGET - $elapsed)
            - Redgifs_Media_Handler::PREFLIGHT_TIMEOUT;

        if ($remaining < self::MIN_DOWNLOAD_TIMEOUT) {
            return null;
        }

        return min($remaining, Redgifs_Media_Handler::DOWNLOAD_TIMEOUT);
    }

    /**
     * Logs a message via error_log only when WP_DEBUG is enabled.
     */
    private function log(string $message): void
    {
        if (defined('WP_DEBUG') && WP_DEBUG) {
            error_log($message);
        }
    }
}
