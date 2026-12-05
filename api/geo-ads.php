<?php
/**
 * Geo check for Google AdSense.
 *
 * GET /api/geo-ads.php  ->  {"ads":true|false}
 *
 * Answers whether the requesting visitor may be shown ads. Ads are shown to
 * everyone except visitors whose IP address is located in Dhaka Division,
 * Bangladesh. The decision goes by IP location only, never by device.
 * A visitor whose location cannot be determined gets no ads.
 *
 * Location source: a database stored on this server, outside the website
 * (<account home>/geo/dbip-city-lite.mmdb), read with the MaxMind DB reader in
 * <account home>/geo/lib. Cloudflare's region header is used as a second
 * opinion when it is present.
 *
 * Location data: IP Geolocation by DB-IP (https://db-ip.com), CC BY 4.0.
 *
 * Called by assets/js/ads-geo.js.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('X-Robots-Tag: noindex');

// A region or city name containing this word gets no ads.
const JKAG_BLOCK_WORD = 'dhaka';

function jkag_out(bool $ads): void
{
    echo json_encode(['ads' => $ads]);
    exit;
}

function jkag_public_ip(string $candidate): string
{
    $candidate = trim($candidate, " \t\n\r\0\x0B[]\"'");
    $ok = filter_var($candidate, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    return $ok === false ? '' : $candidate;
}

/**
 * True when a place must not be shown ads: anywhere in Dhaka Division, or a
 * Bangladeshi address whose division is not known.
 */
function jkag_blocked(string $country, string $region, string $city): bool
{
    $region = strtolower(trim($region));
    $city   = strtolower(trim($city));
    if (strpos($region . ' | ' . $city, JKAG_BLOCK_WORD) !== false) {
        return true;
    }
    return strtoupper($country) === 'BD' && $region === '';
}

/**
 * True when the request comes through a "data saver" or cloud browser's own
 * servers, so the connecting address is not the visitor's.
 */
function jkag_is_proxy_browser(): bool
{
    foreach (['HTTP_X_OPERAMINI_PHONE_UA', 'HTTP_X_OPERAMINI_FEATURES', 'HTTP_X_OPERAMINI_PHONE', 'HTTP_X_UCBROWSER_UA', 'HTTP_X_UCBROWSER_DEVICE_UA', 'HTTP_X_PUFFIN_UA'] as $h) {
        if (!empty($_SERVER[$h])) {
            return true;
        }
    }
    $ua = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
    return (bool) preg_match('/Opera Mini|OperaMini|UCBrowser|UCWEB|Puffin|Googleweblight|Silk-Accelerated/i', $ua);
}

/**
 * Addresses a proxy says it is forwarding for. A forged value here can only
 * add addresses to check, so it can only lead to fewer ads, never more.
 *
 * @return string[]
 */
function jkag_forwarded_ips(): array
{
    $found = [];
    foreach (['HTTP_X_FORWARDED_FOR', 'HTTP_FORWARDED', 'HTTP_X_REAL_IP', 'HTTP_CLIENT_IP', 'HTTP_TRUE_CLIENT_IP'] as $h) {
        if (empty($_SERVER[$h])) {
            continue;
        }
        if (preg_match_all('/[0-9A-Fa-f:.]{3,45}/', (string) $_SERVER[$h], $m)) {
            foreach ($m[0] as $candidate) {
                $ip = jkag_public_ip($candidate);
                if ($ip !== '') {
                    $found[$ip] = true;
                }
            }
        }
    }
    return array_slice(array_keys($found), 0, 3);
}

/**
 * Open the location database on this server, or return null.
 */
function jkag_reader()
{
    static $reader = null, $tried = false;
    if ($tried) {
        return $reader;
    }
    $tried = true;
    // <account home>/public_html/<site folder>/api  ->  <account home>/geo
    foreach ([dirname(__DIR__, 3) . '/geo', dirname(__DIR__, 2) . '/geo'] as $dir) {
        $db  = $dir . '/dbip-city-lite.mmdb';
        $lib = $dir . '/lib/MaxMind/Db/';
        if (!is_readable($db) || !is_readable($lib . 'Reader.php')) {
            continue;
        }
        try {
            foreach (['Reader', 'Reader/Decoder', 'Reader/InvalidDatabaseException', 'Reader/Metadata', 'Reader/Util'] as $f) {
                require_once $lib . $f . '.php';
            }
            $reader = new \MaxMind\Db\Reader($db);
            return $reader;
        } catch (\Throwable $e) {
            $reader = null;
        }
    }
    return $reader;
}

/**
 * May this single address be shown ads? Unknown location means no.
 */
function jkag_ip_allows_ads(string $ip): bool
{
    $reader = jkag_reader();
    if ($reader === null) {
        return false;
    }
    try {
        $row = $reader->get($ip);
    } catch (\Throwable $e) {
        return false;
    }
    if (!is_array($row) || empty($row['country']['iso_code'])) {
        return false;
    }
    $country = (string) $row['country']['iso_code'];
    if (!preg_match('/^[A-Za-z]{2}$/', $country)) {
        return false;
    }
    $region = isset($row['subdivisions'][0]['names']['en']) ? (string) $row['subdivisions'][0]['names']['en'] : '';
    $city   = isset($row['city']['names']['en']) ? (string) $row['city']['names']['en'] : '';
    return !jkag_blocked($country, $region, $city);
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

// 1. Cloudflare's own region/city for this visitor, when it sends them
//    ("Add visitor location headers"). Dhaka there means no ads.
$cfRegion = trim((string) ($_SERVER['HTTP_CF_REGION'] ?? ''));
$cfCity   = trim((string) ($_SERVER['HTTP_CF_IPCITY'] ?? ''));
if (($cfRegion !== '' || $cfCity !== '') && jkag_blocked('', $cfRegion, $cfCity)) {
    jkag_out(false);
}

// 2. A proxy browser that does not say whom it is fetching for leaves the
//    visitor's location unknown: no ads.
$forwarded = jkag_forwarded_ips();
if (jkag_is_proxy_browser() && $forwarded === []) {
    jkag_out(false);
}

// 3. The visitor's address, and every address a proxy says it is forwarding
//    for, must all be located outside Dhaka Division.
foreach (array_unique(array_merge([$ip], $forwarded)) as $one) {
    if (!jkag_ip_allows_ads($one)) {
        jkag_out(false);
    }
}
jkag_out(true);
