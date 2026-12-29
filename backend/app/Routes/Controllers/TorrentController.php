<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\FeatureFlag;
use JH\Routes\RateLimit;
use JH\Routes\RequireLogin;
use JH\Routes\Route;
use JH\Routes\VerifyAjaxCsrf;

#[FeatureFlag('torrents_enabled', messageKey: 'feature.torrents.disabled')]
final class TorrentController extends BaseController
{
    #[Route(['GET', 'POST'], '/{title}-t{id:\d+}.html', name: 'torrent.view')]
    public static function torrentView(string $title, int $id): void
    {
        self::requirePage('torrent/details', ['id' => $id, 'title' => $title]);
    }

    #[Route(['GET', 'POST'], '/add/', group: '/torrent', name: 'torrent.upload')]
    #[RateLimit(max: 15, window: 60, scope: 'user', postOnly: true)]
    public static function torrentUpload(): void
    {
        self::requirePage('torrent/insert');
    }

    #[Route(['GET', 'POST'], '/edit/{id:\d+}/', group: '/torrent', name: 'torrent.edit')]
    #[RateLimit(max: 30, window: 60, scope: 'user', postOnly: true)]
    public static function torrentEdit(int $id): void
    {
        self::requirePage('torrent/torrents-edit', ['id' => $id]);
    }

    #[Route('GET', '/download/t{id:\d+}/', group: '/torrent', name: 'torrent.download')]
    #[FeatureFlag('torrent_downloads_enabled', messageKey: 'feature.torrent_downloads.disabled')]
    public static function torrentDownload(int $id): void
    {
        self::requirePage('torrent/export', ['id' => $id]);
    }

    #[Route('POST', '/bookmark/', group: '/torrent', name: 'torrent.bookmark')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 60, window: 60, scope: 'user', ajax: true)]
    public static function torrentBookmark(): void
    {
        self::requirePage('response/torrent/bookmark');
    }

    #[Route('GET', '/bookmarks/[{pg:\d+}/]', name: 'torrent.bookmarks')]
    #[RequireLogin]
    public static function bookmarks(?int $pg = null): void
    {
        self::requirePage('torrent/bookmarks', ['pg' => $pg ?? 1]);
    }

    #[Route('GET', '/saved-searches/', name: 'search.saved')]
    #[RequireLogin]
    public static function savedSearches(): void
    {
        self::requirePage('search/saved');
    }

    #[Route('POST', '/saved-searches/save/', name: 'search.saved.create')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[FeatureFlag('search_enabled', ajax: true, messageKey: 'feature.search.disabled')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function savedSearchSave(): void
    {
        self::requirePage('response/search/saved', ['action' => 'save']);
    }

    #[Route('POST', '/saved-searches/{id:\d+}/delete/', name: 'search.saved.delete')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function savedSearchDelete(int $id): void
    {
        self::requirePage('response/search/saved', ['action' => 'delete', 'id' => $id]);
    }

    #[Route('GET', '/browse/', name: 'torrent.browse_categories')]
    public static function browseCategories(): void
    {
        self::requirePage('torrent/categories');
    }

    #[Route('GET', '/category/{parent}/[{child}/[{pg:\d+}/]]', name: 'category.browse')]
    public static function browse(?string $parent = null, ?string $child = null, ?int $pg = null): void
    {
        $attrs = ['pcat' => $parent];
        if (is_numeric($child)) {
            $attrs['pg'] = (int) $child;
        } else {
            $attrs['scat'] = $child;
            $attrs['pg']   = $pg;
        }
        self::requirePage('torrent/browse', $attrs);
    }

    #[Route('POST', '/refreshpeers/', name: 'torrent.refresh_peers')]
    #[RateLimit(max: 10, window: 60, scope: 'user', ajax: true)]
    public static function refreshPeers(): void
    {
        self::requirePage('response/torrent/RefreshPeer');
    }

    #[Route('GET', '/widget/torrent/{id:\d+}.png', name: 'torrent.widget')]
    #[RateLimit(max: 60, window: 60, scope: 'ip')]
    public static function torrentWidget(?int $tid = null): void
    {
        self::requirePage('response/torrent/widget', ['tid' => $tid]);
    }

    #[Route('POST', '/fetch-media/', group: '/torrent', name: 'torrent.fetch_media')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 20, window: 60, scope: 'user', ajax: true)]
    public static function fetchMedia(): void
    {
        self::requirePage('response/torrent/fetch_media');
    }

    // ---- Requests & Voting Board ----

    #[Route(['GET', 'POST'], '/requests/', name: 'requests.index')]
    #[RateLimit(max: 30, window: 60, scope: 'user', postOnly: true)]
    public static function requestsIndex(): void
    {
        self::requirePage('requests/index');
    }

    #[Route('GET', '/requests/{id:\d+}/', name: 'requests.show')]
    public static function requestsShow(int $id): void
    {
        self::requirePage('requests/show', ['id' => $id, 'action' => 'view']);
    }

    #[Route('POST', '/requests/{id:\d+}/vote/', name: 'requests.vote')]
    #[RateLimit(max: 30, window: 60, scope: 'user')]
    public static function requestsVote(int $id): void
    {
        self::requirePage('requests/show', ['id' => $id, 'action' => 'vote']);
    }

    #[Route('POST', '/requests/{id:\d+}/fill/', name: 'requests.fill')]
    #[RateLimit(max: 20, window: 60, scope: 'user')]
    public static function requestsFill(int $id): void
    {
        self::requirePage('requests/show', ['id' => $id, 'action' => 'fill']);
    }

    #[Route('POST', '/requests/{id:\d+}/delete/', name: 'requests.delete')]
    public static function requestsDelete(int $id): void
    {
        self::requirePage('requests/show', ['id' => $id, 'action' => 'delete']);
    }

    // ---- Curated Collections / Playlists ----

    #[Route(['GET', 'POST'], '/collections/', name: 'collections.index')]
    public static function collectionsIndex(): void
    {
        self::requirePage('collections/index');
    }

    #[Route('POST', '/collections/{id:\d+}/add/', name: 'collections.add')]
    public static function collectionsAdd(int $id): void
    {
        self::requirePage('collections/show', ['id' => $id, 'action' => 'add']);
    }

    #[Route('POST', '/collections/{id:\d+}/remove/', name: 'collections.remove')]
    public static function collectionsRemove(int $id): void
    {
        self::requirePage('collections/show', ['id' => $id, 'action' => 'remove']);
    }

    #[Route('POST', '/collections/{id:\d+}/delete/', name: 'collections.delete')]
    public static function collectionsDelete(int $id): void
    {
        self::requirePage('collections/show', ['id' => $id, 'action' => 'delete']);
    }

    #[Route('GET', '/collections/{slug}/', name: 'collections.show')]
    public static function collectionsShow(string $slug): void
    {
        self::requirePage('collections/show', ['slug' => $slug, 'action' => 'view']);
    }
}
