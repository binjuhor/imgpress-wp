<?php

namespace ImgPress;

defined('ABSPATH') || exit;

/**
 * R2_Uploader — Orchestrates offloading media (compressed or uncompressed) to Cloudflare R2.
 * Works independently from compression. Implements all-or-nothing semantics: on first upload
 * failure, aborts without modifying local files. Meta written only after all files succeed.
 */
class R2_Uploader
{
	private $fileReader;
	private string $lastError = '';

	public function __construct(
		private $client,
		private $settings,
		$fileReader = null
	) {
		$this->fileReader = $fileReader;
	}

	/**
	 * Upload attachment (original + all sub-sizes) to R2.
	 * Returns true only if ALL files uploaded successfully and meta was written.
	 * On any failure, keeps all local files and doesn't mark status=uploaded.
	 *
	 * @param int $attachmentId WordPress attachment post ID
	 *
	 * @return bool True if all files uploaded and meta written; false on any failure
	 */
	public function upload(int $attachmentId): bool
	{
		$this->lastError = '';
		$previousMeta = $this->getStatus($attachmentId);
		// Guard: R2 must be configured
		if (!$this->settings->isR2Configured()) {
			error_log("[ImgPress R2] Skipping upload for attachment {$attachmentId}: R2 not configured");
			$this->lastError = 'R2 is not configured';
			return false;
		}

		// Repair a stale metadata "file" left behind when the attached file was
		// converted after the metadata was written. The srcset builder reads that
		// value for the full-size candidate, so a mismatch emits a URL with the
		// pre-conversion extension that does not exist.
		$this->syncMetadataFile($attachmentId);

		// Collect all files (original + sub-sizes)
		$files = $this->collectFiles($attachmentId);
		if (empty($files)) {
			error_log("[ImgPress R2] No files to upload for attachment {$attachmentId}");
			$this->lastError = 'No files found for this attachment';
			return false;
		}

		// Upload each file; abort on first failure (all-or-nothing)
		$missingSizes = [];
		foreach ($files as $file) {
			$path = $file['path'];
			$key = $file['key'];
			$sizeName = $file['size'];

			// Read file contents
			if ($this->fileReader !== null) {
				$data = call_user_func($this->fileReader, $path);
			} else {
				$data = @file_get_contents($path);
			}

			if ($data === false || $data === null) {
				// A missing local copy is fine when R2 already holds the object. Ask R2
				// rather than trusting post meta, which may describe another bucket.
				$head = $this->client->headObject($key);
				if ($head['ok']) {
					continue;
				}

				$status = (int) ($head['status'] ?? 0);
				// A generated size that exists nowhere must not block the others. It
				// stays unrecorded, so its URL is never pointed at R2.
				if ($status === 404 && $sizeName !== 'full') {
					error_log("[ImgPress R2] Skipping missing size {$sizeName}: {$path} (attachment {$attachmentId})");
					$missingSizes[] = $sizeName;
					continue;
				}

				error_log("[ImgPress R2] Could not read file: {$path} (attachment {$attachmentId}, size: {$sizeName})");
				$reason = $status === 404
					? "Local file missing and not found in R2: {$key}"
					: "Local file missing and the R2 copy could not be checked (HTTP {$status}): {$key}";
				$this->markUploadFailed($attachmentId, $reason, $previousMeta);
				return false;
			}

			// Get MIME type: original from post meta, sub-sizes inherit
			if ($sizeName === 'full') {
				$mime = get_post_mime_type($attachmentId);
			} else {
				$mime = get_post_mime_type($attachmentId);
			}

			if (!$mime) {
				$mime = 'application/octet-stream';
			}

			// Upload to R2
			$result = $this->client->putObject($key, $data, $mime);

			if (!$result['ok']) {
				error_log("[ImgPress R2] Upload failed for {$key} (attachment {$attachmentId}): " . ($result['error'] ?? 'Unknown error'));
				$status = (int) ($result['status'] ?? 0);
				$this->markUploadFailed(
					$attachmentId,
					($status ? "HTTP {$status}: " : '') . ($result['error'] ?? 'Unknown error'),
					$previousMeta
				);
				return false;
			}
		}

		// All uploads succeeded — write meta
		$originalKey = $files[0]['key']; // First file is always original
		$publicUrl = $this->publicUrl($originalKey);

		// Build sizes map (key => R2 key for each sub-size)
		$sizesMap = [];
		foreach ($files as $file) {
			if ($file['size'] !== 'full' && !in_array($file['size'], $missingSizes, true)) {
				$sizesMap[$file['size']] = $file['key'];
			}
		}

		$meta = [
			'status'      => 'uploaded',
			'key'         => $originalKey,
			'url'         => $publicUrl,
			'sizes'       => $sizesMap,
			'uploaded_at' => current_time('mysql'),
		];
		if ($missingSizes) {
			$meta['missing'] = $missingSizes;
		}

		update_post_meta($attachmentId, '_imgpress_r2', $meta);

		// A format conversion changes object names (for example .jpg to .webp).
		// Only remove obsolete objects after every replacement has uploaded and the
		// attachment points at the new set, so a failed conversion never loses R2 data.
		if ($previousMeta) {
			$oldKeys = $this->keysFromMeta($previousMeta);
			$newKeys = $this->keysFromMeta($meta);
			foreach (array_diff($oldKeys, $newKeys) as $staleKey) {
				$result = $this->client->deleteObject($staleKey);
				if (!$result['ok']) {
					error_log("[ImgPress R2] Could not delete obsolete object {$staleKey} (attachment {$attachmentId})");
				}
			}
		}

		// Delete local files if enabled (ONLY after verified upload). Without a public
		// URL the site still serves local files, so they must stay.
		if ($this->settings->isR2DeleteLocal() && $publicUrl !== '') {
			foreach ($files as $file) {
				if (in_array($file['size'], $missingSizes, true)) {
					continue;
				}
				$deleted = wp_delete_file($file['path']);
				if (!$deleted) {
					error_log("[ImgPress R2] Could not delete local file: {$file['path']} (attachment {$attachmentId})");
					// Log but don't fail — R2 copy is safe
				}
			}
			do_action('imgpress_r2_media_moved');
		}

		return true;
	}

	/** Restore the full-size file and generated sizes from R2 to uploads. */
	public function download(int $attachmentId): bool
	{
		$meta = $this->getStatus($attachmentId);
		$originalPath = get_attached_file($attachmentId);
		if (!$meta || empty($meta['key']) || !$originalPath || !method_exists($this->client, 'getObject')) {
			return false;
		}

		$targets = [['key' => $meta['key'], 'path' => $originalPath]];
		$attachmentMeta = wp_get_attachment_metadata($attachmentId);
		foreach (($meta['sizes'] ?? []) as $sizeName => $key) {
			$file = $attachmentMeta['sizes'][$sizeName]['file'] ?? '';
			if ($file !== '') {
				$targets[] = ['key' => $key, 'path' => dirname($originalPath) . '/' . $file];
			}
		}

		$temps = [];
		foreach ($targets as $target) {
			$result = $this->client->getObject($target['key']);
			if (!$result['ok'] || !array_key_exists('data', $result)) {
				$this->cleanupDownloadedFiles(array_column($temps, 'temp'));
				return false;
			}
			if (!wp_mkdir_p(dirname($target['path']))) {
				$this->cleanupDownloadedFiles(array_column($temps, 'temp'));
				return false;
			}
			$temp = $target['path'] . '.imgpress-download-' . wp_generate_password(8, false);
			if (file_put_contents($temp, $result['data']) === false) {
				@unlink($temp);
				$this->cleanupDownloadedFiles(array_column($temps, 'temp'));
				return false;
			}
			$temps[] = ['temp' => $temp, 'path' => $target['path']];
		}

		foreach ($temps as $item) {
			if (!rename($item['temp'], $item['path'])) {
				$this->cleanupDownloadedFiles(array_column($temps, 'temp'));
				return false;
			}
		}

		return true;
	}

	/** Whether every file of the attachment exists on this server. */
	public function hasLocalFiles(int $attachmentId): bool
	{
		$files = $this->collectFiles($attachmentId);
		foreach ($files as $file) {
			if (!file_exists($file['path'])) {
				return false;
			}
		}
		return $files !== [];
	}

	/** Delete local media only after R2 confirms it holds every one of those files. */
	public function deleteLocal(int $attachmentId): bool
	{
		$meta = $this->getStatus($attachmentId);
		if (!$meta || ($meta['status'] ?? '') !== 'uploaded') {
			return false;
		}
		$files = $this->collectFiles($attachmentId);
		// Without a public URL the site still serves local files.
		if (empty($files) || $this->publicUrl((string) ($meta['key'] ?? '')) === '') {
			return false;
		}

		$files = array_filter($files, static fn(array $file): bool => file_exists($file['path']));
		$recordedKeys = $this->keysFromMeta($meta);
		foreach ($files as $file) {
			if (!in_array($file['key'], $recordedKeys, true) || !$this->client->headObject($file['key'])['ok']) {
				error_log("[ImgPress R2] Keeping local files, no verified R2 copy of {$file['key']} (attachment {$attachmentId})");
				return false;
			}
		}

		$allDeleted = true;
		foreach ($files as $file) {
			wp_delete_file($file['path']);
			$allDeleted = !file_exists($file['path']) && $allDeleted;
		}
		do_action('imgpress_r2_media_moved');

		return $allDeleted;
	}

	/**
	 * Remove attachment from R2 and clear meta.
	 * Note: Does NOT restore local files if they were deleted earlier.
	 * (v1 requirement: keep-local to allow clean remove)
	 *
	 * @param int $attachmentId WordPress attachment post ID
	 *
	 * @return bool True if all R2 objects deleted and meta cleared
	 */
	public function remove(int $attachmentId): bool
	{
		$meta = get_post_meta($attachmentId, '_imgpress_r2', true);

		if (!is_array($meta) || empty($meta['key'])) {
			return false;
		}

		// Delete original
		$result = $this->client->deleteObject($meta['key']);
		if (!$result['ok']) {
			error_log("[ImgPress R2] Failed to delete {$meta['key']} (attachment {$attachmentId}): " . ($result['error'] ?? 'Unknown error'));
			return false;
		}

		// Delete sub-sizes
		if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
			foreach ($meta['sizes'] as $sizeName => $key) {
				$result = $this->client->deleteObject($key);
				if (!$result['ok']) {
					error_log("[ImgPress R2] Failed to delete sub-size {$key} (size: {$sizeName}, attachment {$attachmentId}): " . ($result['error'] ?? 'Unknown error'));
					return false;
				}
			}
		}

		// Clear meta
		delete_post_meta($attachmentId, '_imgpress_r2');
		do_action('imgpress_r2_media_moved');

		return true;
	}

	/** Reason the most recent upload() call failed, or an empty string. */
	public function getLastError(): string
	{
		return $this->lastError;
	}

	/**
	 * Get R2 upload status for attachment.
	 *
	 * @param int $attachmentId WordPress attachment post ID
	 *
	 * @return array{status, key, url, sizes, uploaded_at}|null Null if not uploaded
	 */
	public function getStatus(int $attachmentId): ?array
	{
		$meta = get_post_meta($attachmentId, '_imgpress_r2', true);

		if (!is_array($meta) || empty($meta['status'])) {
			return null;
		}

		return $meta;
	}

	/**
	 * Collect all files for an attachment: original + all sub-sizes.
	 * Returns array of {path, key, size} for each file.
	 *
	 * @param int $attachmentId WordPress attachment post ID
	 *
	 * @return array<int, array{path: string, key: string, size: string}> Files to upload
	 */
	private function collectFiles(int $attachmentId): array
	{
		$files = [];

		// Get attachment metadata and original file path
		$origPath = get_attached_file($attachmentId);
		if (!$origPath) {
			return [];
		}

		$meta = wp_get_attachment_metadata($attachmentId);
		if (!is_array($meta)) {
			$meta = [];
		}

		// Add original file
		$origKey = $this->deriveKey($origPath);
		$files[] = [
			'path' => $origPath,
			'key'  => $origKey,
			'size' => 'full',
		];

		// Add sub-sizes (thumbnails, medium, large, etc.)
		if (!empty($meta['sizes']) && is_array($meta['sizes'])) {
			$uploads = wp_upload_dir();
			$basedir = trailingslashit($uploads['basedir']);

			// Get subdir from original path (e.g., '2026/01' from '2026/01/photo.webp')
			$relPath = _wp_relative_upload_path($origPath);
			$subdir = dirname($relPath);

			// Normalize subdir: '2026/01' or '.' (flat uploads)
			if ($subdir === '.') {
				$subdir = '';
			} else {
				$subdir = trailingslashit($subdir);
			}

			foreach ($meta['sizes'] as $sizeName => $sizeData) {
				if (!isset($sizeData['file'])) {
					continue;
				}

				// Construct full path to sub-size file
				$subPath = $basedir . $subdir . $sizeData['file'];

				// Derive R2 key: subdir + filename
				if ($subdir === '') {
					$subKey = $sizeData['file'];
				} else {
					$subKey = rtrim($subdir, '/') . '/' . $sizeData['file'];
				}

				$files[] = [
					'path' => $subPath,
					'key'  => $subKey,
					'size' => $sizeName,
				];
			}
		}

		return $files;
	}

	/**
	 * Derive R2 object key from local file path.
	 * Key is the uploads-relative path (e.g., '2026/01/photo.webp' or 'flat-uploads.jpg').
	 *
	 * @param string $filePath Absolute path to file
	 *
	 * @return string R2 object key
	 */
	private function deriveKey(string $filePath): string
	{
		$relPath = _wp_relative_upload_path($filePath);
		if (!$relPath) {
			// Fallback: use basename if relative path derivation fails
			return basename($filePath);
		}

		return $relPath;
	}

	/**
	 * Construct public URL for R2 object.
	 * Format: https://{public_base_url}/{key}
	 *
	 * @param string $key R2 object key
	 *
	 * @return string Public URL
	 */
	private function publicUrl(string $key): string
	{
		$baseUrl = method_exists($this->settings, 'getR2PublicBaseUrl')
			? $this->settings->getR2PublicBaseUrl()
			: (method_exists($this->settings, 'getR2CustomDomain') ? 'https://' . $this->settings->getR2CustomDomain() : '');

		if (empty($baseUrl)) {
			return '';
		}

		return rtrim($baseUrl, '/') . '/' . $this->getUrlEncodedKey(ltrim($key, '/'));
	}

	private function getUrlEncodedKey(string $key): string
	{
		$segments = explode('/', $key);
		$segments = array_map('rawurlencode', $segments);

		return implode('/', $segments);
	}

	/**
	 * Mark upload as failed without modifying local files.
	 * Object keys from an earlier successful upload are retained: those objects
	 * still exist in R2, and a retry, download or orphan scan needs to know that.
	 *
	 * @param int        $attachmentId WordPress attachment post ID
	 * @param string     $error        Reason shown to the administrator
	 * @param array|null $previousMeta R2 record before this upload attempt
	 *
	 * @return void
	 */
	private function markUploadFailed(int $attachmentId, string $error, ?array $previousMeta): void
	{
		$this->lastError = $error;
		$meta = array_merge($previousMeta ?? [], [
			'status' => 'failed',
			'error'  => $error,
		]);

		update_post_meta($attachmentId, '_imgpress_r2', $meta);
	}

	private function keysFromMeta(array $meta): array
	{
		return array_values(array_filter(array_merge(
			[isset($meta['key']) ? (string) $meta['key'] : ''],
			array_values(is_array($meta['sizes'] ?? null) ? $meta['sizes'] : [])
		)));
	}

	/**
	 * Keep the attachment metadata "file" in sync with the actual attached file.
	 * They diverge when the file is converted (for example .jpg to .webp) but the
	 * metadata still names the original. Returns true when a change was written.
	 */
	private function syncMetadataFile(int $attachmentId): bool
	{
		$attachedFile = get_attached_file($attachmentId);
		$metadata     = wp_get_attachment_metadata($attachmentId);

		if (!$attachedFile || !is_array($metadata)) {
			return false;
		}

		$relative = _wp_relative_upload_path($attachedFile);
		if (!$relative || ($metadata['file'] ?? '') === $relative) {
			return false;
		}

		$metadata['file'] = $relative;
		wp_update_attachment_metadata($attachmentId, $metadata);

		return true;
	}

	private function cleanupDownloadedFiles(array $paths): void
	{
		foreach ($paths as $path) {
			if (file_exists($path)) {
				wp_delete_file($path);
			}
		}
	}
}
