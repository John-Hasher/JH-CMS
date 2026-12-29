<?php
declare(strict_types=1);
namespace JH\Page;

use Highlight\Highlighter;
use JH\Gallery;
use JH\Misc\Smilies;
use JH\User\User;
use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Misc\Misc;
use JH\Language;
use League\CommonMark\GithubFlavoredMarkdownConverter;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

class ViewFormat
{
    // ENT_SUBSTITUTE: invalid UTF-8 becomes U+FFFD instead of the whole string becoming "".
    private const ESC_FLAGS = ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5;

    // Max [user=]/[blog=]/[torrent=]/[topic=] lookups per call.
    private const MAX_TAGS = 35;

    // Runs on ALREADY-ESCAPED text. Stops at entities that came from " ' < >.
    private const URL_RE = '~\b((?:https?|ftps?|irc)://(?:(?!&(?:quot|lt|gt|apos|#0?39);)[^\s<>\[\]])++)~iu';

    private const SIZES = [1 => 'x-small', 2 => 'small', 3 => 'medium', 4 => 'large', 5 => 'x-large', 6 => 'xx-large', 7 => 'xxx-large'];

    /** Per-request memo so repeated [user=x] / [blog=1] tags cost one lookup (reset it if you run a long-lived worker). */
    private static array $memo = [];
    private static ?string $censorRe = null;
    private static array $censorMap = [];
    private static ?GithubFlavoredMarkdownConverter $mdConverter = null;
    private static ?HtmlSanitizer $htmlSanitizer = null;
    private static ?Highlighter $highlighter = null;

    /* ------------------------------------------------------------------ */
    /*  Small helpers                                                      */
    /* ------------------------------------------------------------------ */

    private static function e(string $s): string
    {
        return htmlspecialchars($s, self::ESC_FLAGS, 'UTF-8');
    }

    private static function link(string $escapedUrl, string $innerHtml): string
    {
        return '<a href="' . $escapedUrl . '" class="bb-link" style="text-decoration:underline" target="_blank" rel="nofollow ugc noopener noreferrer">' . $innerHtml . '</a>';
    }

    /** Raw-text clean-up, runs BEFORE escaping. */
    private static function normalize(string $s): string
    {
        $s = mb_scrub(trim($s), 'UTF-8');
        $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $s) ?? $s;   // control chars (also blocks forged \x1A placeholders)
        $s = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $s);
        // Remove only what enables spoofing / hidden text: soft hyphen, zero-width space, word joiner, BOM,
        // bidi overrides + isolates. ZWNJ/ZWJ/LRM/RLM are kept: Persian, Urdu and Arabic text needs them.
        return preg_replace('/[\x{00AD}\x{200B}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{FEFF}]/u', '', $s) ?? $s;
    }

    public static function blankLines(string $s, int $max = 2): string
    {
        $s = str_replace(["\r\n", "\r"], "\n", $s);
        // [ \t]* so lines containing only spaces count as blank too
        return preg_replace('/(?:[ \t]*\n){' . ($max + 1) . ',}/', str_repeat("\n", $max), $s) ?? $s;
    }

    public static function stripEmotes(string $text): string
    {
        // Regional indicators, all pictograph blocks (incl. 1F900-1FAFF), misc symbols, dingbats, variation selector
        return preg_replace('/[\x{1F1E6}-\x{1F1FF}\x{1F300}-\x{1FAFF}\x{2600}-\x{27BF}\x{FE0F}]/u', '', $text) ?? $text;
    }

    /* ------------------------------------------------------------------ */
    /*  Public entry points                                                */
    /* ------------------------------------------------------------------ */

    public static function formatMessage(string $s): string
    {
        $t = self::normalize($s);
        $t = self::blankLines($t);
        $t = self::e($t);
        $t = nl2br($t);
        $t = str_replace('  ', ' &nbsp;', $t);
        $t = self::formatURL($t);
        $t = (new Gallery(true))->parseShortcodes($t);
        $t = preg_replace_callback('~\[user=([^\]\r\n<]{1,128})\]~iu', self::userCode(...), $t, self::MAX_TAGS) ?? $t;
        $t = preg_replace_callback('~\[(?<type>blog|torrent|thread|topic|faq)[:=](?<id>[0-9]+)\]~i', self::postCode(...), $t, self::MAX_TAGS) ?? $t;

        return Smilies::replaceInHtml($t);
    }

    public static function formatContentCached(string $s, string $scope = 'bb', int $ttl = 600): string
    {
        if ($s === '') {
            return '';
        }
        // [quote=ID] checks per-viewer forum read permissions, so never cache across users.
        if (stripos($s, '[quote=') !== false) {
            return self::formatContent($s);
        }
        try {
            $cache = \JH\Init\Init::cache();
            $key = 'bb_html_v1_' . $scope . '_' . hash('xxh3', $s) . '_c' . self::censorVersion();
            $cached = $cache->get($key);
            if (\is_string($cached)) {
                return $cached;
            }
            $html = self::formatContent($s);
            $cache->set($key, $html, max(30, $ttl));
            return $html;
        } catch (\Throwable) {
            return self::formatContent($s);
        }
    }

    private static function censorVersion(): int
    {
        try {
            $ver = \JH\Init\Init::cache()->get('bb_censor_ver');
            return (\is_int($ver) && $ver > 0) ? $ver : 1;
        } catch (\Throwable) {
            return 1;
        }
    }

    public static function formatContent(string $s): string
    {
        // 1. raw text: clean, strip emoji, censor, collapse blank lines
        $s = self::normalize($s);
        $s = self::stripEmotes($s);
        $s = self::censor($s);
        $s = self::blankLines($s);
        $s = preg_replace('~\[poll[:=][0-9]{1,10}\]~i', '', $s) ?? $s;

        // 2. escape once; everything below only ever adds markup we generate ourselves
        $s = self::e($s);

        // [md] and [code] blocks are lifted out first so nothing inside them is mangled by nl2br, BBCode or smilies
        $code = [];
        $s = self::extractMarkdown($s, $code);
        $s = self::extractCode($s, $code);

        // 3. BBCode, then line breaks
        $s = self::bbcode($s);
        $s = nl2br($s);
        $s = str_replace('  ', ' &nbsp;', $s);

        // 4. site tags (limited count: each one may hit the DB)
        $s = preg_replace_callback('~\[user=([^\]\r\n<]{1,128})\]~iu', self::userCode(...), $s, self::MAX_TAGS) ?? $s;
        $s = preg_replace_callback('~\[(?<type>blog|torrent|thread|topic|faq)[:=](?<id>[0-9]+)\]~i', self::postCode(...), $s, self::MAX_TAGS) ?? $s;
        // [quote=ID] left over after the paired [quote]…[/quote] pass is a reference to a community post
        $s = preg_replace_callback('~\[quote=([0-9]{1,10})\]~i', fn(array $m): string => self::quoteRef((int) $m[1]), $s, self::MAX_TAGS) ?? $s;
        $s = (new Gallery(true))->parseShortcodes($s);

        // 5. auto-link bare URLs (text nodes only, so BBCode links/images are never touched), then smilies
        $s = self::formatURL($s);
        $s = Smilies::replaceInHtml($s);
        return self::restoreCode($s, $code);
    }

    public static function formatMarkdown(string $markdown): string
    {
        $markdown = trim($markdown);
        if ($markdown === '') {
            return '';
        }

        self::$mdConverter ??= new GithubFlavoredMarkdownConverter([
            'html_input'         => 'strip',
            'allow_unsafe_links' => false,
            'max_nesting_level'  => 20,
        ]);

        self::$htmlSanitizer ??= new HtmlSanitizer(
            (new HtmlSanitizerConfig())
                ->allowSafeElements()
                ->allowLinkSchemes(['http', 'https', 'mailto'])
                ->allowMediaSchemes(['http', 'https'])
                ->forceAttribute('a', 'rel', 'nofollow ugc noopener noreferrer')
                ->forceAttribute('a', 'target', '_blank')
                ->withMaxInputLength(100_000)
        );

        try {
            $rawHtml = self::$mdConverter->convert($markdown)->getContent();
            $safeHtml = self::$htmlSanitizer->sanitize($rawHtml);
            // Apply server-side syntax highlighting to any fenced code blocks produced by CommonMark
            $safeHtml = preg_replace_callback(
                '~<pre><code(?:\s+class="language-([A-Za-z0-9_+-]+)")?>([\s\S]*?)</code></pre>~',
                static function (array $m): string {
                    $lang = $m[1] ?? '';
                    $rawCode = html_entity_decode($m[2], self::ESC_FLAGS, 'UTF-8');
                    return self::renderHighlightedCode($rawCode, $lang);
                },
                $safeHtml
            ) ?? $safeHtml;

            return '<div class="markdown-body">' . $safeHtml . '</div>';
        } catch (\Throwable) {
            return '<div class="markdown-body"><pre>' . self::e($markdown) . '</pre></div>';
        }
    }

    private static function extractMarkdown(string $s, array &$blocks): string
    {
        return self::paired($s, 'md', function (array $m) use (&$blocks): string {
            $rawMd = html_entity_decode($m[1], self::ESC_FLAGS, 'UTF-8');
            $blocks[] = self::formatMarkdown($rawMd);
            return "\x1A" . (count($blocks) - 1) . "\x1A";
        }, '', '\s*');
    }

    private static function renderHighlightedCode(string $rawCode, string $lang = ''): string
    {
        $rawCode = trim($rawCode, "\r\n");
        $lang = strtolower(trim($lang));
        try {
            self::$highlighter ??= new Highlighter();
            $res = null;
            if ($lang !== '') {
                try {
                    $res = self::$highlighter->highlight($lang, $rawCode);
                } catch (\Throwable) {
                    $res = null;
                }
            }
            if ($res === null) {
                $res = self::$highlighter->highlightAuto($rawCode);
            }
            $detected = self::e((string) ($res->language ?? $lang));
            return '<pre class="hljs-pre bg-black fg-white border border-secondary rounded-4 p-3 overflow-x-auto"><code class="hljs' . ($detected !== '' ? ' language-' . $detected : '') . '">' . $res->value . '</code></pre>';
        } catch (\Throwable) {
            return '<pre class="hljs-pre bg-black fg-white border border-secondary rounded-4 p-3 overflow-x-auto"><code>' . self::e($rawCode) . '</code></pre>';
        }
    }

    private static function extractCode(string $s, array &$blocks): string
    {
        $s = self::paired($s, 'code', function (array $m) use (&$blocks): string {
            $lang = isset($m[2]) ? (string) $m[1] : '';
            $escapedBody = $m[2] ?? $m[1];
            $rawCode = html_entity_decode($escapedBody, self::ESC_FLAGS, 'UTF-8');
            $blocks[] = self::renderHighlightedCode($rawCode, $lang);
            return "\x1A" . (count($blocks) - 1) . "\x1A";
        }, '[A-Za-z0-9_+-]{1,24}', '\s*', true);

        // Also support standard fenced triple-backtick blocks ```lang ... ```
        return preg_replace_callback(
            '~(?:^|\n)```([A-Za-z0-9_+-]{1,24})?\s*\n([\s\S]*?)\n```[ \t]*(?=\n|$)~',
            static function (array $m) use (&$blocks): string {
                $lang = $m[1] ?? '';
                $rawCode = html_entity_decode($m[2], self::ESC_FLAGS, 'UTF-8');
                $blocks[] = self::renderHighlightedCode($rawCode, $lang);
                return "\n\x1A" . (count($blocks) - 1) . "\x1A";
            },
            $s
        ) ?? $s;
    }

    private static function restoreCode(string $s, array $blocks): string
    {
        if (!$blocks) {
            return $s;
        }
        return preg_replace_callback('~\x1A(\d+)\x1A~', fn(array $m) => $blocks[(int) $m[1]] ?? '', $s) ?? $s;
    }

    /* ------------------------------------------------------------------ */
    /*  URLs                                                               */
    /* ------------------------------------------------------------------ */

    /** Input must already be HTML-escaped. Skips tags and existing <a>…</a>. */
    public static function formatURL(string $s): string
    {
        $parts = preg_split('~(<a\b[^>]*>.*?</a>|<[^>]*>)~is', $s, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $s;
        }
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0 && $part !== '') {   // even index = text, odd = tag/link
                $parts[$i] = preg_replace_callback(self::URL_RE, self::autolink(...), $part) ?? $part;
            }
        }
        return implode('', $parts);
    }

    private static function autolink(array $m): string
    {
        $url  = $m[1];
        $tail = '';
        // Peel trailing punctuation, and a ")" only when it is unbalanced (keeps Wikipedia-style URLs intact)
        while (true) {
            if (preg_match('/(?:&amp;|[.,;:!?])$/', $url, $t)) {
                $url  = substr($url, 0, -strlen($t[0]));
                $tail = $t[0] . $tail;
            } elseif (str_ends_with($url, ')') && substr_count($url, ')') > substr_count($url, '(')) {
                $url  = substr($url, 0, -1);
                $tail = ')' . $tail;
            } else {
                break;
            }
        }
        if (!preg_match('~^[a-z]+://[^/\s]+~i', $url)) {
            return $m[0];
        }
        // $url is already escaped: do NOT escape again (that turned "&amp;" into "&amp;amp;")
        return self::link($url, $url) . $tail;
    }

    /* ------------------------------------------------------------------ */
    /*  BBCode                                                             */
    /* ------------------------------------------------------------------ */

    /**
     * Replaces [tag]…[/tag] (or [tag=arg]…) innermost-first, so nesting works and an
     * unclosed tag never makes the regex rescan the rest of the post (no quadratic blow-up).
     * Callback gets: [1]=content, or [1]=arg and [2]=content when $arg is given.
     */
    private static function paired(string $s, string $tag, callable $cb, string $arg = '', string $after = '', bool $optionalArg = false): string
    {
        $t   = preg_quote($tag, '~');
        $a   = $arg === '' ? '' : ($optionalArg ? '(?:=(' . $arg . '))?' : '=(' . $arg . ')');
        $re = '~\[' . $t . $a . '\]'
            . '((?:(?!\[/?' . $t . '(?:=[^\]]*)?\])[\s\S])*+)'
            . '\[/' . $t . '\]' . $after . '~i';

        for ($i = 0; $i < 10; $i++) {
            $out = preg_replace_callback($re, $cb, $s, -1, $count);
            if ($out === null) {
                return $s;          // regex error: keep the (escaped, safe) input
            }
            $s = $out;
            if ($count === 0) {
                break;
            }
        }
        return $s;
    }

    private static function bbcode(string $s): string
    {
        $color = '#[0-9a-f]{6}|#[0-9a-f]{3}|[a-z]+';

        $s = self::paired($s, 'b', fn(array $m) => "<b>{$m[1]}</b>");
        $s = self::paired($s, 'i', fn(array $m) => "<i>{$m[1]}</i>");
        $s = self::paired($s, 'u', fn(array $m) => "<u>{$m[1]}</u>");
        $s = self::paired($s, 's', fn(array $m) => "<s>{$m[1]}</s>");
        $s = self::paired($s, 'center', fn(array $m) => "<div class=\"text-center\">{$m[1]}</div>");
        $s = self::paired($s, 'color', fn(array $m) => "<span style=\"color:{$m[1]}\">{$m[2]}</span>", $color);
        $s = self::paired($s, 'size', fn(array $m) => '<span style="font-size:' . self::SIZES[(int) $m[1]] . '">' . $m[2] . '</span>', '[1-7]');

        $s = self::paired($s, 'url', fn(array $m) => self::link($m[1], $m[2]), '(?:https?|ftps?|irc)://[^\]\s]+');
        $s = self::paired($s, 'url', fn(array $m) => preg_match('~^(?:https?|ftps?|irc)://\S+$~i', $m[1]) ? self::link($m[1], $m[1]) : $m[1]);

        $s = preg_replace('~\[hr\]~i', '<hr>', $s) ?? $s;
        $s = preg_replace('~\[hr=(' . $color . ')\]~i', '<hr style="color:$1">', $s) ?? $s;

        $s = preg_replace(
            '~\[youtube\]([a-z0-9_-]{11})\[/youtube\]~i',
            '<div class="ratio ratio-16x9 my-2"><iframe loading="lazy" src="https://www.youtube.com/embed/$1" title="YouTube video" allowfullscreen referrerpolicy="strict-origin-when-cross-origin"></iframe></div>',
            $s
        ) ?? $s;

        if (Config::siteConfig()['ALLOW_EXT_IMAGE']) {
            // [^\s\[\]] so "[img]a.png[/img][img]b.png[/img]" is two images, not one broken one
            $s = preg_replace(
                '~\[img\](https?://[^\s\[\]]+\.(?:gif|jpe?g|png|webp|bmp))\[/img\]~i',
                '<img src="$1" class="img-fluid" loading="lazy" decoding="async" referrerpolicy="no-referrer" alt="">',
                $s
            ) ?? $s;
        }

        // Block elements swallow trailing whitespace so nl2br doesn't add a stray <br> after them.
        // No literal "\n" inside the generated <ul>, otherwise nl2br injects <br> between <li>s.
        // [quote]text[/quote] and [quote=Name]text[/quote]
        $s = self::paired($s, 'quote', fn(array $m) =>
            '<section><div class="rounded-5 bg-warning bg-20 fg-contrast-warning text-wrap">'
            . ($m[1] !== '' ? '<div class="small fw-semibold text-center pt-2">' . $m[1] . '</div>' : '')
            . '<blockquote class="blockstyle text-center">' . trim($m[2]) . '</blockquote></div></section>',
            '[^\]\r\n]{1,50}', '\s*', true);

        // [list]…[/list] = bullets, [list=ordered]…[/list] (or [list=1]) = numbered
        $s = self::paired($s, 'list', function (array $m): string {
            $content = preg_replace('~\[/\*\]~i', '', $m[2]) ?? $m[2];
            $items = '';
            $itemClass = $m[1] !== '' ? '' : ' class="list-group-item"';
            foreach (explode('[*]', $content) as $part) {
                $part = trim($part);
                if ($part !== '') {
                    $items .= '<li' . $itemClass . '>' . $part . '</li>';
                }
            }
            if ($m[1] !== '') {
                return '<section class="ms-3"><ol class="mb-0">' . $items . '</ol></section>';
            }
            return '<section class="ms-3"><ul class="list-group list-group-flush">' . $items . '</ul></section>';
        }, 'ordered|1', '[ \t]*', true);

        $s = self::paired($s, 'spoiler', fn(array $m) =>
            '<span class="spoiler" tabindex="0"><span class="text">' . trim($m[1]) . '</span><span class="hide"></span></span>&nbsp;', '', '\s*');

        return $s;
    }

    /* ------------------------------------------------------------------ */
    /*  Censor (runs on raw text, before any markup exists)                */
    /* ------------------------------------------------------------------ */

    private static function censor(string $s): string
    {
        if (!Config::siteConfig()['OLD_CENSOR']) {
            return $s;
        }
        if (self::$censorRe === null) {
            $map = [];
            foreach (self::getCensor() as $row) {
                $word        = $row[0] ?? $row['word'] ?? '';
                $replacement = $row[1] ?? $row['censor'] ?? '';
                if ($word !== '' && $word !== null) {
                    $map[mb_strtolower((string) $word)] = (string) $replacement;
                }
            }
            // longest first so a short word can't shadow a longer one; ONE regex instead of one per word
            uksort($map, fn($a, $b) => strlen($b) <=> strlen($a));
            self::$censorMap = $map;
            self::$censorRe  = $map ? '~' . implode('|', array_map(fn($w) => preg_quote($w, '~'), array_keys($map))) . '~iu' : '';
        }
        if (self::$censorRe === '') {
            return $s;
        }
        // callback: replacement text is used literally ("$1" / "\1" in the DB can't act as backreferences)
        return preg_replace_callback(self::$censorRe, fn(array $m) => self::$censorMap[mb_strtolower($m[0])] ?? $m[0], $s) ?? $s;
    }

    private static ?array $censorCache = null;

private static function getCensor(): array
{
    if (self::$censorCache !== null) {
        return self::$censorCache;
    }
    $cache = \JH\Init\Init::cache();
    $r = $cache->Get('censor_v2');          // new key ignores the stale entry
    if (!\is_array($r)) {
        $db  = new Dbexec();
        $qry = $db->run('SELECT word, censor FROM censor');
        $r = [];
        while ($row = $qry->fetch(\PDO::FETCH_ASSOC)) {
            $r[] = [(string) $row['word'], (string) $row['censor']];
        }
        $cache->set('censor_v2', $r);
    }
    return self::$censorCache = $r;
}

    public static function clearCensorCache(): void
    {
        self::$censorCache = null;
        self::$censorRe = null;
        self::$censorMap = [];
        try {
            $cache = \JH\Init\Init::cache();
            $cache->Delete('censor_v2');
            $cache->set('bb_censor_ver', time(), 86400 * 30);
        } catch (\Throwable) {
        }
    }

    /* ------------------------------------------------------------------ */
    /*  [user=] and [blog=|torrent=|thread=|topic=]                        */
    /* ------------------------------------------------------------------ */

    public static function normalizeUserTagValue(string $raw): string
    {
        $name = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = str_replace("\xC2\xA0", ' ', $name);
        $name = trim($name);

        if (strlen($name) >= 2) {
            $first = $name[0];
            $last = $name[strlen($name) - 1];
            if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                $name = trim(substr($name, 1, -1));
            }
        }

        if (str_starts_with($name, '@')) {
            $name = trim(substr($name, 1));
        }

        if (mb_strlen($name) > 64) {
            return '';
        }

        return $name;
    }

    private static function userCode(array $m): string
    {
        $name = self::normalizeUserTagValue($m[1]);
        $display = self::e($name !== '' ? $name : html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return self::$memo['u:' . mb_strtolower($name)] ??= self::renderUser($name, $display);
    }

    private static function renderUser(string $name, string $escapedName): string
    {
        if ($name !== '') {
            $u = new User('name', $name);
            if ($u->status()) {
                return '<span class="text-wrap">&nbsp;' . $u->online(true) . $u->link() . '</span>';
            }
        }
        // $escapedName is already escaped: no second htmlspecialchars
        return '&nbsp;<small class="fg-danger" title="' . $escapedName . '">'
            . Language::service()->trans('user.not.found', [], 'common') . '</small>&nbsp;';
    }

    /** [quote=ID]: shows the quoted community post (author, link and a shortened text) when the viewer may read its topic. */
    private static function quoteRef(int $id): string
    {
        return self::$memo["q:{$id}"] ??= self::renderQuoteRef($id);
    }

    private static function renderQuoteRef(int $id): string
    {
        $lang = Language::service();
        $head = '';
        $body = '<em class="fg-secondary">' . self::e($lang->trans('quote.not.found', [], 'community')) . '</em>';
        try {
            $community = new \JH\Community\Forum();
            $post = $community->isEnabled() ? $community->post($id) : null;
            $topic = $post ? $community->topic((int) $post['topicid']) : null;
            $viewer = \JH\Http::getSession('CURUSER', Config::GUESTS);
            if ($post && $topic && is_array($viewer) && $community->canRead($topic, $viewer)) {
                $author = new User('id', (int) $post['userid']);
                $name = $author->status() ? $author->name() : $lang->trans('unknown.user', [], 'community');
                $head = '<div class="small fw-semibold text-center pt-2"><a href="' . self::e($community->postUrl($topic, $id)) . '">'
                    . self::e($name) . '</a></div>';
                $text = \JH\Community\Forum::quoteText((string) ($post['body'] ?? ''));
                $body = $text !== '' ? self::formatContent($text) : $body;
            }
        } catch (\Throwable) {
            // keep the "not found" notice
        }
        return '<section><div class="rounded-5 bg-warning bg-20 fg-contrast-warning text-wrap">' . $head
            . '<blockquote class="blockstyle text-center">' . $body . '</blockquote></div></section>';
    }

    /** Renders a poll only at the forum post it belongs to. */
    public static function pollWidget(int $id): string
    {
        $lang = Language::service();
        try {
            $poll = (new \JH\Community\Polls())->find($id);
        } catch (\Throwable) {
            $poll = null;
        }
        if ($poll === null) {
            return '<span class="swidget d-inline-flex align-items-center px-3 py-1 rounded-pill border bg-danger"><i class="bi bi-exclamation-circle-fill fs-6 me-2 opacity-75"></i>'
                . self::e($lang->trans('widget.not.found', [], 'polls')) . '</span>';
        }

        $bars = '';
        foreach ($poll['options'] as $option) {
            $bars .= '<div class="d-flex justify-content-between gap-2 small"><span class="text-break">' . self::e($option['label']) . '</span>'
                . '<span class="text-nowrap fg-secondary">' . $option['votes'] . ' (' . $option['percent'] . '%)</span></div>'
                . '<div class="progress mb-2" style="height:6px" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="' . $option['percent'] . '">'
                . '<div class="progress-bar" style="width:' . $option['percent'] . '%"></div></div>';
        }
        $state = $poll['open'] ? 'widget.open' : 'widget.closed';
        $action = $poll['open'] ? 'widget.vote' : 'widget.view';

        return '<div class="card rounded-4 border my-2 poll-widget"><div class="card-body p-3">'
            . '<div class="fw-semibold mb-2"><i class="bi bi-bar-chart-fill fg-primary me-2" aria-hidden="true"></i>' . self::e($poll['question']) . '</div>'
            . $bars
            . '<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 small fg-secondary">'
            . '<span>' . self::e($lang->trans('widget.voters', ['%count%' => $poll['voters']], 'polls')) . ' &middot; ' . self::e($lang->trans($state, [], 'polls')) . '</span>'
            . '<a href="/polls/' . $poll['id'] . '/"><i class="bi bi-envelope-paper-fill"></i> ' . self::e($lang->trans($action, [], 'polls')) . '</a>'
            . '</div></div></div>';
    }

    private static function postCode(array $m): string
    {
        $type = strtolower($m['type']);
        $id   = (int) $m['id'];
        if ($id < 1) {
            return '';
        }
        if ($type === 'topic') {
            return self::postWidget($type, $id);
        }
        return self::$memo["{$type}:{$id}"] ??= self::postWidget($type, $id);
    }

    private static function postWidget(string $type, int $id): string
    {
        $lang     = Language::service();
        $icon     = 'bi-exclamation-circle-fill';
        $d_class  = 'bg-danger';
        $typeLabel = $type === 'topic' ? $lang->trans('topic', [], 'community') : $lang->trans($type, [], 'common');
        $head     = $lang->trans('content.not.found', ['%type%' => $typeLabel], 'common');
        if ($type === 'topic') {
            $head = self::e($head);
        }
        $open     = '';
        $close    = '';

        // NOTE: title()/name() must return HTML-ESCAPED text here. If they return raw DB text, wrap them in self::e().
        // Also: truncate the raw text before escaping, otherwise an entity like "&amp;" can be cut in half.
        if ($type === 'blog' && Config::featureEnabled('blog_enabled')) {
            $blog = new \JH\Blog\View($id);
            if ($blog->status() && $blog->postStatus() === 'publish' && !$blog->isDeleted()) {
                $open    = '<a href="/blog/' . Misc::titleUrl($blog->title()) . "-b{$blog->id}.html\">";
                $close   = '</a>';
                $head    = '<em>' . $lang->trans('content.blog.prefix', [], 'common') . '</em>&nbsp;<span class="fw-light text-wrap text-break">'
                         . Misc::trunicateString($blog->title(), 70) . '</span>';
                $d_class = '';
                $icon    = 'bi-card-text';
            }
        } elseif ($type === 'topic' && Config::featureEnabled('community_enabled') && (Config::siteConfig()['FORUMS'] ?? false)) {
            $community = new \JH\Community\Forum();
            $topic = $community->topic($id);
            $user = \JH\Http::getSession('CURUSER', Config::GUESTS);
            if ($topic && is_array($user) && $community->canRead($topic, $user)) {
                $slugId = \JH\Community\Forum::topicSlugId((string) $topic['subject'], $id);
                $open = '<a href="/community/topic/' . self::e($slugId) . '/1/">';
                $close = '</a>';
                $head = '<em>' . self::e($typeLabel) . ':</em>&nbsp;<span class="fw-light text-wrap text-break">'
                      . self::e((string) $topic['subject']) . '</span>';
                $d_class = '';
                $icon = 'bi-chat-square-text';
            }
        } elseif ($type === 'faq') {
            try {
                $faq = (new Dbexec())->run(
                    "SELECT p.id, p.title FROM guide_pages p
                     JOIN guide_categories c ON c.id = p.category_id
                     WHERE p.id = ? AND c.guide = 'faq' AND c.visible = 'yes' AND p.visible = 'yes'
                     LIMIT 1",
                    [$id],
                    'FETCH'
                );
                if (\is_array($faq)) {
                    $open    = '<a href="/faq/show/' . (int) $faq['id'] . '/">';
                    $close   = '</a>';
                    $head    = '<em>' . self::e($lang->trans('faq', [], 'common')) . ':</em>&nbsp;<span class="fw-light text-wrap text-break">'
                             . self::e(Misc::trunicateString((string) $faq['title'], 90)) . '</span>';
                    $d_class = '';
                    $icon    = 'bi-question-circle-fill';
                }
            } catch (\Throwable) {
            }
        } elseif ($type === 'thread') {
            // forum under development
            $head = $lang->trans('content.thread.prefix', [], 'common');
        } elseif ($type === 'torrent' && Config::featureEnabled('torrents_enabled')) {
            $torrent = new \JH\Torrent\View($id);
            if ($torrent->status) {
                $open    = '<a href="/' . $torrent->url() . '">';
                $close   = '</a>';
                $head    = '<em>' . $lang->trans('content.torrent.prefix', [], 'common') . '</em> <span class="fw-light text-wrap text-break">'
                         . Misc::trunicateString($torrent->name(), 100)
                         . '<i class="ps-1 bi bi-grip-vertical"></i><span class="ps-1 d-inline-block">'
                         . '<span class="seed"><i class="bi bi-caret-up-square-fill"></i>&nbsp;' . $torrent->seed() . '</span>'
                         . '<span class="leech"><i class="bi bi-caret-down-square-fill"></i>&nbsp;' . $torrent->leech() . '</span>'
                         . '</span></span>';
                $d_class = '';
                $icon    = 'bi-download';
            }
        }

        // no id="" on purpose: the same tag can appear several times on a page; py-1 (Bootstrap has no py-1.5)
        return $open
            . '<span class="swidget d-inline-flex align-items-center px-3 py-1 rounded-pill border ' . $d_class . ' text-decoration-none shadow-sm">'
            . '<i class="bi ' . $icon . ' fs-6 me-2 opacity-75"></i><span class="fw-semibold text-truncate">' . $head . '</span></span>'
            . $close;
    }
}
