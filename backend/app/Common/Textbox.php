<?php
declare(strict_types=1);
namespace JH\Common;

use JH\Language;
use JH\Misc\Smilies;

class Textbox
{
    private const array COLORS = ['red', 'green', 'blue', 'orange', 'violet', 'gray', 'yellow', 'brown', 'crimson'];

    /** Preview sizes for the [size] dropdown (BBCode size 1..7) */
    private const array SIZES = [1 => '.63rem', 2 => '.82rem', 3 => '1rem', 4 => '1.13rem', 5 => '1.5rem', 6 => '2rem', 7 => '3rem'];

    /**
     * Toolbar buttons, one sub-array per group (a divider is drawn after each group).
     * Row: [bootstrap icon, language key, BBTag() tag, BBTag() state key]
     */
    private const array GROUPS = [
        [
            ['bi-type-bold',          'bb.bold',      '[b]',      'bold'],
            ['bi-type-italic',        'bb.italic',    '[i]',      'italic'],
            ['bi-type-underline',     'bb.underline', '[u]',      'underline'],
            ['bi-type-strikethrough', 'bb.strike',    '[s]',      'strike'],
            ['bi-text-center',        'bb.center',    '[center]', 'center'],
        ],
        [
            ['bi-list-ul',                   'bb.list',    '[*]',       'li'],
            ['bi-quote',                     'bb.quote',   '[quote]',   'quote'],
            ['bi-code-slash',                'bb.code',    '[code]',    'code'],
            ['bi-link-45deg',                'bb.link',    '[url]',     'url'],
            ['bi-image',                     'bb.image',   '[img]',     'img'],
            ['bi-person-fill',               'bb.user',    '[user]',    'user'],
            ['bi-youtube',                   'bb.youtube', '[youtube]', 'youtube'],
            ['bi-eyeglasses',                'bb.spoiler', '[spoiler]', 'spoiler'],
        ],
    ];

    /** Set to false and include Textbox::css() in your main stylesheet instead (also needed for strict CSP). */
    public static bool $inlineStyles = true;

    /** The inline stylesheet is printed once per request, with the first editor */
    private static bool $styled = false;

    /** @var array<string,string> translated labels, looked up once per request */
    private static array $labels = [];

    /**
     * Renders a BBCode editor textarea.
     * @param string      $form        form name passed to the BBTag()/SmileIT() helpers
     * @param string      $name        textarea id and name
     * @param string|null $content     initial content
     * @param int         $rows        rows attribute
     * @param int         $maxLength   maxlength attribute (0 = no limit)
     * @param string|null $placeholder optional placeholder text
     * @param bool        $required    adds the required attribute
     */
    public static function textBox(
        string $form,
        string $name,
        ?string $content = null,
        int $rows = 8,
        int $maxLength = 65535,
        ?string $placeholder = null,
        bool $required = false
    ): string
    {
        $n = self::e($name);

        $r = '';
        if (self::$inlineStyles && !self::$styled) {
            self::$styled = true;
            $r .= self::styles();
        }

        $canGallery = \function_exists('permission') && permission('gallery');
        $dropAttr = $canGallery ? ' data-bb-drop-upload="1"' : '';
        $r .= "<div class=\"bb-editor w-100 text-start\"{$dropAttr}>\n";
        $r .= "  <div class=\"bb-toolbar\" role=\"toolbar\" aria-label=\"" . self::label('bb.text.formatting') . "\">\n";

        foreach (self::GROUPS as $buttons) {
            foreach ($buttons as [$icon, $key, $tag, $bbKey]) {
                $r .= self::button($icon, self::label($key), $tag, $bbKey, $name, $form);
            }
            $r .= "    <span class=\"bb-sep\" aria-hidden=\"true\"></span>\n";
        }

        $r .= self::sizeMenu($name, $form);
        $r .= self::colorMenu($name, $form);
        $r .= self::emoteMenu($name, $form);
        if ($canGallery) {
            $r .= "    <button type=\"button\" class=\"bb-btn\" data-action=\"bb-gallery\" data-bb-target=\"{$n}\" title=\"Insert from My Gallery\" aria-label=\"Insert from My Gallery\">"
                . "<i class=\"bi bi-images\" aria-hidden=\"true\"></i></button>\n";
        }
        $r .= "    <button type=\"button\" class=\"btn-outline btn-sm bb-btn ms-auto\" data-action=\"bb-preview\" data-bb-target=\"{$n}\" aria-pressed=\"false\" title=\"Toggle live preview\">"
            . "<i class=\"bi bi-eye me-1\" aria-hidden=\"true\"></i><span class=\"small\">Preview</span></button>\n";
        $r .= "  </div>\n";

        $attrs = "class=\"form-control\" id=\"{$n}\" name=\"{$n}\" rows=\"{$rows}\" dir=\"auto\"";
        if ($maxLength > 0) {
            $attrs .= " maxlength=\"{$maxLength}\"";
        }
        if ($placeholder !== null && $placeholder !== '') {
            $attrs .= ' placeholder="' . self::e($placeholder) . '"';
        }
        if ($required) {
            $attrs .= ' required';
        }

        // The newline right after <textarea> is swallowed by the HTML parser. Without this line, content that
        // starts with a newline loses one on every edit/save round-trip.
        $r .= "  <div class=\"bb-editor-body\">\n";
        $r .= "    <textarea {$attrs}>\n" . self::e($content ?? '') . "</textarea>\n";
        $r .= "    <div class=\"bb-preview-pane border rounded-3 p-3 bg-body overflow-auto d-none\" data-bb-preview-for=\"{$n}\" aria-live=\"polite\"></div>\n";
        $r .= "  </div>\n";
        if ($canGallery) {
            $r .= "  <div class=\"form-text small px-1 pt-1\"><i class=\"bi bi-cloud-upload me-1\" aria-hidden=\"true\"></i>Drag &amp; drop or paste an image to upload to Gallery.</div>\n";
        }
        $r .= '</div>';

        return $r;
    }

    /* ------------------------------------------------------------------ */
    /*  Building blocks                                                    */
    /* ------------------------------------------------------------------ */

    private static function e(string $s): string
    {
        // ENT_SUBSTITUTE: one invalid byte must not blank the user's whole text in the edit form
        return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    private static function raw(string $key): string
    {
        return self::$labels[$key] ??= Language::service()->trans($key, [], 'common');
    }

    private static function label(string $key): string
    {
        return self::e(self::raw($key));
    }

    /** A single toolbar button with CSP-safe data attributes for delegated click handling. */
    private static function button(string $icon, string $title, string $tag, string $type, string $target, string $form): string
    {
        $eTag    = self::e($tag);
        $eType   = self::e($type);
        $eTarget = self::e($target);
        $eForm   = self::e($form);
        return "    <button type=\"button\" class=\"btn-solid btn-sm bb-btn\" title=\"{$title}\" aria-label=\"{$title}\" "
             . "data-action=\"bb-tag\" data-bb-tag=\"{$eTag}\" data-bb-type=\"{$eType}\" data-bb-target=\"{$eTarget}\" data-bb-form=\"{$eForm}\">"
             . "<i class=\"bi {$icon}\" aria-hidden=\"true\"></i></button>\n";
    }

    /** Toolbar dropdown. $title and $items are already escaped / built from safe parts. */
    private static function dropdown(string $id, string $icon, string $title, string $menuClass, string $items, string $menuAttrs = ''): string
    {
        $triggerId = self::e($id);
        $menuId = self::e($id . '_menu');
        return "    <span class=\"position-relative\">\n"
            . "      <button type=\"button\" class=\"btn-solid btn-sm bb-btn bb-menu-trigger\" id=\"{$triggerId}\" data-bs-toggle=\"menu\" "
            . "data-bs-placement=\"bottom-start\" aria-controls=\"{$menuId}\" title=\"{$title}\" aria-label=\"{$title}\" aria-expanded=\"false\">"
            . "<i class=\"bi {$icon}\" aria-hidden=\"true\"></i></button>\n"
            . "      <div class=\"menu bb-menu {$menuClass}\" id=\"{$menuId}\" aria-labelledby=\"{$triggerId}\"{$menuAttrs}>\n{$items}      </div>\n"
            . "    </span>\n";
    }

    private static function sizeMenu(string $name, string $form): string
    {
        $sample  = self::label('bb.sample');
        $eTarget = self::e($name);
        $eForm   = self::e($form);
        $items   = '';
        foreach (self::SIZES as $i => $size) {
            $eArg   = self::e((string) $i);
            $items .= "        <button type=\"button\" class=\"menu-item\" data-action=\"bb-tag\" data-bb-tag=\"[size]\" data-bb-type=\"size\" data-bb-target=\"{$eTarget}\" data-bb-form=\"{$eForm}\" data-bb-arg=\"{$eArg}\">"
                    . "<span style=\"font-size: {$size}; line-height: 1.2;\">{$sample}</span></button>\n";
        }
        return self::dropdown('sizebb_' . $name, 'bi-sort-down-alt', self::label('bb.text.size'), '', $items,
            ' style="max-height: 220px; overflow-y: auto;"');
    }

    private static function colorMenu(string $name, string $form): string
    {
        $eTarget = self::e($name);
        $eForm   = self::e($form);
        $items   = '';
        foreach (array_chunk(self::COLORS, 3) as $row) {
            $items .= "        <div class=\"bb-colors\">\n";
            foreach ($row as $color) {
                $eColor = self::e($color);
                $items .= "          <button type=\"button\" class=\"menu-item bb-swatch\" style=\"background-color: {$eColor};\" "
                        . "title=\"{$eColor}\" aria-label=\"{$eColor}\" data-action=\"bb-tag\" data-bb-tag=\"[color]\" data-bb-type=\"color\" data-bb-target=\"{$eTarget}\" data-bb-form=\"{$eForm}\" data-bb-arg=\"{$eColor}\"></button>\n";
            }
            $items .= "        </div>\n";
        }
        return self::dropdown('colorbb_' . $name, 'bi-palette-fill', self::label('bb.text.color'), 'bb-color-menu p-2', $items);
    }

    private static function emoteMenu(string $name, string $form): string
    {
        $eTarget = self::e($name);
        $eForm   = self::e($form);
        $items   = "        <div class=\"smiley-grid\">\n";
        foreach (Smilies::ANIMATED as $code => $file) {
            $k      = self::e((string) $code);
            $f      = self::e((string) $file);
            $items .= "          <button type=\"button\" class=\"menu-item bb-emote-item\" title=\"{$k}\" aria-label=\"{$k}\" data-action=\"smile-it\" data-smile-code=\"{$k}\" data-smile-form=\"{$eForm}\" data-smile-target=\"{$eTarget}\">"
                    . "<span class=\"ea ea-{$f}\"></span></button>\n";
        }
        $items .= "        </div>\n";

        return self::dropdown('emobb_' . $name, 'bi-emoji-smile-fill', self::label('bb.emotes'), 'bb-emotes p-2', $items);
    }

    /* ------------------------------------------------------------------ */
    /*  Data + styles                                                      */
    /* ------------------------------------------------------------------ */

    /** Everything the JS editor needs, so nothing is duplicated in JS. */
    public static function jsData(): array
    {
        $keys = [
            'bb.text.formatting', 'bb.bold', 'bb.italic', 'bb.underline', 'bb.strike', 'bb.center',
            'bb.list', 'bb.quote', 'bb.code', 'bb.link', 'bb.image', 'bb.user', 'bb.youtube', 'bb.spoiler',
            'bb.text.size', 'bb.text.color', 'bb.emotes', 'bb.emotes.animated', 'bb.sample', 'bb.reply',
        ];

        $labels = [];
        foreach ($keys as $k) {
            $labels[$k] = self::raw($k);   // raw; JS escapes it
        }

        // Same toolbar table the PHP editor uses, so the JS editor can never drift from it
        $groups = array_map(
            static fn(array $g): array => array_map(
                static fn(array $b): array => ['icon' => $b[0], 'key' => $b[1], 'tag' => $b[2], 'type' => $b[3]],
                $g
            ),
            self::GROUPS
        );

        return [
            'emotes' => Smilies::jsData(),
            'colors' => self::COLORS,
            'sizes'  => self::SIZES,
            'labels' => $labels,
            'groups' => $groups,
            'css'    => self::css(),   // single source of truth for the editor styles
        ];
    }

    private static function styles(): string
    {
        return '<style id="bb-editor-styles">' . self::css() . "</style>\n";
    }

    /** Editor CSS without the <style> wrapper, for your main stylesheet (set Textbox::$inlineStyles = false). */
    public static function css(): string
    {
        return <<<'CSS'

    .bb-editor {
        border: 1px solid var(--bs-border-color);
        border-radius: var(--bs-radius-7);
        background: var(--bs-bg-body);
    }
    .bb-editor:focus-within {
        border-color: var(--bs-primary-bg);
        box-shadow: 0 0 0 .2rem color-mix(in oklch, var(--bs-primary-bg) 20%, transparent);
    }
    .bb-toolbar {
        display: flex;
        flex-wrap: wrap;
        align-items: center;
        gap: .125rem;
        padding: .375rem .5rem;
        background: var(--bs-bg-1);
        border-bottom: 1px solid var(--bs-border-color);
        border-radius: calc(var(--bs-border-radius-lg) - 1px) calc(var(--bs-border-radius-lg) - 1px) 0 0;
    }
    .bb-sep {
        width: 1px;
        align-self: stretch;
        margin: .25rem .375rem;
        background: var(--bs-border-color);
    }
    .bb-editor .bb-btn {
        border: 0;
        background: transparent;
        color: var(--bs-fg-body);
        padding: .25rem .5rem;
        line-height: 1.2;
        border-radius: var(--bs-radius-5);
    }
    .bb-editor .bb-btn:hover,
    .bb-editor .bb-btn:focus-visible,
    .bb-editor .bb-menu-trigger[aria-expanded="true"] {
        background: var(--bs-bg-2);
        color: var(--bs-primary-fg);
    }
    .bb-editor .bb-btn:focus-visible {
        outline: 2px solid var(--bs-primary);
        outline-offset: -2px;
    }
    .bb-editor textarea {
        border: 0;
        box-shadow: none;
        resize: vertical;
        min-height: 7rem;
        border-radius: 0 0 var(--bs-radius-7) var(--bs-radius-7);
    }
    .bb-color-menu { --bs-menu-min-width: 0; width: max-content; }
    .bb-colors { display: flex; gap: .375rem; padding: .125rem; }
    .bb-swatch {
        display: block;
        flex: 0 0 1.5rem;
        width: 1.5rem;
        height: 1.5rem;
        min-width: 1.5rem;
        padding: 0;
        border-radius: 50%;
        border: 1px solid var(--bs-border-color);
        cursor: pointer;
        transition: transform .1s;
    }
    .bb-swatch:hover { transform: scale(1.15); }
    .bb-emotes { width: 18rem; max-width: 90vw; max-height: 200px; overflow-y: auto; }
    .bb-emotes .smiley-grid { display: grid; grid-template-columns: repeat(8, 1fr); gap: .125rem; }
    .bb-emotes .bb-emote-item { justify-content: center; padding: .25rem; }
    @media (max-width: 575.98px) {
        .bb-sep { display: none; }
        .bb-emotes .smiley-grid { grid-template-columns: repeat(6, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) {
        .bb-swatch { transition: none; }
    }

CSS;
    }
}
