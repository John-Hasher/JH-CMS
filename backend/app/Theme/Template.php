<?php
declare(strict_types=1);
namespace JH\Theme;

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Http;
use JH\Init\Init;

/**
 * What is left of the old Template class now that layout, nav, header, footer
 * and frames live in Latte. Kept only for the legacy block files
 * (assets/blocks/*_block.php) and the footer script queue.
 */
class Template
{
    private const CACHEABLE_BLOCK_TTLS = [
        'usersonline'        => 30,
        'latestuploads'        => 120,
        'mostactivetorrents'   => 120,
        'categorytoptorrents'  => 180,
        'seedwanted'           => 120,
        'latestblogs'        => 180,
        'latestnews'         => 180,
        'news'               => 180,
        'searchtags'         => 120,
        'newestmember'       => 180,
        'disclaimer'         => 3600,
        'poweredby'          => 3600,
    ];

    private static array $footerFiles    = [];
    private static array $inlineSnippets = [];
    private static array $inlineStyles = [];

    /** Queue an external script file or an inline script snippet (printed by the layout) */
    public static function addFooterScript(string $script, bool $isInline = true): void
    {
        if ($isInline) {
            self::$inlineSnippets[] = $script;
        } else {
            self::$footerFiles[] = $script;
        }
    }

    public static function addStyle(string $style): void
    {
        self::$inlineStyles[] = $style;
    }

    public static function printCss(): void
    {
        if (self::$inlineStyles !== []) {
            echo implode("\n", self::$inlineStyles) . "\n";
        }
    }

    /** Prints queued external files ($inline = false) or inline snippets ($inline = true) */
    public static function printJsScript(bool $inline = true): void
    {
        if (!$inline) {
            $nonce = htmlspecialchars(Http::cspNonce(), ENT_QUOTES, 'UTF-8');
            foreach (array_unique(self::$footerFiles) as $file) {
                echo '<script src="' . htmlspecialchars($file, ENT_QUOTES, 'UTF-8') . "\" nonce=\"{$nonce}\"></script>\n";
            }
            return;
        }
        if (self::$inlineSnippets !== []) {
            echo implode("\n", self::$inlineSnippets) . "\n";
        }
    }

    /**
     * Includes every enabled block file for a position (right, middle, left).
     * Block files still get $config, $cache, $lang, $DB, $LANGUAGE and $THEME in scope.
     */
    public static function loadBlocks(string $type): void
    {
        $config   = Config::siteConfig();
        $cache    = Init::cache();
        $THEME    = Http::getSession('THEME');
        $lang     = \JH\Language::service();
        $DB       = new Dbexec();

        $blocks = $cache->get("blocks_v4_{$type}");
        if ($blocks === false) {                       // an empty array is a valid cached result
            $rows   = $DB->run('SELECT name, roles, collapsible, home_only FROM blocks WHERE position = ? AND enabled = 1 ORDER BY sort', [$type], 'ALL');
            $blocks = \is_array($rows) ? $rows : [];
            $cache->set("blocks_v4_{$type}", $blocks, 900);
        }

        $user    = Http::getSession('CURUSER');
        $roleId  = (int) (\is_array($user) ? ($user['class'] ?? 0) : 0);   // 0 = guest
        $locale  = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) Http::getSession('locale', 'en')) ?: 'en';
        $themeId = (string) ($THEME ?: ($config['default_theme'] ?? '1'));
        $dir = Config::folder() . '/assets/blocks/';
        $path = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
        $isHome = $path === '' || strtolower($path) === 'home';
        foreach ($blocks as $block) {
            if (!empty($block['home_only']) && !$isHome) {
                continue;
            }
            $roles = trim((string) ($block['roles'] ?? ''));
            if ($roles !== '' && !\in_array((string) $roleId, explode(',', $roles), true)) {
                continue;
            }
            $blockName = basename((string) $block['name']);   // basename() blocks path traversal
            $file = $dir . $blockName . '_block.php';
            if (is_file($file)) {
                $collapsibleFlag = (int) ($block['collapsible'] ?? 1) === 1 ? 1 : 0;
                $ttl = self::CACHEABLE_BLOCK_TTLS[$blockName] ?? 0;
                $blockCacheKey = $ttl > 0 ? "block_html_v2_{$blockName}_{$locale}_{$themeId}_{$collapsibleFlag}" : null;
                if ($blockCacheKey !== null) {
                    $cachedHtml = $cache->get($blockCacheKey);
                    if (\is_string($cachedHtml)) {
                        echo $cachedHtml;
                        continue;
                    }
                }
                self::$collapsible = $collapsibleFlag === 1;
                $level = ob_get_level();
                ob_start();
                try {
                    include $file;
                    $html = (string) ob_get_clean();
                    if ($blockCacheKey !== null && $html !== '') {
                        $cache->set($blockCacheKey, $html, $ttl);
                    }
                    echo $html;
                } catch (\Throwable $e) {
                    while (ob_get_level() > $level) {
                        ob_end_clean();
                    }
                    (new \JH\Log())->error('php', 'Block failed to render', [
                        'block' => (string) $block['name'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
        self::$collapsible = true;
    }

    private static bool $collapsible = true;

    /**
     * Still used by block files. Remove once they are converted to Latte
     * (use partials/block.latte with {embed} instead).
     */
    public static function beginBlock(string $caption = '-'): void
    {
        $caption = htmlspecialchars($caption, ENT_QUOTES);
        $id      = 'b_' . hash('xxh3', $caption);
        if (!self::$collapsible) {
            print("<div class=\"card bg-body fg-body border mb-3 shadow-sm\">\n"
                . "    <div class=\"card-header bg-1 border-bottom py-2\"><h6 class=\"mb-0 fw-semibold fg-body\">{$caption}</h6></div>\n"
                . "    <div id=\"info{$id}\">\n"
                . "        <div class=\"card-body\">\n");
            return;
        }
        print("<div class=\"card bg-body fg-body border mb-3 shadow-sm\">\n"
            . "    <div class=\"card-header bg-1 border-bottom d-flex justify-content-between align-items-center py-2\">\n"
            . "        <h6 class=\"mb-0\">\n"
            . "            <a class=\"text-decoration-none fg-body fw-semibold\" href=\"#info{$id}\" data-bs-toggle=\"collapse\" aria-expanded=\"true\" aria-controls=\"info{$id}\">\n"
            . "                <i class=\"bi bi-chevron-down small me-1\"></i> {$caption}\n"
            . "            </a>\n"
            . "        </h6>\n"
            . "    </div>\n"
            . "    <div class=\"collapse show\" id=\"info{$id}\">\n"
            . "        <div class=\"card-body\">\n");
    }

    public static function endBlock(): void
    {
        print("</div>\n</div>\n</div>\n");
    }
}
