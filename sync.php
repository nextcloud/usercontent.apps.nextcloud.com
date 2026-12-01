#!/usr/bin/env php

<?php

/**
 * SPDX-FileCopyrightText: 2016-2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

include_once __DIR__ . '/vendor/autoload.php';

use CraftCms\UrlValidator\UrlValidationException;
use CraftCms\UrlValidator\UrlValidator;

if (php_sapi_name() !== 'cli') {
	die('Can only be invoked from CLI');
}

$allVersionsJson = file_get_contents('https://apps.nextcloud.com/api/v1/platforms.json');

if ($allVersionsJson === false) {
	die('Unable to read platforms.json');
}

$allVersions = json_decode($allVersionsJson, true);
$supportedVersionObjects = array_filter($allVersions, fn (array $ver): bool => $ver['isSupported'] && str_ends_with($ver['version'], '.0.0'));
$supportedVersions = array_map(fn (array $ver): string => $ver['version'], $supportedVersionObjects);

const MAX_SCREENSHOT_SIZE = 2 * 1024 * 1024; // 2 MiB
const HTTP_TIMEOUT_S  = 30;
const RETRY_BACKOFF_S = 6 * 3600; // don't retry a failed fetch more often than this
const REFRESH_AFTER_S = 7 * 86400; // check a successfully fetched screenshot for changes this often
const PROXY_URL_PREFIX = 'https://usercontent.apps.nextcloud.com/';
const CACHE_FILE_MODE = 0644; // index.php may run as a different user than this script

/**
 * The app store serves screenshot URLs already pointing at this proxy, so the
 * cache key is the path of that URL and the source URL is its decoded form.
 * URLs not in that form are the source URL itself, as the app store served
 * them before.
 *
 * @param string $url screenshot URL as served by the app store
 * @return array{string, string}|null cache key and source URL, or null if the key is not valid base64url
 */
function resolveScreenshotUrl(string $url): ?array {
	if (!str_starts_with($url, PROXY_URL_PREFIX)) {
		return [strtr(base64_encode($url), '+/', '-_'), $url];
	}

	$base64Url = substr($url, strlen(PROXY_URL_PREFIX));
	if (preg_match('/^[A-Za-z0-9_-]+={0,2}$/', $base64Url) !== 1) {
		return null;
	}

	$sourceUrl = base64_decode(strtr($base64Url, '-_', '+/'), true);
	if ($sourceUrl === false) {
		return null;
	}

	return [$base64Url, $sourceUrl];
}

/**
 * @param string $cacheUrl path to screenshot in cache
 * @param string $url HTTP URL of screenshot
 * @param string $message warning message to display
 */
function generateWarningImage(string $cacheUrl, string $url, string $message): void {
	$data = imagecreatetruecolor(640, 360);

	if ($data === false) {
		// This should never happen, but just in case, replace current cache data with an empty file instead
		file_put_contents($cacheUrl, '');
		echo(sprintf("Synced url %s (%s, unable to generate warning image)\n", $url, $message));
		return;
	}

	$textColorError = imagecolorallocate($data, 255, 0, 0); // red
	$textColorNormal = imagecolorallocate($data, 255, 255, 255); // white
	imagestring($data, 5, 8, 150, 'Preview not available', $textColorError);
	imagestring($data, 5, 8, 170, $message, $textColorNormal);
	imagestring($data, 5, 8, 190, basename($url), $textColorNormal);

	imagepng($data, $cacheUrl);
	echo(sprintf("Synced url %s (%s)\n", $url, $message));
}

/**
 * Marks a screenshot fetch as failed, so it gets retried later instead of being
 * treated as permanently done, and renders a placeholder in the meantime.
 *
 * @param string $cacheUrl path to screenshot in cache
 * @param string $failMarker path to the retry marker for this screenshot
 * @param string $url HTTP URL of screenshot
 * @param string $message warning message to display
 */
function markFailedFetch(string $cacheUrl, string $failMarker, string $url, string $message): void {
	touch($failMarker);
	generateWarningImage($cacheUrl, $url, $message);
	ensureReadable($cacheUrl);
}

/**
 * Makes a cache entry readable by the web server serving index.php, which
 * may run as a different user than this script.
 *
 * @param string $cacheUrl path to screenshot in cache
 */
function ensureReadable(string $cacheUrl): void {
	if (!file_exists($cacheUrl) || (fileperms($cacheUrl) & 0777) === CACHE_FILE_MODE) {
		return;
	}

	if (!@chmod($cacheUrl, CACHE_FILE_MODE)) {
		echo(sprintf("Unable to make cache entry %s readable\n", basename($cacheUrl)));
	}
}

/**
 * Fetches a URL over HTTP, pinning each connection to a pre-validated list of
 * IP addresses for the URL's hostname.
 *
 * @param UrlValidator $validator used to validate each redirect target
 * @param string $url URL to fetch
 * @param string[] $ips validated IP addresses the initial host resolves to
 * @param string|null $etag ETag of the cached copy, sent as If-None-Match
 * @return array{status: int, body: string, etag: ?string}|false the response (status 304 when the
 *     cached copy is still current), or false on failure
 */
function fetchScreenshot(UrlValidator $validator, string $url, array $ips, ?string $etag = null): array|false {
	$maxRedirects = 3;
	$redirects = 0;
	$currentUrl = $url;
	$currentIps = $ips;

	while (true) {
		$host = parse_url($currentUrl, PHP_URL_HOST);
		$port = parse_url($currentUrl, PHP_URL_PORT)
			?: (str_starts_with($currentUrl, 'https://') ? 443 : 80);

		if (!is_string($host) || $host === '') {
			return false;
		}

		$resolveEntries = array_map(
			function (string $ip) use ($host, $port): string {
				$ip = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false
					? "[$ip]"
					: $ip;
				return "$host:$port:$ip";
			},
			$currentIps,
		);

		$body = '';
		$abortedByLimit = false;
		$responseEtag = null;

		$ch = curl_init($currentUrl);
		curl_setopt_array($ch, [
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_TIMEOUT => HTTP_TIMEOUT_S,
			CURLOPT_USERAGENT => 'nextcloud-usercontent-sync/1.0',
			CURLOPT_RESOLVE => $resolveEntries,
			CURLOPT_SSL_VERIFYPEER => true,
			CURLOPT_SSL_VERIFYHOST => 2,
			CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
			CURLOPT_HTTPHEADER => $etag !== null ? ['If-None-Match: ' . $etag] : [],
			CURLOPT_HEADERFUNCTION => function ($curl, $header) use (&$responseEtag): int {
				if (stripos($header, 'ETag:') === 0) {
					$responseEtag = trim(substr($header, 5));
				}
				return strlen($header);
			},
			CURLOPT_WRITEFUNCTION => function ($curl, $chunk) use (&$body, &$abortedByLimit): int {
				if (strlen($body) + strlen($chunk) > MAX_SCREENSHOT_SIZE + 1) {
					$remaining = (MAX_SCREENSHOT_SIZE + 1) - strlen($body);
					if ($remaining > 0) {
						$body .= substr($chunk, 0, $remaining);
					}
					$abortedByLimit = true;
					return -1;
				}
				$body .= $chunk;
				return strlen($chunk);
			},
		]);

		curl_exec($ch);
		$status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$redirectUrl = curl_getinfo($ch, CURLINFO_REDIRECT_URL);
		$errno = curl_errno($ch);
		curl_close($ch);

		if ($status >= 300 && $status < 400 && is_string($redirectUrl) && $redirectUrl !== '') {
			$redirects++;
			if ($redirects > $maxRedirects) {
				return false;
			}

			// Validate the redirect target the same way as the initial URL before following it
			try {
				$currentIps = $validator->validate($redirectUrl);
			} catch (UrlValidationException $e) {
				return false;
			}

			$currentUrl = $redirectUrl;
			continue;
		}

		if ($abortedByLimit) {
			return ['status' => $status, 'body' => $body, 'etag' => $responseEtag];
		}

		if ($errno === 0 && $status === 304 && $etag !== null) {
			return ['status' => 304, 'body' => '', 'etag' => $responseEtag ?? $etag];
		}

		if ($errno !== 0 || $status < 200 || $status >= 300) {
			return false;
		}

		return ['status' => $status, 'body' => $body, 'etag' => $responseEtag];
	}
}

/**
 * @param UrlValidator $validator
 * @param array $screenshot decoded JSON of a single screenshot entry
 */
function handleScreenshot(UrlValidator $validator, array $screenshot): void {
	$resolved = resolveScreenshotUrl($screenshot['url']);
	if ($resolved === null) {
		return;
	}

	[$base64Url, $url] = $resolved;
	$trimmedUrl = trim($url);

	if (!str_starts_with($trimmedUrl, 'https://')) {
		return;
	}

	$cacheUrl = __DIR__ . '/cache/' . $base64Url;
	$failMarker = __DIR__ . '/cache-failed/' . $base64Url;
	$metaUrl = __DIR__ . '/cache-meta/' . $base64Url;

	if (file_exists($cacheUrl)) {
		ensureReadable($cacheUrl);

		if (!file_exists($failMarker)) {
			// Fetched successfully before: only check the origin for a changed image now and then
			refreshScreenshot($validator, $trimmedUrl, $cacheUrl, $metaUrl);
			return;
		}

		if ((time() - filemtime($failMarker)) < RETRY_BACKOFF_S) {
			// Fetch failed recently, don't hammer the origin - try again later
			return;
		}

		// Backoff has elapsed, fall through and retry the fetch
	}

	foreach ([$failMarker, $metaUrl] as $path) {
		if (!is_dir(dirname($path))) {
			mkdir(dirname($path), 0755, true);
		}
	}

	try {
		$ips = $validator->validate($trimmedUrl);
	} catch (UrlValidationException $e) {
		markFailedFetch($cacheUrl, $failMarker, $url, 'Failed to fetch image');
		return;
	}

	$response = fetchScreenshot($validator, $trimmedUrl, $ips);

	if ($response === false) {
		markFailedFetch($cacheUrl, $failMarker, $url, 'Failed to fetch image');
		return;
	}

	if (strlen($response['body']) > MAX_SCREENSHOT_SIZE) {
		markFailedFetch($cacheUrl, $failMarker, $url, 'Image exceeds file size limit');
		return;
	}

	try {
		$stored = storeImage($response['body'], $cacheUrl);
	} catch (RuntimeException $e) {
		// A local problem, not the origin's: no placeholder and no backoff, retry next run
		echo(sprintf("Skipped url %s (%s)\n", $url, $e->getMessage()));
		return;
	}
	if (!$stored) {
		markFailedFetch($cacheUrl, $failMarker, $url, 'Image not recognized');
		return;
	}

	if (file_exists($failMarker)) {
		unlink($failMarker);
	}
	writeMeta($metaUrl, $response['etag']);

	echo(sprintf("Synced url %s\n", $url));
}

/**
 * Replaces a cache entry with an image, atomically and readable by the web
 * server. Nothing is written if the data is not an image.
 *
 * @param string $data image data
 * @param string $cacheUrl path to screenshot in cache
 * @return bool whether the data was an image and was stored
 * @throws RuntimeException if the image could not be written locally
 */
function storeImage(string $data, string $cacheUrl): bool {
	$tempUrl = tempnam(sys_get_temp_dir(), 'screenshot');
	if ($tempUrl === false) {
		throw new RuntimeException('cannot create a temporary file');
	}

	if (file_put_contents($tempUrl, $data) === false) {
		unlink($tempUrl);
		throw new RuntimeException('cannot write a temporary file');
	}

	$mimeType = mime_content_type($tempUrl);
	if ($mimeType === false || !str_starts_with($mimeType, 'image/')) {
		unlink($tempUrl);
		return false;
	}

	// Set before the rename, so the entry is never served unreadable
	chmod($tempUrl, CACHE_FILE_MODE);
	rename($tempUrl, $cacheUrl);
	return true;
}

/**
 * Records the origin's ETag for a cache entry. The mtime of the file is the
 * time the origin was last checked.
 *
 * @param string $metaUrl path to the metadata file of the cache entry
 * @param string|null $etag ETag the origin sent, if any
 */
function writeMeta(string $metaUrl, ?string $etag): void {
	if (!is_dir(dirname($metaUrl))) {
		mkdir(dirname($metaUrl), 0755, true);
	}
	file_put_contents($metaUrl, $etag ?? '');
}

/**
 * Checks a successfully fetched screenshot for a changed image at the origin,
 * at most every REFRESH_AFTER_S seconds. A conditional request keeps most
 * checks at a 304. The cached image is only replaced by a valid new image; on
 * any error the old one is kept.
 *
 * @param UrlValidator $validator
 * @param string $url source URL of the screenshot
 * @param string $cacheUrl path to screenshot in cache
 * @param string $metaUrl path to the metadata file of the cache entry
 */
function refreshScreenshot(UrlValidator $validator, string $url, string $cacheUrl, string $metaUrl): void {
	if (!file_exists($metaUrl)) {
		// Entries from before metadata existed: spread their first check over the
		// next REFRESH_AFTER_S instead of checking them all in one run
		writeMeta($metaUrl, null);
		touch($metaUrl, time() - (crc32($cacheUrl) % REFRESH_AFTER_S));
		return;
	}

	if ((time() - filemtime($metaUrl)) < REFRESH_AFTER_S) {
		return;
	}

	$etag = file_exists($metaUrl) ? trim((string)file_get_contents($metaUrl)) : '';

	try {
		$ips = $validator->validate($url);
		$response = fetchScreenshot($validator, $url, $ips, $etag !== '' ? $etag : null);
	} catch (UrlValidationException $e) {
		$response = false;
	}

	if ($response === false || strlen($response['body']) > MAX_SCREENSHOT_SIZE) {
		// Keep serving the image we have, and check again in REFRESH_AFTER_S
		writeMeta($metaUrl, $etag !== '' ? $etag : null);
		echo(sprintf("Kept url %s (check for changes failed)\n", $url));
		return;
	}

	if ($response['status'] === 304 || $response['body'] === file_get_contents($cacheUrl)) {
		// Unchanged: leave the file alone, so the ETag browsers have stays valid
		writeMeta($metaUrl, $response['etag']);
		return;
	}

	try {
		$stored = storeImage($response['body'], $cacheUrl);
	} catch (RuntimeException $e) {
		// A local problem: keep the old image and the old check time, so the next run retries
		echo(sprintf("Kept url %s (%s)\n", $url, $e->getMessage()));
		return;
	}
	if (!$stored) {
		writeMeta($metaUrl, $etag !== '' ? $etag : null);
		echo(sprintf("Kept url %s (changed origin is not an image)\n", $url));
		return;
	}

	writeMeta($metaUrl, $response['etag']);
	echo(sprintf("Refreshed url %s\n", $url));
}

/**
 * @param array $apps decoded JSON from appstore
 */
function handleApps(array $apps): void {
	$validator = new UrlValidator();

	foreach ($apps as $app) {
		foreach ($app['screenshots'] as $screenshot) {
			try {
				handleScreenshot($validator, $screenshot);
			} catch (\Throwable $e) {
				// A single broken screenshot must never abort the whole sync run
				echo(sprintf("Error while syncing %s: %s\n", $screenshot['url'] ?? '?', $e->getMessage()));
			}
		}
	}
}

foreach($supportedVersions as $version) {
	$json = file_get_contents(
		sprintf('https://apps.nextcloud.com/api/v1/platform/%s/apps.json', $version)
	);

	if ($json === false) {
		echo(sprintf("Unable to read apps.json for version %s\n", $version));
		continue;
	}

	$apps = json_decode($json, true);
	handleApps($apps);
}

$json = file_get_contents('https://apps.nextcloud.com/api/v1/appapi_apps.json');

if ($json === false) {
	die('Unable to read appapi_apps.json');
}

$apps = json_decode($json, true);
handleApps($apps);
