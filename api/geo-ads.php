<?php
/**
 * Geo check for Google AdSense.
 *
 * GET /api/geo-ads.php  ->  {"ads":true|false}
 *
 * Answers whether the requesting visitor may be shown ads. Visitors whose IP
 * address is located in Dhaka (city or division) get {"ads":false}, and so does
 * anyone whose location cannot be determined.
 *
 * Location source, in order:
 *   1. Cloudflare visitor location headers (cf-ipcity / cf-region), when the
 *      "Add visitor location headers" Managed Transform is enabled.
 *   2. A lookup at ipwho.is, cached per IP in cms-data/geo-cache/.
 *
 * Called by assets/js/ads-geo.js.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex');

// Visitors whose city or region name contains this word get no ads.
const JKAG_BLOCK_WORD = 'dhaka';
// How long a visitor's result is remembered, in hours.
const JKAG_CACHE_HOURS = 168;
// How long a failed lookup is remembered before trying again, in seconds.
const JKAG_FAIL_SECONDS = 600;

function jkag_out(bool $ads): void
{
    echo json_encode(['ads' => $ads]);
    exit;
}

function jkag_public_ip(string $candidate): string
{
    $candidate = trim($candidate);
    $ok = filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    return $ok === false ? '' : $candidate;
}

function jkag_blocked(string $place): bool
{
    return stripos($place, JKAG_BLOCK_WORD) !== false;
}

/**
 * Look up "city | region" for an IP address. Returns null when unknown.
 */
function jkag_lookup(string $ip): ?string
{
    $url  = 'https://ipwho.is/' . rawurlencode($ip) . '?fields=success,country_code,region,city';
    $body = null;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $res  = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if (is_string($res) && $code === 200) {
            $body = $res;
        }
    } else {
        $ctx = stream_context_create(['http' => ['timeout' => 4, 'follow_location' => 0]]);
        $res = @file_get_contents($url, false, $ctx);
        if (is_string($res)) {
            $body = $res;
        }
    }

    if ($body === null) {
        return null;
    }
    $data = json_decode($body, true);
    if (!is_array($data) || empty($data['success'])) {
        return null;
    }
    $city   = isset($data['city']) ? (string) $data['city'] : '';
    $region = isset($data['region']) ? (string) $data['region'] : '';
    if ($city === '' && $region === '') {
        return null;
    }
    return $city . ' | ' . $region;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    http_response_code(405);
    jkag_out(false);
}

// The site is behind Cloudflare, so the visitor's address is in CF-Connecting-IP.
$ip = jkag_public_ip((string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? ''));
if ($ip === '') {
    $ip = jkag_public_ip((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
}
if ($ip === '') {
    jkag_out(false);
}

// 1. Cloudflare location headers, when enabled.
$cfCity   = trim((string) ($_SERVER['HTTP_CF_IPCITY'] ?? ''));
$cfRegion = trim((string) ($_SERVER['HTTP_CF_REGION'] ?? ''));
if ($cfCity !== '' || $cfRegion !== '') {
    jkag_out(!jkag_blocked($cfCity . ' | ' . $cfRegion));
}

// 2. Cached answer for this address.
$cacheDir  = dirname(__DIR__) . '/cms-data/geo-cache';
$cacheFile = $cacheDir . '/' . hash('sha256', $ip) . '.txt';
$canCache  = is_dir($cacheDir) || @mkdir($cacheDir, 0755, true);

if ($canCache && is_file($cacheFile)) {
    $value = trim((string) @file_get_contents($cacheFile));
    $age   = time() - (int) @filemtime($cacheFile);
    if (($value === 'show' || $value === 'hide') && $age < JKAG_CACHE_HOURS * 3600) {
        jkag_out($value === 'show');
    }
    if ($value === 'fail' && $age < JKAG_FAIL_SECONDS) {
        jkag_out(false);
    }
}

// 3. Fresh lookup.
$place = jkag_lookup($ip);
if ($place === null) {
    if ($canCache) {
        @file_put_contents($cacheFile, 'fail', LOCK_EX);
    }
    jkag_out(false);
}

$ads = !jkag_blocked($place);
if ($canCache) {
    @file_put_contents($cacheFile, $ads ? 'show' : 'hide', LOCK_EX);

    // Occasionally clear out old cache files.
    if (random_int(1, 200) === 1) {
        $cutoff = time() - (JKAG_CACHE_HOURS + 24) * 3600;
        foreach ((array) glob($cacheDir . '/*.txt') as $old) {
            if (is_file($old) && (int) @filemtime($old) < $cutoff) {
                @unlink($old);
            }
        }
    }
}
jkag_out($ads);
