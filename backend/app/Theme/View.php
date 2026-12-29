<?php
declare(strict_types=1);
namespace JH\Theme;

use Latte\Engine;
use Latte\Loaders\FileLoader;

final class View
{
    public static string $templates = '';
    public static bool $debug = false;
    private static ?Engine $engine = null;
    private static string $engineKey = '';
    private static ?Engine $fragmentEngine = null;
    private static string $fragmentKey = '';

    private static function buildEngine(bool $withLayout): Engine
    {
        $latte = new Engine();
        $latte->setCacheDirectory(\JH\Common\Config::folder() . '/cache/latte');
        $latte->setAutoRefresh(self::$debug);
        $latte->setLoader(new FileLoader(self::$templates));
        (new Functions())->register($latte);
        if ($withLayout) {
            (new Layout(['offline.latte']))->register($latte);
        }
        return $latte;
    }

    public static function render(string $template, array $params = []): string
    {
        $globals = new Globals();
        $key = self::$templates . '|' . (self::$debug ? '1' : '0');
        if (self::$engine === null || self::$engineKey !== $key) {
            self::$engine = self::buildEngine(true);
            self::$engineKey = $key;
        }
        return self::$engine->renderToString($template, $params + $globals->get());
    }

    /**
     * Render a partial Latte fragment without master layout inheritance (for AJAX/HTMX-style swaps).
     */
    public static function renderFragment(string $template, array $params = []): string
    {
        $globals = new Globals();
        $key = self::$templates . '|' . (self::$debug ? '1' : '0');
        if (self::$fragmentEngine === null || self::$fragmentKey !== $key) {
            self::$fragmentEngine = self::buildEngine(false);
            self::$fragmentKey = $key;
        }
        return self::$fragmentEngine->renderToString($template, $params + $globals->get());
    }
}
