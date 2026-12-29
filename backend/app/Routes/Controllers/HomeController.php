<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\FeatureFlag;
use JH\Routes\RateLimit;
use JH\Routes\Route;

final class HomeController extends BaseController
{
    #[Route(['GET', 'POST'], '/home/', name: 'home')]
    public static function home(): void
    {
        self::requirePage('home/home');
    }

    #[Route(['GET', 'POST'], '/[index.php]', name: 'search.home')]
    public static function newHome(): void
    {
        self::requirePage('home/search');
    }

    #[Route(['GET', 'POST'], '/search/[{q}/[{id:\d+}/]]', name: 'search')]
    #[FeatureFlag('search_enabled', messageKey: 'feature.search.disabled')]
    #[RateLimit(max: 45, window: 60)]
    public static function search(?string $q = null, ?int $id = null): void
    {
        self::requirePage('search/search', ['q' => $q, 'pg' => $id]);
    }

    #[Route('GET', '/fetch/suggest/{term}/', name: 'search.suggest')]
    #[FeatureFlag('search_enabled', ajax: true, messageKey: 'feature.search.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function searchSuggest(?string $term = null): void
    {
        self::requirePage('response/search/suggest', ['term' => $term]);
    }

    #[Route('GET', '/attachment/{id:\d+}/', name: 'attachment.download')]
    #[RateLimit(max: 60, window: 60)]
    public static function attachmentDownload(int $id): void
    {
        self::requirePage('response/attachment', ['id' => $id]);
    }

    #[Route('GET', '/widget/blog/{id:\d+}.png', name: 'widget.blog')]
    #[RateLimit(max: 60, window: 60, scope: 'ip')]
    public static function widgetBlog(int $id): void
    {
        self::requirePage('response/content_widget', ['type' => 'blog', 'id' => $id]);
    }

    #[Route('GET', '/widget/faq/{id:\d+}.png', name: 'widget.faq')]
    #[RateLimit(max: 60, window: 60, scope: 'ip')]
    public static function widgetFaq(int $id): void
    {
        self::requirePage('response/content_widget', ['type' => 'faq', 'id' => $id]);
    }

    #[Route('GET', '/widget/topic/{id:\d+}.png', name: 'widget.topic')]
    #[RateLimit(max: 60, window: 60, scope: 'ip')]
    public static function widgetTopic(int $id): void
    {
        self::requirePage('response/content_widget', ['type' => 'topic', 'id' => $id]);
    }

    #[Route('GET', '/achievements/', name: 'achievements')]
    public static function achievementsList(): void
    {
        self::requirePage('other/achievements');
    }

    #[Route(['GET', 'POST'], '/gallery/', name: 'gallery')]
    public static function gallery(): void
    {
        self::requirePage('image/gallery');
    }

    #[Route('GET', '/gallery/album/{slug:[a-z0-9-]+}/', name: 'gallery.album')]
    public static function galleryAlbum(string $slug): void
    {
        self::requirePage('image/album', ['slug' => $slug]);
    }

    #[Route('GET', '/rules/', name: 'rules')]
    public static function rules(): void
    {
        self::requirePage('other/guidepage', ['guide' => 'rules']);
    }

    #[Route('GET', '/tos/', name: 'tos')]
    public static function tos(): void
    {
        self::requirePage('other/textpage', ['slug' => 'tos']);
    }

    #[Route('GET', '/privacy/', name: 'privacy')]
    public static function privacy(): void
    {
        self::requirePage('other/textpage', ['slug' => 'privacy']);
    }

    #[Route('GET', '/about/', name: 'about')]
    public static function about(): void
    {
        self::requirePage('other/textpage', ['slug' => 'about']);
    }

    #[Route('GET', '/contact/', name: 'contact')]
    public static function contact(): void
    {
        self::requirePage('other/textpage', ['slug' => 'contact']);
    }

    #[Route('GET', '/staff/', name: 'staff.team')]
    public static function staffTeam(): void
    {
        self::requirePage('other/staff');
    }

    #[Route('GET', '/faq/', name: 'faq')]
    public static function faq(): void
    {
        self::requirePage('other/faq');
    }

    #[Route('GET', '/faq/show/{id:\d+}[/]', name: 'faq.show')]
    public static function faqShow(int $id): void
    {
        self::requirePage('other/faq_show', ['id' => $id]);
    }

    #[Route('GET', '/faq/search/', name: 'faq.search')]
    #[RateLimit(max: 45, window: 60, ajax: true)]
    public static function faqSearch(): void
    {
        self::requirePage('other/faq_search');
    }
}
