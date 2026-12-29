<?php
declare(strict_types=1);

namespace JH\Feed;

use JH\Http;

/**
 * Shared request parsing, pagination, error handling, and cache headers for RSS/Atom feed endpoints.
 */
final class FeedResponder
{
    public static function plainError(string $message, int $status): never
    {
        Http::response($message, $status, ['Content-Type' => 'text/plain; charset=utf-8']);
    }

    public static function guardMembersOnly(array $siteConfig, array $curuser): void
    {
        Http::releaseSessionLock();
        if (!empty($siteConfig['MEMBERSONLY']) && (int) ($curuser['id'] ?? 0) <= 0) {
            self::plainError('Members only.', 403);
        }
    }

    /**
     * @return array{format: string, page: int, limit: int, hasLimit: bool}
     */
    public static function parseRequest(): array
    {
        $format = Http::attribute('format', 'rss') === 'atom' ? 'atom' : 'rss';
        $page = max(1, (int) (Http::attribute('pg', null) ?? Http::query('page', 1)));
        $rawLimit = Http::query('limit');
        $hasLimit = $rawLimit !== null;
        $limit = $hasLimit ? max(10, min(50, (int) $rawLimit)) : 25;

        return [
            'format'   => $format,
            'page'     => $page,
            'limit'    => $limit,
            'hasLimit' => $hasLimit,
        ];
    }

    /**
     * @param callable(int): string $pageUrl
     * @return array{totalPages: int, selfUrl: string, firstUrl: string, prevUrl: ?string, nextUrl: ?string, lastUrl: string}
     */
    public static function paginate(int $page, int $limit, int $total, callable $pageUrl): array
    {
        $totalPages = max(1, (int) ceil($total / $limit));
        if ($page > 1 && ($total === 0 || $page > $totalPages)) {
            self::plainError('Page not found.', 404);
        }

        return [
            'totalPages' => $totalPages,
            'selfUrl'    => $pageUrl($page),
            'firstUrl'   => $pageUrl(1),
            'prevUrl'    => $page > 1 ? $pageUrl($page - 1) : null,
            'nextUrl'    => $page < $totalPages ? $pageUrl($page + 1) : null,
            'lastUrl'    => $pageUrl($totalPages),
        ];
    }

    /**
     * @param array<string, string> $extraHeaders
     */
    public static function sendXml(string $xml, string $contentType, bool $cachePublic, int $maxAge = 180, array $extraHeaders = []): never
    {
        if ($cachePublic) {
            Http::cachedPublicResponse($xml, $contentType, $maxAge, $extraHeaders);
        }

        $headers = array_merge([
            'Content-Type'  => $contentType,
            'Cache-Control' => 'private, no-store',
        ], $extraHeaders);
        Http::response($xml, 200, $headers);
    }
}
