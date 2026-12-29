<?php
declare(strict_types=1);

namespace JH\Routes\Controllers;

use JH\Routes\BaseController;
use JH\Routes\FeatureFlag;
use JH\Routes\Route;
use JH\Routes\RouteGroup;

#[RouteGroup('/blog', namePrefix: 'blog.')]
#[FeatureFlag('blog_enabled', messageKey: 'feature.blog.disabled')]
final class BlogController extends BaseController
{
    #[Route('GET', '/', name: 'home')]
    public static function blogHome(): void
    {
        self::requirePage('blog/home');
    }

    #[Route('GET', '/{title}-b{id:\d+}.html', name: 'view')]
    public static function blogView(string $title, int $id): void
    {
        self::requirePage('blog/view', ['pid' => $id]);
    }

    #[Route(['GET', 'POST'], '/create/', name: 'create')]
    public static function blogCreate(): void
    {
        self::requirePage('blog/create');
    }

    #[Route(['GET', 'POST'], '/edit/b{id:\d+}/', name: 'edit')]
    public static function blogEdit(int $id): void
    {
        self::requirePage('blog/modify', ['pid' => $id]);
    }
}
