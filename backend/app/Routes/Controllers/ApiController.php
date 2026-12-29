<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\FeatureFlag;
use JH\Routes\RateLimit;
use JH\Routes\RequireLogin;
use JH\Routes\RequirePermission;
use JH\Routes\Route;
use JH\Routes\VerifyAjaxCsrf;

final class ApiController extends BaseController
{
    #[Route('GET', '/editor/', name: 'api.editor')]
    public static function textEditor(): void
    {
        self::requirePage('response/editor');
    }

    #[Route('GET', '/image/{name}/[{type}/]', name: 'image.view')]
    public static function viewImage(?string $name = null, ?string $type = null): void
    {
        self::requirePage('response/image', ['name' => $name, 'type' => $type]);
    }

    #[Route('GET', '/comment/', name: 'comment.load')]
    public static function commentLoad(): void
    {
        self::requirePage('response/comment/load');
    }

    #[Route(['GET', 'POST'], '/comment/update/', name: 'comment.control')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true, postOnly: true)]
    public static function commentControl(): void
    {
        self::requirePage('response/comment/control');
    }

    #[Route('POST', '/vote/comment/', name: 'vote.comment')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[FeatureFlag('votes_enabled', ajax: true, messageKey: 'feature.votes.disabled')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function voteComment(): void
    {
        self::requirePage('response/vote/handle', ['target' => 'comment']);
    }

    #[Route('POST', '/vote/torrent/', name: 'vote.torrent')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RequirePermission('torrents.view', ajax: true)]
    #[FeatureFlag('torrents_enabled', ajax: true, messageKey: 'feature.torrents.disabled')]
    #[FeatureFlag('votes_enabled', ajax: true, messageKey: 'feature.votes.disabled')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function voteTorrent(): void
    {
        self::requirePage('response/vote/handle', ['target' => 'torrent']);
    }

    #[Route('POST', '/vote/forum/', name: 'vote.forum')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[FeatureFlag('community_enabled', ajax: true, messageKey: 'feature.community.disabled')]
    #[FeatureFlag('votes_enabled', ajax: true, messageKey: 'feature.votes.disabled')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function voteForum(): void
    {
        self::requirePage('response/vote/handle', ['target' => 'forum']);
    }

    #[Route('POST', '/language/', name: 'site.language')]
    public static function changeLanguage(): void
    {
        self::requirePage('response/language');
    }

    #[Route('POST', '/vote/wall/', name: 'vote.wall')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[FeatureFlag('votes_enabled', ajax: true, messageKey: 'feature.votes.disabled')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function voteWall(): void
    {
        self::requirePage('response/vote/handle', ['target' => 'wall']);
    }

    #[Route('POST', '/vote/faq/', name: 'vote.faq')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[FeatureFlag('votes_enabled', ajax: true, messageKey: 'feature.votes.disabled')]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function voteFaq(): void
    {
        self::requirePage('response/vote/handle', ['target' => 'faq']);
    }

    #[Route('POST', '/csp-report/', name: 'security.csp_report')]
    #[RateLimit(max: 30, window: 60, ajax: true)]
    public static function cspReport(): void
    {
        self::requirePage('response/csp_report');
    }

    // ---- Shoutbox AJAX endpoints ----

    #[Route('GET', '/shoutbox/messages/', name: 'shoutbox.messages')]
    #[RateLimit(max: 120, window: 60, scope: 'ip', ajax: true)]
    public static function shoutboxMessages(): void
    {
        self::requirePage('response/shoutbox', ['action' => 'messages']);
    }

    #[Route('POST', '/shoutbox/post/', name: 'shoutbox.post')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 20, window: 60, scope: 'user', ajax: true)]
    public static function shoutboxPost(): void
    {
        self::requirePage('response/shoutbox', ['action' => 'post']);
    }

    #[Route('POST', '/shoutbox/delete/', name: 'shoutbox.delete')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function shoutboxDelete(): void
    {
        self::requirePage('response/shoutbox', ['action' => 'delete']);
    }

    #[Route('POST', '/shoutbox/mute/', name: 'shoutbox.mute')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 20, window: 60, scope: 'user', ajax: true)]
    public static function shoutboxMute(): void
    {
        self::requirePage('response/shoutbox', ['action' => 'mute']);
    }

    #[Route('POST', '/shoutbox/unmute/', name: 'shoutbox.unmute')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 20, window: 60, scope: 'user', ajax: true)]
    public static function shoutboxUnmute(): void
    {
        self::requirePage('response/shoutbox', ['action' => 'unmute']);
    }

    #[Route('POST', '/shoutbox/purge/', name: 'shoutbox.purge')]
    #[RequireLogin(ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 5, window: 60, scope: 'user', ajax: true)]
    public static function shoutboxPurge(): void
    {
        self::requirePage('response/shoutbox', ['action' => 'purge']);
    }

    #[Route('GET', '/gallery/api/list/', name: 'gallery.api.list')]
    #[RequireLogin(ajax: true)]
    #[RequirePermission('gallery', ajax: true)]
    public static function galleryApiList(): void
    {
        self::requirePage('response/gallery', ['action' => 'list']);
    }

    #[Route('POST', '/gallery/api/upload/', name: 'gallery.api.upload')]
    #[RequireLogin(ajax: true)]
    #[RequirePermission('gallery', ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function galleryApiUpload(): void
    {
        self::requirePage('response/gallery', ['action' => 'upload']);
    }

    #[Route('POST', '/gallery/api/transform/', name: 'gallery.api.transform')]
    #[RequireLogin(ajax: true)]
    #[RequirePermission('gallery', ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 30, window: 60, scope: 'user', ajax: true)]
    public static function galleryApiTransform(): void
    {
        self::requirePage('response/gallery', ['action' => 'transform']);
    }

    #[Route('POST', '/gallery/api/avatar/', name: 'gallery.api.avatar')]
    #[RequireLogin(ajax: true)]
    #[RequirePermission('gallery', ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 15, window: 60, scope: 'user', ajax: true)]
    public static function galleryApiAvatar(): void
    {
        self::requirePage('response/gallery', ['action' => 'avatar']);
    }

    #[Route('POST', '/gallery/api/bulk/', name: 'gallery.api.bulk')]
    #[RequireLogin(ajax: true)]
    #[RequirePermission('gallery', ajax: true)]
    #[VerifyAjaxCsrf]
    #[RateLimit(max: 20, window: 60, scope: 'user', ajax: true)]
    public static function galleryApiBulk(): void
    {
        self::requirePage('response/gallery', ['action' => 'bulk']);
    }

    // ---- Read-Only Tokenized JSON API v1 ----

    #[Route('GET', '/api/', name: 'api.docs')]
    public static function apiDocs(): void
    {
        self::requirePage('other/api');
    }

    #[Route('GET', '/api/v1[/]', name: 'api.v1.index')]
    #[FeatureFlag('torrents_enabled', ajax: true, messageKey: 'feature.torrents.disabled')]
    #[FeatureFlag('search_enabled', ajax: true, messageKey: 'feature.search.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1Index(): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'search']);
    }

    #[Route('GET', '/api/v1/search[/]', name: 'api.v1.search')]
    #[FeatureFlag('torrents_enabled', ajax: true, messageKey: 'feature.torrents.disabled')]
    #[FeatureFlag('search_enabled', ajax: true, messageKey: 'feature.search.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1Search(): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'search']);
    }

    #[Route('GET', '/api/v1/torrents/{id:\d+}[/]', name: 'api.v1.torrent')]
    #[FeatureFlag('torrents_enabled', ajax: true, messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1Torrent(int $id): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'torrent', 'id' => $id]);
    }

    #[Route('GET', '/api/v1/bookmarks[/]', name: 'api.v1.bookmarks')]
    #[FeatureFlag('torrents_enabled', ajax: true, messageKey: 'feature.torrents.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1Bookmarks(): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'bookmarks']);
    }

    #[Route('GET', '/api/v1/blogs[/]', name: 'api.v1.blogs')]
    #[FeatureFlag('blog_enabled', ajax: true, messageKey: 'feature.blog.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1Blogs(): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'blogs']);
    }

    #[Route('GET', '/api/v1/blogs/{id:\d+}[/]', name: 'api.v1.blog')]
    #[FeatureFlag('blog_enabled', ajax: true, messageKey: 'feature.blog.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1Blog(int $id): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'blog', 'id' => $id]);
    }

    #[Route('GET', '/api/v1/community/forums[/]', name: 'api.v1.community.forums')]
    #[FeatureFlag('community_enabled', ajax: true, messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1CommunityForums(): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'community_forums']);
    }

    #[Route('GET', '/api/v1/community/topics[/]', name: 'api.v1.community.topics')]
    #[FeatureFlag('community_enabled', ajax: true, messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1CommunityTopics(): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'community_topics']);
    }

    #[Route('GET', '/api/v1/community/topics/{id:\d+}[/]', name: 'api.v1.community.topic')]
    #[FeatureFlag('community_enabled', ajax: true, messageKey: 'feature.community.disabled')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1CommunityTopic(int $id): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'community_topic', 'id' => $id]);
    }

    #[Route('GET', '/api/v1/faq[/]', name: 'api.v1.faq.list')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1FaqList(): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'faq_list']);
    }

    #[Route('GET', '/api/v1/faq/{id:\d+}[/]', name: 'api.v1.faq.show')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1FaqShow(int $id): void
    {
        self::requirePage('response/api/v1', ['endpoint' => 'faq_show', 'id' => $id]);
    }

    #[Route('GET', '/api/v1/openapi.json', name: 'api.v1.openapi')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function apiV1OpenApi(): void
    {
        self::requirePage('response/api/openapi');
    }

    #[Route('GET', '/events/stream[/]', name: 'events.stream')]
    public static function eventsStream(): void
    {
        self::requirePage('response/events/stream');
    }

    #[Route('POST', '/bbcode/preview[/]', name: 'bbcode.preview')]
    #[RateLimit(max: 40, window: 60, ajax: true)]
    public static function bbcodePreview(): void
    {
        self::requirePage('response/bbcode_preview');
    }

    #[Route('POST', '/gallery/quick-upload[/]', name: 'gallery.quick_upload')]
    #[RateLimit(max: 20, window: 60, ajax: true)]
    public static function galleryQuickUpload(): void
    {
        self::requirePage('response/gallery_quick_upload');
    }

    #[Route('GET', '/autocomplete/users[/]', name: 'autocomplete.users')]
    #[RateLimit(max: 60, window: 60, ajax: true)]
    public static function autocompleteUsers(): void
    {
        self::requirePage('response/autocomplete_users');
    }

    #[Route('GET', '/autocomplete/smilies[/]', name: 'autocomplete.smilies')]
    #[RateLimit(max: 30, window: 60, ajax: true)]
    public static function autocompleteSmilies(): void
    {
        self::requirePage('response/autocomplete_smilies');
    }
}
