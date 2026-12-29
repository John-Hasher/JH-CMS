<?php
declare(strict_types=1);

use JH\Common\Config;
use JH\Http;

Http::releaseSessionLock();
$cfg = Config::siteConfig();
if (!(bool) ($cfg['api_enabled'] ?? true)) {
    Http::cachedPrivateJson(['ok' => false, 'error' => 'API is currently disabled by site configuration.'], 503, ['Cache-Control' => 'private, no-store']);
}

$siteUrl = rtrim((string) ($cfg['SITEURL'] ?? 'https://localhost'), '/');
$siteName = (string) ($cfg['SITENAME'] ?? 'JH CMS');
$torrentsEnabled = (bool) ($cfg['torrents_enabled'] ?? true);
$searchEnabled = (bool) ($cfg['search_enabled'] ?? true);
$blogEnabled = (bool) ($cfg['blog_enabled'] ?? true);
$communityEnabled = (bool) ($cfg['community_enabled'] ?? true) && (bool) ($cfg['FORUMS'] ?? false);

$descParts = [];
if ($torrentsEnabled) {
    $descParts[] = 'torrents';
    $descParts[] = 'bookmarks';
}
if ($blogEnabled) {
    $descParts[] = 'blogs';
}
if ($communityEnabled) {
    $descParts[] = 'community';
}
$descParts[] = 'FAQ';
$descCount = \count($descParts);
if ($descCount === 1) {
    $descSummary = $descParts[0];
} elseif ($descCount === 2) {
    $descSummary = $descParts[0] . ' and ' . $descParts[1];
} else {
    $lastPart = array_pop($descParts);
    $descSummary = implode(', ', $descParts) . ', and ' . $lastPart;
}

$paths = [];
if ($torrentsEnabled && $searchEnabled) {
    $paths['/'] = [
        'get' => ['summary' => 'API status & key metadata', 'responses' => ['200' => ['description' => 'OK']]],
    ];
    $paths['/search'] = [
        'get' => [
            'summary' => 'Search torrents',
            'parameters' => [
                ['name' => 'q', 'in' => 'query', 'schema' => ['type' => 'string']],
                ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 1]],
                ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 25]],
            ],
            'responses' => ['200' => ['description' => 'Paginated torrent results']],
        ],
    ];
}
if ($torrentsEnabled) {
    $paths['/torrents/{id}'] = [
        'get' => [
            'summary' => 'Get single torrent metadata',
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
            'responses' => ['200' => ['description' => 'Torrent details'], '404' => ['description' => 'Not found']],
        ],
    ];
    $paths['/bookmarks'] = [
        'get' => [
            'summary' => 'List authenticated user bookmarks',
            'responses' => ['200' => ['description' => 'Paginated bookmarks']],
        ],
    ];
}
if ($blogEnabled) {
    $paths['/blogs'] = [
        'get' => ['summary' => 'List published blog posts', 'responses' => ['200' => ['description' => 'Paginated blog posts']]],
    ];
    $paths['/blogs/{id}'] = [
        'get' => [
            'summary' => 'Get single blog post',
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
            'responses' => ['200' => ['description' => 'Blog post'], '404' => ['description' => 'Not found']],
        ],
    ];
}
if ($communityEnabled) {
    $paths['/community/forums'] = [
        'get' => ['summary' => 'List readable forums', 'responses' => ['200' => ['description' => 'Forum list']]],
    ];
    $paths['/community/topics'] = [
        'get' => ['summary' => 'List readable topics', 'responses' => ['200' => ['description' => 'Paginated topics']]],
    ];
    $paths['/community/topics/{id}'] = [
        'get' => [
            'summary' => 'Get single topic with posts',
            'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
            'responses' => ['200' => ['description' => 'Topic & posts'], '404' => ['description' => 'Not found']],
        ],
    ];
}
$paths['/faq'] = [
    'get' => [
        'summary' => 'List FAQ categories and questions',
        'responses' => ['200' => ['description' => 'FAQ index']],
    ],
];
$paths['/faq/{id}'] = [
    'get' => [
        'summary' => 'Get single FAQ question & answer',
        'parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
        'responses' => ['200' => ['description' => 'FAQ detail'], '404' => ['description' => 'Not found']],
    ],
];

$spec = [
    'openapi' => '3.1.0',
    'info' => [
        'title' => $siteName . ' Read-Only API',
        'version' => '1.0.0',
        'description' => 'Tokenized read-only JSON API for ' . $descSummary . '.',
    ],
    'servers' => [
        ['url' => $siteUrl . '/api/v1'],
    ],
    'components' => [
        'securitySchemes' => [
            'bearerAuth' => [
                'type' => 'http',
                'scheme' => 'bearer',
                'description' => 'Personal API key (jh_...) issued via Account Settings -> Security.',
            ],
            'apiKeyHeader' => [
                'type' => 'apiKey',
                'in' => 'header',
                'name' => 'X-API-Key',
            ],
        ],
    ],
    'security' => [
        ['bearerAuth' => []],
        ['apiKeyHeader' => []],
    ],
    'paths' => $paths,
];

Http::cachedPublicResponse(
    json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
    'application/json; charset=utf-8',
    300
);
