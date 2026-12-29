<?php
use JH\Common\Config;
use JH\Http;
use JH\Init\Init;
use JH\Routes\Load;
use JH\Theme\SiteGate;
use JH\Theme\View;
use Symfony\Component\HttpFoundation\Request; //if you are using proxy/load balancer

$appRoot = is_file(dirname(__DIR__) . '/backend/bootstrap.php')
    ? dirname(__DIR__)
    : dirname(__DIR__) . '/jhsoft';
if (!defined('APP_ROOT')) {
    define('APP_ROOT', $appRoot);
}
if (!defined('PUBLIC_ROOT')) {
    define('PUBLIC_ROOT', __DIR__);
}
require_once $appRoot . '/backend/bootstrap.php';


// If you are going to use reverse proxy/ behind a proxy/ using a load balancer then declare the IP for safe fetching of client IPs
// Declare exactly which proxy IP blocks to trust and which headers are safe
// Below are examples for your reference, make sure you configure the trusted proxies properly
//For Ngnix/Apache on same server as a reverse proxy
/*
Request::setTrustedProxies(
    ['127.0.0.1', '::1'], // Array of trusted IPs
    // Explicitly pass a bitfield combination of the exact headers you trust
    Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO
);
*/
// For AWS ALB / Elastic Load Balancing
/*
Request::setTrustedProxies(
    ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
    Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_PORT
);
*/
// For Cloudflare
/*
Request::setTrustedProxies(
    // Example ranges (Check Cloudflare's site for the live list)
    ['103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22'],
    Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO
);
*/
// Optional comma-separated reverse proxy IPs/CIDRs in DB.env: TRUSTED_PROXIES=127.0.0.1,10.0.0.0/8
$rawProxies = $_ENV['TRUSTED_PROXIES'] ?? (getenv('TRUSTED_PROXIES') !== false ? getenv('TRUSTED_PROXIES') : '');
if (is_string($rawProxies) && trim($rawProxies) !== '') {
    $proxies = array_values(array_filter(array_map('trim', explode(',', $rawProxies)), static fn(string $p): bool => $p !== ''));
    if ($proxies !== []) {
        Request::setTrustedProxies(
            $proxies,
            Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT
        );
    }
}
// Optional comma-separated trusted host patterns in DB.env: TRUSTED_HOSTS=^example\.com$,^www\.example\.com$
$rawHosts = $_ENV['TRUSTED_HOSTS'] ?? (getenv('TRUSTED_HOSTS') !== false ? getenv('TRUSTED_HOSTS') : '');
if (is_string($rawHosts) && trim($rawHosts) !== '') {
    $hosts = array_values(array_filter(array_map('trim', explode(',', $rawHosts)), static fn(string $h): bool => $h !== ''));
    if ($hosts !== []) {
        Request::setTrustedHosts($hosts);
    }
}
// Zero-session fast-path for public gallery images & avatars (avoids session lock + FastRoute overhead)
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') {
    $reqPath = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    if (preg_match('~^/image/([A-Za-z0-9\-_%]+)(?:/(thumb|full))?/?$~', $reqPath, $imgMatch)) {
        $fastCfg = Config::siteConfig();
        if (!empty($fastCfg['SITE_ONLINE']) && empty($fastCfg['MEMBERSONLY'])) {
            Http::request()->attributes->set('name', rawurldecode($imgMatch[1]));
            Http::request()->attributes->set('type', $imgMatch[2] ?? 'full');
            require $appRoot . '/backend/pages/response/image.php';
            exit;
        }
    }
}

if (Http::hasSessionCookie()) {
    Http::session();
}
Init::dbConn();

//pages
Load::$root      = Config::folder(). '/backend/pages/'; //controller files
Load::$cacheFile = Config::folder() . '/cache/router/routes.cache';   // optional
Load::$debug     = APP_DEBUG;
//templates
View::$templates   = Config::folder(). '/view/';    // Latte files
View::$debug       = APP_DEBUG;

SiteGate::check();

Load::dispatch();
