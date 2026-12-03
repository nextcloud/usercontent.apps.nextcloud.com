<?php

/**
 * SPDX-FileCopyrightText: 2016-2025 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

const IMAGE_MAX_AGE_S = 86400; // browsers revalidate a real image after a day

header('Content-Security-Policy: default-src \'none\'');
header('X-Frame-Options: deny');
header('X-XSS-Protection: 1; mode=block');
header('X-Content-Type-Options: nosniff');
header('Strict-Transport-Security: max-age=15768000; includeSubDomains; preload');
header('Content-Type: application/octet-stream');
header('Content-Disposition: attachment');

$cacheItem = substr($_SERVER['REQUEST_URI'], 1);
$realPath = realpath(__DIR__ . '/cache/' . $cacheItem);
$cacheDir = realpath(__DIR__ . '/cache/');

if ($realPath === false || !str_starts_with($realPath, $cacheDir . DIRECTORY_SEPARATOR)) {
	// Never let a browser keep a miss: the image may be fetched by the next sync run
	http_response_code(404);
	header('Cache-Control: no-store');
	die('File not found');
}

$modified = filemtime($realPath);
$size = filesize($realPath);
$etag = sprintf('"%x-%x"', $modified, $size);

// A placeholder for a failed fetch, or an empty file, is replaced as soon as a
// fetch succeeds, so browsers have to revalidate it on every use.
$isPlaceholder = $size === 0 || file_exists(__DIR__ . '/cache-failed/' . basename($realPath));
header($isPlaceholder ? 'Cache-Control: no-cache' : sprintf('Cache-Control: public, max-age=%d', IMAGE_MAX_AGE_S));
header('ETag: ' . $etag);
header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $modified) . ' GMT');

$ifNoneMatch = $_SERVER['HTTP_IF_NONE_MATCH'] ?? null;
$ifModifiedSince = $_SERVER['HTTP_IF_MODIFIED_SINCE'] ?? null;
if ($ifNoneMatch !== null) {
	$notModified = in_array($etag, array_map('trim', explode(',', $ifNoneMatch)), true) || trim($ifNoneMatch) === '*';
} elseif ($ifModifiedSince !== null) {
	$since = strtotime($ifModifiedSince);
	$notModified = $since !== false && $modified <= $since;
} else {
	$notModified = false;
}

if ($notModified) {
	http_response_code(304);
	exit;
}

readfile($realPath);
