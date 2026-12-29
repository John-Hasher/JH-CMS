<?php
declare(strict_types=1);

namespace JH\Feed;

use JH\Http;

/**
 * Shared RSS 2.0 and Atom 1.0 feed generator + plain-text summary helper.
 */
final class FeedXml
{
    public static function baseUrl(array $siteConfig): string
    {
        $baseUrl = rtrim((string) ($siteConfig['SITEURL'] ?? ''), '/');
        if ($baseUrl !== '') {
            return $baseUrl;
        }
        $req = Http::request();
        return $req->getScheme() . '://' . $req->getHttpHost();
    }

    public static function plainSummary(string $text, int $maxChars = 300): string
    {
        $text = (string) preg_replace('/\[img\].*?\[\/img\]/is', ' ', $text);
        $text = (string) preg_replace('/\[\/?[a-z0-9*]+(?:=[^\]]*)?\]/i', ' ', $text);
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($maxChars > 0 && mb_strlen($text, 'UTF-8') > $maxChars) {
            return rtrim(mb_substr($text, 0, $maxChars, 'UTF-8')) . '…';
        }
        return $text;
    }

    /**
     * @param array{
     *     title: string,
     *     link: string,
     *     description: string,
     *     selfUrl: string,
     *     firstUrl: string,
     *     prevUrl?: ?string,
     *     nextUrl?: ?string,
     *     lastUrl: string,
     *     updatedTs: int
     * } $channel
     * @param list<array{
     *     title: string,
     *     url: string,
     *     guid?: string,
     *     publishedTs: int,
     *     summary: string,
     *     author?: ?string,
     *     category?: ?string,
     *     enclosure?: ?array{url: string, length: int, type: string}
     * }> $items
     * @return array{xml: string, contentType: string}
     */
    public static function render(array $channel, array $items, string $format = 'rss'): array
    {
        $format = $format === 'atom' ? 'atom' : 'rss';
        $esc = static fn(string $val): string => htmlspecialchars($val, ENT_XML1 | ENT_QUOTES, 'UTF-8');

        $title = (string) $channel['title'];
        $link = (string) $channel['link'];
        $description = (string) $channel['description'];
        $selfUrl = (string) $channel['selfUrl'];
        $firstUrl = (string) $channel['firstUrl'];
        $prevUrl = $channel['prevUrl'] ?? null;
        $nextUrl = $channel['nextUrl'] ?? null;
        $lastUrl = (string) $channel['lastUrl'];
        $updatedTs = (int) $channel['updatedTs'];

        $itemsXml = '';
        foreach ($items as $item) {
            $itemTitle = $item['title'];
            $itemUrl = $item['url'];
            $guid = $item['guid'] ?? $itemUrl;
            $publishedTs = $item['publishedTs'];
            $summary = $item['summary'];
            $author = trim((string) ($item['author'] ?? ''));
            $category = trim((string) ($item['category'] ?? ''));
            $enclosure = $item['enclosure'] ?? null;

            if ($format === 'atom') {
                $updatedIso = gmdate(DATE_ATOM, $publishedTs);
                $itemsXml .= "\n  <entry>"
                    . "\n    <id>" . $esc($guid) . "</id>"
                    . "\n    <title>" . $esc($itemTitle) . "</title>"
                    . "\n    <link rel=\"alternate\" type=\"text/html\" href=\"" . $esc($itemUrl) . "\" />"
                    . ($enclosure !== null
                        ? "\n    <link rel=\"enclosure\" type=\"" . $esc((string) $enclosure['type']) . "\" href=\"" . $esc((string) $enclosure['url']) . "\" length=\"" . (int) $enclosure['length'] . "\" />"
                        : '')
                    . "\n    <updated>{$updatedIso}</updated>"
                    . ($author !== '' ? "\n    <author><name>" . $esc($author) . "</name></author>" : '')
                    . ($category !== '' ? "\n    <category term=\"" . $esc($category) . "\" />" : '')
                    . "\n    <summary>" . $esc($summary) . "</summary>"
                    . "\n  </entry>";
            } else {
                $pubDate = gmdate(DATE_RSS, $publishedTs);
                $itemsXml .= "\n    <item>"
                    . "\n      <title>" . $esc($itemTitle) . "</title>"
                    . "\n      <link>" . $esc($itemUrl) . "</link>"
                    . "\n      <guid isPermaLink=\"true\">" . $esc($guid) . "</guid>"
                    . "\n      <pubDate>{$pubDate}</pubDate>"
                    . ($author !== '' ? "\n      <dc:creator>" . $esc($author) . "</dc:creator>" : '')
                    . ($category !== '' ? "\n      <category>" . $esc($category) . "</category>" : '')
                    . "\n      <description>" . $esc($summary) . "</description>"
                    . ($enclosure !== null
                        ? "\n      <enclosure url=\"" . $esc((string) $enclosure['url']) . "\" length=\"" . (int) $enclosure['length'] . "\" type=\"" . $esc((string) $enclosure['type']) . "\" />"
                        : '')
                    . "\n    </item>";
            }
        }

        if ($format === 'atom') {
            $pagingXml = "\n  <link rel=\"first\" type=\"application/atom+xml\" href=\"" . $esc($firstUrl) . "\" />"
                . ($prevUrl !== null ? "\n  <link rel=\"previous\" type=\"application/atom+xml\" href=\"" . $esc($prevUrl) . "\" />" : '')
                . ($nextUrl !== null ? "\n  <link rel=\"next\" type=\"application/atom+xml\" href=\"" . $esc($nextUrl) . "\" />" : '')
                . "\n  <link rel=\"last\" type=\"application/atom+xml\" href=\"" . $esc($lastUrl) . "\" />";

            $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
                . "<feed xmlns=\"http://www.w3.org/2005/Atom\">\n"
                . "  <id>" . $esc($link) . "</id>\n"
                . "  <title>" . $esc($title) . "</title>\n"
                . "  <subtitle>" . $esc($description) . "</subtitle>\n"
                . "  <link rel=\"self\" type=\"application/atom+xml\" href=\"" . $esc($selfUrl) . "\" />"
                . $pagingXml . "\n"
                . "  <link rel=\"alternate\" type=\"text/html\" href=\"" . $esc($link) . "\" />\n"
                . "  <updated>" . gmdate(DATE_ATOM, $updatedTs) . "</updated>"
                . $itemsXml
                . "\n</feed>\n";

            return ['xml' => $xml, 'contentType' => 'application/atom+xml; charset=utf-8'];
        }

        $rssPagingXml = "\n    <atom:link href=\"" . $esc($firstUrl) . "\" rel=\"first\" type=\"application/rss+xml\" />"
            . ($prevUrl !== null ? "\n    <atom:link href=\"" . $esc($prevUrl) . "\" rel=\"previous\" type=\"application/rss+xml\" />" : '')
            . ($nextUrl !== null ? "\n    <atom:link href=\"" . $esc($nextUrl) . "\" rel=\"next\" type=\"application/rss+xml\" />" : '')
            . "\n    <atom:link href=\"" . $esc($lastUrl) . "\" rel=\"last\" type=\"application/rss+xml\" />";

        $xml = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<rss version=\"2.0\" xmlns:atom=\"http://www.w3.org/2005/Atom\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\">\n"
            . "  <channel>\n"
            . "    <title>" . $esc($title) . "</title>\n"
            . "    <link>" . $esc($link) . "</link>\n"
            . "    <description>" . $esc($description) . "</description>\n"
            . "    <lastBuildDate>" . gmdate(DATE_RSS, $updatedTs) . "</lastBuildDate>\n"
            . "    <atom:link href=\"" . $esc($selfUrl) . "\" rel=\"self\" type=\"application/rss+xml\" />"
            . $rssPagingXml
            . $itemsXml
            . "\n  </channel>\n"
            . "</rss>\n";

        return ['xml' => $xml, 'contentType' => 'application/rss+xml; charset=utf-8'];
    }
}
