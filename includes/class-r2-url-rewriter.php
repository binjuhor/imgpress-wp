<?php

namespace ImgPress;

defined('ABSPATH') || exit;

/**
 * R2_URL_Rewriter — Rewrites attachment URLs to custom domain when offloaded to R2.
 * Implements safe fallback to local URLs when R2 is disabled or attachment not offloaded.
 *
 * Decisions are made per file, not per attachment: a URL points at R2 only when that
 * exact object is recorded in post meta, otherwise the local file is used.
 * Render never makes live HEAD requests.
 * Filters: wp_get_attachment_url, wp_get_attachment_image_src, wp_calculate_image_srcset, the_content.
 */
class R2_URL_Rewriter
{
    private string $uploadBaseUrl;
    private string $uploadBaseDir;

    /** @var array<string, array|null> R2 record by uploads-relative path, for this request */
    private array $metaByKey = [];

    public function __construct(private Settings $settings)
    {
        $uploads = wp_upload_dir();
        $this->uploadBaseUrl = $uploads['baseurl'] ?? '';
        $this->uploadBaseDir = $uploads['basedir'] ?? '';

        $this->registerHooks();
    }

    private function registerHooks(): void
    {
        add_filter('wp_get_attachment_url', [$this, 'filterAttachmentUrl'], 10, 2);
        add_filter('wp_get_attachment_image_src', [$this, 'filterImageSrc'], 10, 2);
        add_filter('wp_calculate_image_srcset', [$this, 'filterImageSrcset'], 10, 5);
        add_filter('the_content', [$this, 'filterTheContent'], 20);
    }

    /**
     * Rewrite attachment URL for single image.
     *
     * @param string $url          The attachment URL (local)
     * @param int    $attachmentId The attachment post ID
     *
     * @return string Rewritten URL (R2 or local fallback)
     */
    public function filterAttachmentUrl(string $url, int $attachmentId): string
    {
        if (!$this->settings->isR2Enabled()) {
            return $url;
        }

        $meta = $this->getRawR2Meta($attachmentId);
        if (!$meta) {
            return $url;
        }

        // After a failed re-upload the local file is the current version, but an
        // earlier R2 copy is still better than a missing image.
        if (($meta['status'] ?? '') !== 'uploaded'
            && (empty($meta['key']) || is_file((string) get_attached_file($attachmentId)))) {
            return $url;
        }

        $publicBaseUrl = $this->settings->getR2PublicBaseUrl();
        if (!empty($meta['key'])) {
            return !empty($publicBaseUrl)
                ? $this->encodedUrl($publicBaseUrl, (string) $meta['key'])
                : $url;
        }

        // Older records may have been saved before object keys were tracked.
        return !empty($meta['url']) ? (string) $meta['url'] : $url;
    }

    /**
     * Correct intermediate-size URLs. WordPress builds them by swapping the file
     * name in the full-size URL, so they inherit the R2 host even when that
     * particular size was never uploaded.
     *
     * @param array|false $image        [url, width, height, is_intermediate] or false
     * @param int         $attachmentId Attachment post ID
     *
     * @return array|false
     */
    public function filterImageSrc($image, $attachmentId)
    {
        if (!is_array($image) || empty($image[0]) || !$this->settings->isR2Enabled()) {
            return $image;
        }

        $key = $this->keyFromUrl((string) $image[0]);
        $meta = $this->getRawR2Meta((int) $attachmentId);
        if ($key !== null && $meta) {
            $image[0] = $this->urlForKey($key, $meta);
        }

        return $image;
    }

    /**
     * Point each srcset candidate at R2 or the local file, whichever has that size.
     * Candidates available in neither place are dropped so browsers cannot pick them.
     *
     * @param array  $sources       Array of {url, descriptor, value} per size
     * @param array  $sizes         Array of size definitions
     * @param string $imageSrc      Original image src URL
     * @param array  $imageMeta     Attachment metadata
     * @param int    $attachmentId  Attachment post ID
     *
     * @return array Rewritten srcset array
     */
    public function filterImageSrcset(
        array $sources,
        array $sizes,
        string $imageSrc,
        array $imageMeta,
        int $attachmentId
    ): array {
        $meta = $this->settings->isR2Enabled() ? $this->getRawR2Meta($attachmentId) : null;
        if (!$meta) {
            return $sources;
        }

        foreach ($sources as $index => $source) {
            $key = $this->keyFromUrl((string) $source['url']);
            if ($key === null) {
                continue;
            }
            if (!empty($meta['key']) && !$this->isRecorded($key, $meta) && !$this->hasLocalFile($key)) {
                unset($sources[$index]);
                continue;
            }
            $sources[$index]['url'] = $this->urlForKey($key, $meta);
        }

        return $sources;
    }

    /**
     * Resolve hardcoded media URLs in post content file by file.
     * Local URLs move to R2 only when content rewriting is enabled. Hardcoded R2
     * URLs are always checked, so an object that is not in R2 falls back to the
     * local file.
     *
     * @param string $content Post content HTML
     *
     * @return string Content with rewritten URLs
     */
    public function filterTheContent(string $content): string
    {
        $publicBaseUrl = $this->settings->getR2PublicBaseUrl();
        if (empty($this->uploadBaseUrl) || empty($publicBaseUrl) || !$this->settings->isR2Enabled()) {
            return $content;
        }

        $bases = [$this->withoutScheme($publicBaseUrl)];
        if ($this->settings->isR2RewriteContent()) {
            $bases[] = $this->withoutScheme($this->uploadBaseUrl);
        }
        $pattern = '#(?:https?:)?(?:' . implode('|', array_map(
            static fn(string $base): string => preg_quote($base, '#'),
            $bases
        )) . ')/[^\s"\'<>(),\\\\?\#&]+#i';

        if (!preg_match_all($pattern, $content, $matches)) {
            return $content;
        }

        $keys = [];
        foreach (array_unique($matches[0]) as $url) {
            $key = $this->keyFromUrl($url);
            if ($key !== null) {
                $keys[$url] = $key;
            }
        }
        $this->loadMetaForKeys(array_values($keys));

        return (string) preg_replace_callback($pattern, function (array $match) use ($keys): string {
            $key = $keys[$match[0]] ?? null;

            return $key === null ? $match[0] : $this->urlForKey($key, $this->metaByKey[$key] ?? null);
        }, $content);
    }

    /**
     * Choose the URL that will actually serve a file.
     *
     * @param string     $key  Uploads-relative path, which is also the R2 object key
     * @param array|null $meta R2 record of the owning attachment, null when unknown
     */
    private function urlForKey(string $key, ?array $meta): string
    {
        $localUrl = $this->encodedUrl($this->uploadBaseUrl, $key);
        $publicBaseUrl = $this->settings->getR2PublicBaseUrl();
        if (empty($publicBaseUrl)) {
            return $localUrl;
        }

        $recorded = $meta !== null && $this->isRecorded($key, $meta);
        if ($recorded && ($meta['status'] ?? '') === 'uploaded') {
            return $this->encodedUrl($publicBaseUrl, $key);
        }
        if ($this->hasLocalFile($key)) {
            return $localUrl;
        }
        // Neither copy of this size exists: the full-size image still displays.
        if (!$recorded && !empty($meta['key'])) {
            return $this->encodedUrl($publicBaseUrl, (string) $meta['key']);
        }

        return $this->encodedUrl($publicBaseUrl, $key);
    }

    private function isRecorded(string $key, array $meta): bool
    {
        return ($meta['key'] ?? null) === $key
            || in_array($key, is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [], true);
    }

    private function hasLocalFile(string $key): bool
    {
        return $this->uploadBaseDir !== '' && is_file($this->uploadBaseDir . '/' . $key);
    }

    /** Uploads-relative path of a local or R2 media URL; null for any other URL. */
    private function keyFromUrl(string $url): ?string
    {
        $url = $this->withoutScheme($url);
        foreach ([$this->uploadBaseUrl, $this->settings->getR2PublicBaseUrl()] as $base) {
            $base = $base ? $this->withoutScheme($base) . '/' : '';
            if ($base !== '' && str_starts_with($url, $base)) {
                $key = rawurldecode(substr($url, strlen($base)));

                return $key === '' || str_contains($key, '..') ? null : $key;
            }
        }

        return null;
    }

    private function withoutScheme(string $url): string
    {
        return rtrim((string) preg_replace('#^https?:#i', '', $url), '/');
    }

    /**
     * Load the R2 records owning a set of files with one query. A generated size is
     * matched through its full-size name, including WordPress "-scaled" originals.
     *
     * @param string[] $keys
     */
    private function loadMetaForKeys(array $keys): void
    {
        global $wpdb;

        $candidates = [];
        foreach (array_unique($keys) as $key) {
            if (array_key_exists($key, $this->metaByKey)) {
                continue;
            }
            $this->metaByKey[$key] = null;
            $base = (string) preg_replace('/-\d+x\d+(?=\.[^.\/]+$)/', '', $key);
            foreach (array_unique([$key, $base]) as $name) {
                $candidates[$name][] = $key;
                $candidates[(string) preg_replace('/(?=\.[^.\/]+$)/', '-scaled', $name)][] = $key;
            }
        }
        if (!$candidates) {
            return;
        }

        $names = array_map('strval', array_keys($candidates));
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value IN ("
            . implode(',', array_fill(0, count($names), '%s')) . ')',
            $names
        ));

        foreach ($rows as $row) {
            $meta = $this->getRawR2Meta((int) $row->post_id);
            if (!$meta) {
                continue;
            }
            foreach ($candidates[$row->meta_value] ?? [] as $key) {
                // Prefer the attachment that recorded this exact file.
                if ($this->metaByKey[$key] === null || $this->isRecorded($key, $meta)) {
                    $this->metaByKey[$key] = $meta;
                }
            }
        }
    }

    /**
     * Get R2 meta for attachment.
     *
     * @param int $attachmentId Attachment post ID
     *
     * @return array<string, mixed>|null Meta array or null if not set
     */
    private function getRawR2Meta(int $attachmentId): ?array
    {
        $meta = get_post_meta($attachmentId, '_imgpress_r2', true);

        if (!is_array($meta)) {
            return null;
        }

        return $meta;
    }

    private function encodedUrl(string $baseUrl, string $key): string
    {
        $segments = array_map('rawurlencode', explode('/', ltrim($key, '/')));

        return rtrim($baseUrl, '/') . '/' . implode('/', $segments);
    }
}
