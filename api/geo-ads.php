<?php
/**
 * Geo check for Google AdSense.
 *
 * GET /api/geo-ads.php  ->  {"ads":true|false}
 *
 * Answers whether the requesting visitor may be shown ads. Visitors whose IP
 * address is located in Bangladesh get {"ads":false}, and so does anyone whose
 * country cannot be determined.
 *
 * Country source, in order:
 *   1. Cloudflare's CF-IPCountry header (the site is behind Cloudflare).
 *   2. A lookup at ipwho.is, cached per IP in cms-data/geo-cache/.
 *
 * Called by assets/js/ads-geo.js.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex');

// Visitors located in this country (ISO code) get no ads.
const JKAG_BLOCK_COUNTRY = 'BD';
// Extra safety net: a city or region name containing this word also gets no ads.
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

function jkag_blocked(string $country, string $city, string $region): bool
{
    if (strtoupper($country) === JKAG_BLOCK_COUNTRY) {
        return true;
    }
    return stripos($city . ' | ' . $region, JKAG_BLOCK_WORD) !== false;
}

/**
 * Look up country, city and region for an IP address.
 * Returns null when the country is unknown.
 */
function jkag_lookup(string $ip): ?array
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
    $country = isset($data['country_code']) ? trim((string) $data['country_code']) : '';
    if (!preg_match('/^[A-Za-z]{2}$/', $country)) {
        return null;
    }
    return [
        'country' => $country,
        'city'    => isset($data['city']) ? (string) $data['city'] : '',
        'region'  => isset($data['region']) ? (string) $data['region'] : '',
    ];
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

// 1. Cloudflare's own country for this visitor. Any sign of Bangladesh or
//    Dhaka in the Cloudflare headers means no ads, with no further lookup.
$cfCountry = strtoupper(trim((string) ($_SERVER['HTTP_CF_IPCOUNTRY'] ?? '')));
$cfCity    = trim((string) ($_SERVER['HTTP_CF_IPCITY'] ?? ''));
$cfRegion  = trim((string) ($_SERVER['HTTP_CF_REGION'] ?? ''));
if (jkag_blocked($cfCountry, $cfCity, $cfRegion)) {
    jkag_out(false);
}

// 2. Cached answer for this address.
$cacheDir  = dirname(__DIR__) . '/cms-data/geo-cache';
$cacheFile = $cacheDir . '/c2_' . hash('sha256', $ip) . '.txt';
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

// 3. Lookup of the address itself. Ads are allowed only when this lookup
//    also places the visitor outside Bangladesh.
$place = jkag_lookup($ip);
if ($place === null) {
    if ($canCache) {
        @file_put_contents($cacheFile, 'fail', LOCK_EX);
    }
    jkag_out(false);
}

$ads = !jkag_blocked($place['country'], $place['city'], $place['region']);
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
