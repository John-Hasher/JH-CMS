<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\FeatureFlag;
use JH\Routes\RateLimit;
use JH\Routes\Route;

final class FeedController extends BaseController
{
    /**
     * Resolve optional /{parent}/[{child}/[{pg:\d+}/]] parameters where a numeric segment stands for page number.
     *
     * @return array{pcat: ?string, scat: ?string, pg: ?int}
     */
    private static function resolveBrowseAttrs(?string $parent = null, ?string $child = null, ?int $pg = null): array
    {
        if ($parent !== null && is_numeric($parent) && $child === null && $pg === null) {
            return ['pcat' => null, 'scat' => null, 'pg' => (int) $parent];
        }
        if ($child !== null && is_numeric($child) && $pg === null) {
            return ['pcat' => $parent, 'scat' => null, 'pg' => (int) $child];
        }
        return ['pcat' => $parent, 'scat' => $child, 'pg' => $pg];
    }

    // ---- RSS 2.0 routes ----

    #[Route('GET', '/rss/', name: 'feed.rss')]
    #[FeatureFlag('rss_enabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rss(): void
    {
        self::requirePage('feed/feed', ['format' => 'rss', 'allow_builder' => true]);
    }

    #[Route('GET', '/rss.xml', name: 'feed.rss.xml')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssXml(): void
    {
        self::requirePage('feed/feed', ['format' => 'rss', 'mode' => 'latest']);
    }

    #[Route('GET', '/rss/{pg:\d+}/', name: 'feed.rss.page')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssPage(int $pg): void
    {
        self::requirePage('feed/feed', ['format' => 'rss', 'mode' => 'latest', 'pg' => $pg]);
    }

    #[Route('GET', '/rss/latest/[{pg:\d+}/]', name: 'feed.rss.latest')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssLatest(?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'rss', 'mode' => 'latest', 'pg' => $pg]);
    }

    #[Route('GET', '/rss/top/[{parent}/[{child}/[{pg:\d+}/]]]', name: 'feed.rss.top')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssTop(?string $parent = null, ?string $child = null, ?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'rss', 'mode' => 'top'] + self::resolveBrowseAttrs($parent, $child, $pg));
    }

    #[Route('GET', '/rss/search/{q}/[{pg:\d+}/]', name: 'feed.rss.search')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[FeatureFlag('search_enabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssSearch(string $q, ?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'rss', 'q' => $q, 'pg' => $pg]);
    }

    #[Route('GET', '/rss/category/{parent}/[{child}/[{pg:\d+}/]]', name: 'feed.rss.category')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssCategory(string $parent, ?string $child = null, ?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'rss'] + self::resolveBrowseAttrs($parent, $child, $pg));
    }

    #[Route('GET', '/rss/blog/[{pg:\d+}/]', name: 'feed.rss.blog')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('blog_enabled', messageKey: 'feature.blog.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssBlog(?int $pg = null): void
    {
        self::requirePage('feed/blog', ['format' => 'rss', 'type' => 'all', 'pg' => $pg]);
    }

    #[Route('GET', '/rss/blog/news/[{pg:\d+}/]', name: 'feed.rss.blog.news')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('blog_enabled', messageKey: 'feature.blog.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssBlogNews(?int $pg = null): void
    {
        self::requirePage('feed/blog', ['format' => 'rss', 'type' => 'news', 'pg' => $pg]);
    }

    #[Route('GET', '/rss/blog/user/{username}/[{pg:\d+}/]', name: 'feed.rss.blog.user')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('blog_enabled', messageKey: 'feature.blog.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssBlogUser(string $username, ?int $pg = null): void
    {
        self::requirePage('feed/blog', ['format' => 'rss', 'type' => 'user', 'username' => $username, 'pg' => $pg]);
    }

    #[Route('GET', '/rss/community/[{pg:\d+}/]', name: 'feed.rss.community')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('community_enabled', messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssCommunity(?int $pg = null): void
    {
        self::requirePage('feed/community', ['format' => 'rss', 'pg' => $pg]);
    }

    #[Route('GET', '/rss/community/topic/{topicId:\d+}/[{pg:\d+}/]', name: 'feed.rss.community.topic')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('community_enabled', messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssCommunityTopic(int $topicId, ?int $pg = null): void
    {
        self::requirePage('feed/community_topic', ['format' => 'rss', 'topicId' => $topicId, 'pg' => $pg]);
    }

    #[Route('GET', '/rss/community/{slug:(?!topic$)[a-z][a-z0-9-]*}/[{pg:\d+}/]', name: 'feed.rss.community.forum')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('community_enabled', messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssCommunityForum(string $slug, ?int $pg = null): void
    {
        self::requirePage('feed/community', ['format' => 'rss', 'slug' => $slug, 'pg' => $pg]);
    }

    #[Route('GET', '/rss/{parent}/[{child}/[{pg:\d+}/]]', name: 'feed.rss.browse')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function rssBrowse(string $parent, ?string $child = null, ?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'rss'] + self::resolveBrowseAttrs($parent, $child, $pg));
    }

    // ---- Atom 1.0 routes ----

    #[Route('GET', '/atom/', name: 'feed.atom')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atom(): void
    {
        self::requirePage('feed/feed', ['format' => 'atom', 'mode' => 'latest']);
    }

    #[Route('GET', '/atom.xml', name: 'feed.atom.xml')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomXml(): void
    {
        self::requirePage('feed/feed', ['format' => 'atom', 'mode' => 'latest']);
    }

    #[Route('GET', '/atom/{pg:\d+}/', name: 'feed.atom.page')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomPage(int $pg): void
    {
        self::requirePage('feed/feed', ['format' => 'atom', 'mode' => 'latest', 'pg' => $pg]);
    }

    #[Route('GET', '/atom/latest/[{pg:\d+}/]', name: 'feed.atom.latest')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomLatest(?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'atom', 'mode' => 'latest', 'pg' => $pg]);
    }

    #[Route('GET', '/atom/top/[{parent}/[{child}/[{pg:\d+}/]]]', name: 'feed.atom.top')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomTop(?string $parent = null, ?string $child = null, ?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'atom', 'mode' => 'top'] + self::resolveBrowseAttrs($parent, $child, $pg));
    }

    #[Route('GET', '/atom/search/{q}/[{pg:\d+}/]', name: 'feed.atom.search')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[FeatureFlag('search_enabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomSearch(string $q, ?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'atom', 'q' => $q, 'pg' => $pg]);
    }

    #[Route('GET', '/atom/category/{parent}/[{child}/[{pg:\d+}/]]', name: 'feed.atom.category')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomCategory(string $parent, ?string $child = null, ?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'atom'] + self::resolveBrowseAttrs($parent, $child, $pg));
    }

    #[Route('GET', '/atom/blog/[{pg:\d+}/]', name: 'feed.atom.blog')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('blog_enabled', messageKey: 'feature.blog.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomBlog(?int $pg = null): void
    {
        self::requirePage('feed/blog', ['format' => 'atom', 'type' => 'all', 'pg' => $pg]);
    }

    #[Route('GET', '/atom/blog/news/[{pg:\d+}/]', name: 'feed.atom.blog.news')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('blog_enabled', messageKey: 'feature.blog.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomBlogNews(?int $pg = null): void
    {
        self::requirePage('feed/blog', ['format' => 'atom', 'type' => 'news', 'pg' => $pg]);
    }

    #[Route('GET', '/atom/blog/user/{username}/[{pg:\d+}/]', name: 'feed.atom.blog.user')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('blog_enabled', messageKey: 'feature.blog.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomBlogUser(string $username, ?int $pg = null): void
    {
        self::requirePage('feed/blog', ['format' => 'atom', 'type' => 'user', 'username' => $username, 'pg' => $pg]);
    }

    #[Route('GET', '/atom/community/[{pg:\d+}/]', name: 'feed.atom.community')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('community_enabled', messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomCommunity(?int $pg = null): void
    {
        self::requirePage('feed/community', ['format' => 'atom', 'pg' => $pg]);
    }

    #[Route('GET', '/atom/community/topic/{topicId:\d+}/[{pg:\d+}/]', name: 'feed.atom.community.topic')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('community_enabled', messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomCommunityTopic(int $topicId, ?int $pg = null): void
    {
        self::requirePage('feed/community_topic', ['format' => 'atom', 'topicId' => $topicId, 'pg' => $pg]);
    }

    #[Route('GET', '/atom/community/{slug:(?!topic$)[a-z][a-z0-9-]*}/[{pg:\d+}/]', name: 'feed.atom.community.forum')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('community_enabled', messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomCommunityForum(string $slug, ?int $pg = null): void
    {
        self::requirePage('feed/community', ['format' => 'atom', 'slug' => $slug, 'pg' => $pg]);
    }

    #[Route('GET', '/atom/{parent}/[{child}/[{pg:\d+}/]]', name: 'feed.atom.browse')]
    #[FeatureFlag('rss_enabled')]
    #[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60)]
    public static function atomBrowse(string $parent, ?string $child = null, ?int $pg = null): void
    {
        self::requirePage('feed/feed', ['format' => 'atom'] + self::resolveBrowseAttrs($parent, $child, $pg));
    }

    #[Route('GET', '/opensearch.xml', name: 'feed.opensearch')]
    public static function openSearch(): void
    {
        self::requirePage('feed/opensearch');
    }
}
