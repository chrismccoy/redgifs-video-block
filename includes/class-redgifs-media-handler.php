<?php
/**
 * RedGifs media sideload handler.
 *
 * Downloads remote video and image files and imports them into the
 * WordPress Media Library. Tracks previously imported files via post
 * meta to prevent duplicate attachments.
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Handles downloading and sideloading RedGifs media into WordPress.
 */
class Redgifs_Media_Handler
{
    /**
     * Prefix for the lookup key written to every sideloaded attachment.
     */
    private const META_KEY_PREFIX = '_redgifs_src_';

    /**
     * Reverse pointer: attachment ID to source key.
     */
    private const SOURCE_META_KEY = '_redgifs_source_id';

    /**
     * Marks a video attachment whose source has no poster image, so a
     * repeat import does not keep asking the API for one that is not there.
     */
    private const NO_POSTER_META = '_redgifs_no_poster';

    /**
     * Object cache group for dedup lookups.
     */
    private const CACHE_GROUP = 'redgifs_video_block';

    /**
     * How long a successful dedup lookup stays cached.
     */
    private const CACHE_TTL = HOUR_IN_SECONDS;

    /**
     * How long a no attachment found result stays cached.
     */
    private const NEGATIVE_CACHE_TTL = MINUTE_IN_SECONDS;

    /**
     * Timeout in seconds for remote media downloads.
     */
    public const DOWNLOAD_TIMEOUT = 30;

    /**
     * Timeout in seconds for the pre-flight size check.
     */
    public const PREFLIGHT_TIMEOUT = 2;

    /**
     * Largest remote file accepted for import.
     */
    private const MAX_FILE_BYTES = 100 * MB_IN_BYTES;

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
     * Allowlist of MIME types accepted during sideload validation.
     */
    private const ALLOWED_MIMES = [
        'mp4'  => 'video/mp4',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
        'gif'  => 'image/gif',
    ];

    /**
     * Builds the indexed lookup key for a given source key.
     */
    private static function metaKey(string $sourceKey): string
    {
        return self::META_KEY_PREFIX . $sourceKey;
    }

    /**
     * Searches for an existing attachment previously sideloaded
     */
    public function findExisting(string $sourceKey): ?int
    {
        global $wpdb;

        $cacheKey = 'src_' . $sourceKey;
        $cached   = wp_cache_get($cacheKey, self::CACHE_GROUP);

        if (false !== $cached) {
            return 0 === (int) $cached ? null : (int) $cached;
        }

        $id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT p.ID
                   FROM {$wpdb->posts} AS p
             INNER JOIN {$wpdb->postmeta} AS m ON m.post_id = p.ID
                  WHERE m.meta_key = %s
                    AND p.post_type = 'attachment'
                  LIMIT 1",
                self::metaKey($sourceKey)
            )
        );

        if ($id > 0) {
            wp_cache_set($cacheKey, $id, self::CACHE_GROUP, self::CACHE_TTL);

            return $id;
        }

        wp_cache_add(
            $cacheKey,
            0,
            self::CACHE_GROUP,
            self::NEGATIVE_CACHE_TTL
        );

        return null;
    }

    /**
     * Records that a video's source has no poster image.
     */
    public function markNoPoster(int $attachmentId): void
    {
        update_post_meta($attachmentId, self::NO_POSTER_META, '1');
    }

    /**
     * Reports whether a video attachment is known to have no poster.
     */
    public function hasNoPoster(int $attachmentId): bool
    {
        return '1' === get_post_meta($attachmentId, self::NO_POSTER_META, true);
    }

    /**
     * Downloads a remote file and imports it into the Media Library.
     */
    public function sideload(
        string $url,
        string $name,
        string $sourceKey,
        ?int $timeout = null
    ): int|WP_Error {
        $existing = $this->findExisting($sourceKey);

        if (null !== $existing) {
            return $existing;
        }

        $timeout = null === $timeout
            ? self::DOWNLOAD_TIMEOUT
            : max(1, $timeout);

        $sizeCheck = $this->checkRemoteSize($url);

        if (is_wp_error($sizeCheck)) {
            return $sizeCheck;
        }

        $this->requireAdminFiles();

        $tmp = download_url($url, $timeout);

        if (is_wp_error($tmp)) {
            $this->log(
                '[RedGifs Block] Download failed for "'
                . $url . '": ' . $tmp->get_error_message()
            );

            return $tmp;
        }

        $bytes = filesize($tmp);

        if (false === $bytes || $bytes > self::MAX_FILE_BYTES) {
            @unlink($tmp);

            $this->log(
                '[RedGifs Block] Downloaded file exceeded the size limit: '
                . $url
            );

            return $this->tooLargeError();
        }

        $ext      = pathinfo(
            wp_parse_url($url, PHP_URL_PATH),
            PATHINFO_EXTENSION
        );
        $filename = sanitize_file_name($name) . '.' . $ext;

        $mimeCheck = wp_check_filetype_and_ext(
            $tmp,
            $filename,
            self::ALLOWED_MIMES
        );

        if (! $mimeCheck['type']) {
            @unlink($tmp);

            $this->log(
                '[RedGifs Block] MIME validation failed for "'
                . $filename . '".'
            );

            return new WP_Error(
                'invalid_mime',
                __(
                    'The downloaded file has an unsupported or mismatched MIME type.',
                    'redgifs-video-block'
                )
            );
        }

        $file = [
            'name'     => $filename,
            'tmp_name' => $tmp,
        ];

        $mp4Filter = static function (array $extensions): array {
            if (! in_array('mp4', $extensions, true)) {
                $extensions[] = 'mp4';
            }

            return $extensions;
        };

        add_filter('image_sideload_extensions', $mp4Filter);

        wp_raise_memory_limit('image');

        $attachmentId = media_handle_sideload($file, 0);

        remove_filter('image_sideload_extensions', $mp4Filter);

        if (is_wp_error($attachmentId)) {
            @unlink($tmp);

            $this->log(
                '[RedGifs Block] Sideload failed for "'
                . $filename . '": ' . $attachmentId->get_error_message()
            );

            return $attachmentId;
        }

        update_post_meta($attachmentId, self::metaKey($sourceKey), '1');
        update_post_meta($attachmentId, self::SOURCE_META_KEY, $sourceKey);

        wp_cache_set(
            'src_' . $sourceKey,
            (int) $attachmentId,
            self::CACHE_GROUP,
            self::CACHE_TTL
        );

        return $attachmentId;
    }

    /**
     * Rejects a remote file before downloading when the size is above the limit
     */
    private function checkRemoteSize(string $url): true|WP_Error
    {
        $response = wp_remote_head($url, [
            'timeout'     => self::PREFLIGHT_TIMEOUT,
            'redirection' => 5,
        ]);

        if (is_wp_error($response)) {
            return true;
        }

        $length = wp_remote_retrieve_header($response, 'content-length');

        if (is_array($length)) {
            $length = reset($length);
        }

        if ('' === $length || null === $length || ! is_numeric($length)) {
            return true;
        }

        if ((int) $length > self::MAX_FILE_BYTES) {
            $this->log(
                '[RedGifs Block] Remote file too large (' . (int) $length
                . ' bytes): ' . $url
            );

            return $this->tooLargeError();
        }

        return true;
    }

    /**
     * Builds the shared "file too large" error.
     */
    private function tooLargeError(): WP_Error
    {
        return new WP_Error(
            'file_too_large',
            sprintf(
                __(
                    'The remote file is larger than the %d MB import limit.',
                    'redgifs-video-block'
                ),
                (int) (self::MAX_FILE_BYTES / MB_IN_BYTES)
            )
        );
    }

    /**
     * Invalidates the dedup object-cache entry for a given source key.
     */
    public static function invalidateCache(string $sourceKey): void
    {
        wp_cache_delete('src_' . $sourceKey, self::CACHE_GROUP);
    }

    /**
     * Hook target for delete_attachment.
     */
    public static function onAttachmentDeleted(int $postId): void
    {
        $sourceKey = get_post_meta($postId, self::SOURCE_META_KEY, true);

        if (is_string($sourceKey) && '' !== $sourceKey) {
            self::invalidateCache($sourceKey);
        }
    }

    /**
     * Loads the WordPress admin files required for media sideloading.
     */
    private function requireAdminFiles(): void
    {
        if (! function_exists('media_handle_sideload')) {
            require_once ABSPATH . 'wp-admin/includes/image.php';
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/media.php';
        }
    }
}
