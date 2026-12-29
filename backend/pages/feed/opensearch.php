<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Http;

Http::releaseSessionLock();

$siteConfig = Config::siteConfig();
$baseUrl = rtrim((string) ($siteConfig['SITEURL'] ?? ''), '/');
if ($baseUrl === '') {
    $baseUrl = Http::request()->getScheme() . '://' . Http::request()->getHttpHost();
}

$name = (string) ($siteConfig['SITENAME'] ?? 'JH');
$desc = (string) ($siteConfig['description'] ?? "Search {$name}");
$esc = static fn(string $v): string => htmlspecialchars($v, ENT_XML1 | ENT_QUOTES, 'UTF-8');

$rssSearchTag = (
    Config::featureEnabled('rss_enabled')
    && Config::featureEnabled('torrents_enabled')
    && Config::featureEnabled('search_enabled')
)
    ? "\n  <Url type=\"application/rss+xml\" method=\"get\" template=\"{$esc($baseUrl)}/rss/search/{searchTerms}/\" />"
    : '';

$xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<OpenSearchDescription xmlns="http://a9.com/-/spec/opensearch/1.1/">
  <ShortName>{$esc(mb_substr($name, 0, 16))}</ShortName>
  <Description>{$esc($desc)}</Description>
  <InputEncoding>UTF-8</InputEncoding>
  <OutputEncoding>UTF-8</OutputEncoding>
  <Image width="16" height="16" type="image/x-icon">{$esc($baseUrl)}/static/images/favicon.ico</Image>
  <Url type="text/html" method="get" template="{$esc($baseUrl)}/search/?query={searchTerms}" />{$rssSearchTag}
</OpenSearchDescription>

XML;

Http::cachedPublicResponse($xml, 'application/opensearchdescription+xml; charset=utf-8', 86400);
