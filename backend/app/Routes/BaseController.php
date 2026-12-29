<?php
declare(strict_types=1);

namespace JH\Routes;

use JH\Http;
use JH\Theme\View;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base class for domain controllers.
 * Supports both pure Response-returning actions and transitional page-script execution.
 */
abstract class BaseController
{
    /**
     * Executes a page script in backend/pages/{page}.php after setting optional Request attributes.
     * @param array<string,mixed> $attributes
     */
    protected static function requirePage(string $page, array $attributes = []): void
    {
        foreach ($attributes as $key => $value) {
            self::addData($key, $value);
        }
        $file = rtrim(Load::$root, '/\\') . '/' . $page . '.php';
        if (!is_file($file)) {
            Load::error(404);
        }
        require $file;
    }

    /** Renders a Latte template into a Symfony Response. */
    protected static function view(string $template, array $ctx = [], int $status = 200, array $headers = []): Response
    {
        return new Response(View::render($template, $ctx), $status, $headers);
    }

    /** Legacy immediate-send Latte helper. */
    protected static function render(string $template, array $ctx = []): never
    {
        Http::send(self::view($template, $ctx));
    }

    /** Builds a JSON Response. */
    protected static function json(mixed $data, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($data, $status, $headers);
    }

    /** Builds a Redirect Response. */
    protected static function redirect(string $url, int $status = 302): RedirectResponse
    {
        return new RedirectResponse($url, $status);
    }

    /** Stores a route parameter on Request attributes (replaces $_GET mutation). */
    protected static function addData(string $key, mixed $data): void
    {
        Http::request()->attributes->set($key, $data ?? '');
    }
}
