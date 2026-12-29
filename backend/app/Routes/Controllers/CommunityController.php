<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\FeatureFlag;
use JH\Routes\Route;
use Symfony\Component\HttpFoundation\RedirectResponse;

#[FeatureFlag('community_enabled', messageKey: 'feature.community.disabled')]
final class CommunityController extends BaseController
{
    #[Route('GET', '/community/', name: 'community.home')]
    public static function community(): void
    {
        self::requirePage('community/home');
    }

    #[Route('GET', '/community/{page:\d+}/', name: 'community.page')]
    public static function communityPage(int $page): void
    {
        self::requirePage('community/home', ['communityPage' => $page]);
    }

    #[Route(['GET', 'POST'], '/community/{slug:(?!topic/)[a-z][a-z0-9-]*}/[{page:\d+}/]', name: 'community.forum')]
    public static function communityForum(string $slug, ?int $page = null): void
    {
        $attrs = ['forumSlug' => $slug];
        if ($page !== null) {
            $attrs['forumPage'] = $page;
        }
        self::requirePage('community/forum', $attrs);
    }

    #[Route(['GET', 'POST'], '/community/forum/{slug:[a-z0-9-]+}/', name: 'community.forum.legacy')]
    public static function legacyCommunityForum(string $slug): ?RedirectResponse
    {
        if (ctype_digit($slug)) {
            self::requirePage('community/forum', ['forumSlug' => $slug]);
            return null;
        }
        return self::redirect('/community/' . $slug . '/', 301);
    }

    #[Route(['GET', 'POST'], '/community/topic/{slug:[a-z0-9-]+}-{topicId:\d+}/[{page:\d+}/]', name: 'community.topic')]
    public static function communityTopic(string $slug, int $topicId, ?int $page = null): void
    {
        $attrs = [
            'topicId'     => $topicId,
            'topicSlugId' => $slug . '-' . $topicId,
        ];
        if ($page !== null) {
            $attrs['topicPage'] = $page;
        }
        self::requirePage('community/topic', $attrs);
    }

    #[Route(['GET', 'POST'], '/community/topic/{slug:[a-z0-9-]+}-{topicId:\d+}/edit/', name: 'community.topic.edit')]
    public static function communityTopicEdit(string $slug, int $topicId): void
    {
        self::requirePage('community/topic-edit', [
            'topicId'     => $topicId,
            'topicSlugId' => $slug . '-' . $topicId,
        ]);
    }

    #[Route('POST', '/community/topic/{slug:[a-z0-9-]+}-{topicId:\d+}/delete/', name: 'community.topic.delete')]
    public static function communityTopicDelete(string $slug, int $topicId): void
    {
        self::requirePage('community/topic-delete', [
            'topicId'     => $topicId,
            'topicSlugId' => $slug . '-' . $topicId,
        ]);
    }

    #[Route(['GET', 'POST'], '/community/post/{postId:\d+}/edit/', name: 'community.post.edit')]
    public static function communityPostEdit(int $postId): void
    {
        if ($postId <= 0) {
            \JH\Routes\Load::error(404);
        }
        self::requirePage('community/post-edit', ['postId' => $postId]);
    }

    #[Route(['GET', 'POST'], '/community/topic/{id:\d+}/', name: 'community.topic.legacy')]
    public static function legacyCommunityTopic(int $id): void
    {
        self::requirePage('community/topic', ['topicId' => $id, 'legacyTopicUrl' => true]);
    }

    #[Route('GET', '/polls/', name: 'polls')]
    public static function polls(): void
    {
        self::requirePage('polls/index');
    }

    #[Route(['GET', 'POST'], '/polls/create/', name: 'polls.create')]
    public static function pollCreate(): void
    {
        self::requirePage('polls/create');
    }

    #[Route(['GET', 'POST'], '/polls/{id:\d+}/', name: 'polls.view')]
    public static function pollView(int $id): void
    {
        self::requirePage('polls/view', ['pollId' => $id]);
    }
}
