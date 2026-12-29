<?php
declare(strict_types=1);
namespace JH\Misc;

class Smilies
{

public const array SMILIES = [
   ":)"     => "slightly-smiling-face",
   ":("     => "slightly-frowning-face",
   ";)"     => "wink",
   ":P"     => "stuck-out-tongue",
   ":D"     => "grin",
   ":|"     => "neutral-face",
   ":O"     => "open-mouth",
   ":?"     => "confused",
   "8)"     => "nerd-face",
   "8o"     => "flushed",
   ":cool"  => "sunglasses",
   ":-)"    => "smile",
   ":-("    => "cry",
   ":-*"    => "kissing-heart",
   "O:-D"   => "innocent",
   ":-@"    => "smiling-imp",
   ":poop"  => "poop",
   ":help"  => "grey-question",
   ":love"  => "heartpulse",
   ":warn"  => "exclamation",
   ":bomb"  => "bomb",
   ":idea"  => "bulb",
   ":bad"   => "no-entry",
   ":star"  => "star",
   ":sleep" => "sleeping",
   ":hom"   => "hand-over-mouth",
   ":som"   => "symbols-over-mouth",
   ":explode"=> "exploding-head",
   ":found" => "confounded",
   ":zip"   => "zipper-mouth-face",
   ":sface"   => "star-struck",
   ":dizzy"   => "dizzy-face",
   ":bandage"   => "face-with-head-bandage",
   ":like" => "plus1",
   ":dislike"   => "-1",
   ":raised"   => "raised-hand",
   ":punch"   => "facepunch",
   ":ok"   => "ok-hand",
   ":muscle"   => "muscle",
   ":pray"   => "pray",
   ":fuku"   => "fu",
   ":skull"   => "skull-and-crossbones",
   ":no"   => "x",
   ":beers" => "beers",
   ":lock" => "lock",
   ":calendar" => "calendar",
   ":email" => "e-mail",
   ":clown" => "clown-face",
   ":cowboy" => "cowboy-hat-face",
   ":money" => "money-mouth-face",
   ":sick" => "nauseated-face",
   ":zap" => "zap",
   ":boom" => "boom",
   ":snowman" => "snowman",
   ":eyes" => "eyes"
 ];
     public const string ANIMATED_PATH = '/static/emoji/';
    /** File extension of the animated emoji files. */
    public const string ANIMATED_EXT = 'webp';//gif

    /** shortcode => GIF file name (without .gif). Codepoints from Google's Noto animated emoji. */
    public const array ANIMATED = [
        "a-smile"     => "1f600",
        "a-cry"       => "1f622",
        "a-grin"      => "1f601",
        "a-rolfi"     => "1f923",
        "a-kiss"      => "1f618",
        "a-starstruck"=> "1f929",
        "a-party"     => "1f973",
        "a-blush"     => "1f60a",
        "a-grim"      => "1f62c",
        "a-zip"       => "1f910",
        "a-salute"    => "1fae1",
        "a-titter"    => "1f92d",
        "a-yawn"      => "1f971",
        "a-peek"      => "1fae3",
        "a-scream"    => "1f631",
        "a-overlook"  => "1f9d0",
        "a-unamuse"   => "1f612",
        "a-angry"     => "1f620",
        "a-curse"     => "1f92c",
        "a-sad"       => "1f61e",
        "a-scared"    => "1f628",
        "a-surprise"  => "1f62f",
        "a-mindblown" => "1f92f",
        "a-xeye"      => "1f635",
        "a-shaky"     => "1fae8",
        "a-woozy"     => "1f974",
        "a-hotface"   => "1f975",
        "a-sick"      => "1f922",
        "a-tired"     => "1fae9",
        "a-sleep"     => "1f634",
        "a-cowboy"    => "1f920",
        "a-moneyface" => "1f911",
        "a-sunglass"  => "1f60e",
        "a-clown"     => "1f921",
        "a-poop"      => "1f4a9",
        "a-thumbsup"  => "1f44d",
        "a-thumbsdown"=> "1f44e",
        "a-thunder"   => "26a1",
        "a-fire"      => "1f525",
        "a-popper"     => "1f389a",
        "a-heart"     => "2764f",
        "a-clap"      => "1f44f",
        "a-punch"     => "1f44a",
        "a-cake"      => "1f382",
        "a-gift"      => "1f381",
        "a-locked"    => "1f512",
        "a-tounge"    => "1f61c",
        "a-hug"       => "1fac2",
        "a-construct" => "1f6a7",
        "a-trophy"    => "1f3c6",
       // "a-coin"      => "1fa99",
        "a-crown"     => "1f451",
        "a-skull"     => "1f480",
        "a-handshake" => "1f91d",
        "a-mirrorball"=> "1faa9",
        "a-firework"    => "1f386",
        "a-eyes"        => "1f440",
        "a-moonface"    => "1f31d",
        "a-hearnoevil"  => "1f649",
        "a-star"        => "2b50",
        "a-sunrise"     => "1f305",
        "a-volcano"     => "1f30b",
        "a-mountainsun" => "1f304",
        "a-dove"        => "1f54a",
        "a-flamingo"    => "1f9a9",
        "a-eagle"       => "1f985",
        "a-gear"        => "2699",
        "a-tools"       => "1f6e0",
        "a-bell"        => "1f514",
        "a-question"    => "2753",
        "a-chat"        => "1f4ac",
        "a-cross"       => "274c",
        "a-music"       => "1f3b6",
        "a-flag"        => "1f3c1",
        "a-broom"       => "1f9f9",
        "a-trash"       => "1f5d1",
        "a-ballot"      => "1f5f3",
        "a-crystalball" => "1f52e",
        "a-hourglass"   => "23f3",
        "a-bellhop"     => "1f6ce",
        "a-stethoscope" => "1fa7a",
        "a-thermometer" => "1f321",
        "a-film"        => "1f39e",
        "a-slot"        => "1f3b0",
        "a-bullseye"    => "1f3af",
        "a-citydusk"    => "1f306",
        "a-beers"       => "1f37b",
        "a-drink"       => "1f95b",
        "a-popcorn"     => "1f37f",
        "a-burger"      => "1f354",
        "a-broccoli"    => "1f966",
        "a-fingerprint" => "1fac6",
        "a-fightcloud"  => "1faef",
    ];
public static function smiles()
{
    return self::SMILIES;
}
    /** @var array<string,string>|null code => HTML */
    private static ?array $map = null;
    private static ?string $regex = null;

    /** code => HTML for every emote (static + animated). Built once. */
    public static function smileyReplacements(): array
    {
        if (self::$map !== null) {
            return self::$map;
        }

        $map = [];
        /*
        foreach (self::SMILIES as $code => $emote) {
            $c = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
            $map[$code] = "<span class=\"ec ec-{$emote}\" role=\"img\" aria-label=\"{$c}\" title=\"{$c}\"></span>";
        }

        foreach (self::ANIMATED as $code => $file) {
            $c   = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
            $src = htmlspecialchars(self::ANIMATED_PATH . $file . '.gif', ENT_QUOTES, 'UTF-8');
            $map[$code] = "<img class=\"bb-anim-inline\" src=\"{$src}\" alt=\"{$c}\" title=\"{$c}\" loading=\"lazy\">";
        }
        */
        foreach (self::ANIMATED as $code => $file) {
            $c = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
            $map[$code] = "<span class=\"ea ea-{$file}\" role=\"img\" aria-label=\"{$c}\" title=\"{$c}\"></span>";
        }
        \JH\Theme\Template::addStyle(self::animatedCss());
        return self::$map = $map;
    }

    /** Regex matching any code; longest codes first, with word boundaries where needed. */
    private static function regex(): string
    {
        if (self::$regex !== null) {
            return self::$regex;
        }

        $codes = array_keys(self::smileyReplacements());
        usort($codes, fn($a, $b) => strlen($b) <=> strlen($a));

        $parts = [];
        foreach ($codes as $code) {
            $p = preg_quote($code, '/');
            if (preg_match('/^\w/', $code)) {
                $p = '(?<!\w)' . $p;      // "8)" must not match inside "(item 8)"
            }
            if (preg_match('/\w$/', $code)) {
                $p .= '(?!\w)';           // ":no" must not match ":note"
            }
            $parts[] = $p;
        }

        return self::$regex = '/' . implode('|', $parts) . '/';
    }

    /**
     * Replaces smiley codes in already-escaped text.
     * Call this on plain text, before you wrap it in HTML tags of your own.
     */
    public static function replace(string $text): string
    {
        $map = self::smileyReplacements();

        return preg_replace_callback(
            self::regex(),
            fn(array $m): string => $map[$m[0]],
            $text
        ) ?? $text;
    }
        /** Replaces smiley codes in finished HTML without touching tags, attributes or link text. */
    public static function replaceInHtml(string $html): string
    {
        $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $html;
        }

        $skip = 0; // > 0 while inside <a>, <code> or <pre>

        foreach ($parts as $i => $part) {
            if ($part === '') {
                continue;
            }

            if ($part[0] === '<') {
                if (preg_match('/^<(?:a|code|pre)\b/i', $part)) {
                    $skip++;
                } elseif (preg_match('/^<\/(?:a|code|pre)\s*>/i', $part)) {
                    $skip = max(0, $skip - 1);
                }
                continue;
            }

            if ($skip === 0) {
                $parts[$i] = self::replace($part);
            }
        }

        return implode('', $parts);
    }
    /** One CSS rule per animated emoji file. Print once in your layout or save as a cached .css file. */
    public static function animatedCss(): string
    {
        $css = ".ea{display:inline-block;width:1.5em;height:1.5em;vertical-align:-.35em;"
             . "background:center/contain no-repeat}\n";

        foreach (array_unique(array_values(self::ANIMATED)) as $file) {
            $css .= ".ea-{$file}{background-image:url('" . self::ANIMATED_PATH . $file . '.' . self::ANIMATED_EXT . "')}\n";
        }
        return $css;
    }
    /** Emote data for the JS editor, so the lists live only in this class. */
    public static function jsData(): array
    {
        return [
            'path'     => self::ANIMATED_PATH,
          //  'static'   => self::SMILIES,
            'animated' => self::ANIMATED,
        ];
    }
}
