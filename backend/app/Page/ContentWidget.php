<?php
declare(strict_types=1);

namespace JH\Page;

/**
 * Renders pill-shaped 2x retina PNG external sharing widgets for
 * Blog posts, FAQ entries, and Forum topics using PHP GD + FreeType.
 *
 * Drawing is performed at 4x internal resolution and downsampled to 2x (68px tall),
 * matching JH\Torrent\TorrentWidget's visual style.
 */
final class ContentWidget
{
    public const int LAYOUT_VER = 1;

    public const string TYPE_BLOG = 'blog';
    public const string TYPE_FAQ = 'faq';
    public const string TYPE_TOPIC = 'topic';

    private const int S = 4;          // internal supersampling factor
    private const int OUT = 2;        // output pixel density
    private const int H = 34;         // CSS height (68px output PNG)
    private const int FONT_PX = 14;
    private const int BADGE_FONT_PX = 11;
    private const int PAD_X = 14;
    private const int GAP = 8;
    private const int LOGO = 20;
    private const int DIVIDER_W = 1;
    private const int ICON = 16;
    private const int MAX_SITE_W = 120;
    private const int MAX_TITLE_W = 320;
    private const int MAX_BADGE_W = 120;

    private const array FILE_PREFIXES = [
        self::TYPE_BLOG => 'b',
        self::TYPE_FAQ => 'f',
        self::TYPE_TOPIC => 'p',
    ];

    private string $regular;
    private string $bold;

    public function __construct(
        private string $cacheDir,
        string $fontRegular,
        ?string $fontBold = null,
    )
    {
        if (!extension_loaded('gd') || !function_exists('imagettftext')) {
            throw new \RuntimeException('PHP GD with FreeType support is required.');
        }
        if (!is_dir($this->cacheDir) && !@mkdir($this->cacheDir, 0755, true) && !is_dir($this->cacheDir)) {
            throw new \RuntimeException('Cannot create cache dir: ' . $this->cacheDir);
        }
        $this->regular = $fontRegular;
        $this->bold = $fontBold ?? $fontRegular;
        foreach (array_unique([$this->regular, $this->bold]) as $f) {
            if (!is_file($f)) {
                throw new \RuntimeException('Font not found: ' . $f);
            }
        }
    }

    /**
     * Returns path to cached PNG widget, rendering it first if missing.
     *
     * @param array{
     *     prefix: string,
     *     title: string,
     *     badge?: string,
     *     site_name?: string,
     *     site_logo?: ?string
     * } $data Plain text (not HTML-escaped).
     */
    public function file(string $type, int $id, string $version, array $data): string
    {
        if (!isset(self::FILE_PREFIXES[$type])) {
            throw new \InvalidArgumentException("Unsupported widget type: {$type}");
        }
        if ($id <= 0) {
            throw new \InvalidArgumentException('Widget entity ID must be positive.');
        }

        $fpfx = self::FILE_PREFIXES[$type];
        $safeVer = (string) preg_replace('/[^A-Za-z0-9_-]/', '', $version);
        if ($safeVer === '') {
            $safeVer = '0';
        }

        $siteName = trim((string) ($data['site_name'] ?? ''));
        $logoPath = isset($data['site_logo']) && is_string($data['site_logo']) ? $data['site_logo'] : null;
        $logoMtime = ($logoPath !== null && is_file($logoPath)) ? (@filemtime($logoPath) ?: 0) : 0;
        $brandKey = substr(md5(self::LAYOUT_VER . '|' . $type . '|' . $siteName . '|' . $logoMtime), 0, 8);
        $file = "{$this->cacheDir}/{$fpfx}{$id}-{$safeVer}-{$brandKey}.png";
        if (is_file($file)) {
            return $file;
        }

        $lock = @fopen("{$this->cacheDir}/{$fpfx}{$id}.lock", 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open widget lock file.');
        }
        flock($lock, LOCK_EX);
        try {
            if (!is_file($file)) {
                $this->draw($type, $data, $file);
                foreach (glob("{$this->cacheDir}/{$fpfx}{$id}-*.png") ?: [] as $old) {
                    if ($old !== $file) {
                        @unlink($old);
                    }
                }
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return $file;
    }

    private function draw(string $type, array $d, string $dest): void
    {
        $S = self::S;
        $H = self::H;
        $px = static fn(float $v): int => (int) round($v * $S);

        $prefix = trim((string) ($d['prefix'] ?? ''));
        $title = $this->fit($this->regular, (string) ($d['title'] ?? ''), self::MAX_TITLE_W, self::FONT_PX);
        $rawBadge = trim((string) ($d['badge'] ?? ''));
        $badge = $rawBadge === '' ? '' : $this->fit($this->bold, $rawBadge, self::MAX_BADGE_W, self::BADGE_FONT_PX);

        $rawSite = trim((string) ($d['site_name'] ?? ''));
        $siteName = $rawSite === '' ? '' : $this->fit($this->bold, $rawSite, self::MAX_SITE_W, self::FONT_PX);
        $logoImg = $this->loadLogo(isset($d['site_logo']) && is_string($d['site_logo']) ? $d['site_logo'] : null);
        $hasBrand = $logoImg !== null || $siteName !== '';

        $siteW = $siteName === '' ? 0.0 : $this->tw($this->bold, $siteName, self::FONT_PX);
        $prefixW = $prefix === '' ? 0.0 : $this->tw($this->bold, $prefix, self::FONT_PX);
        $titleW = $this->tw($this->regular, $title, self::FONT_PX);
        $badgeTextW = $badge === '' ? 0.0 : $this->tw($this->bold, $badge, self::BADGE_FONT_PX);
        $badgePadX = 8.0;
        $badgePillW = $badge === '' ? 0.0 : ($badgeTextW + $badgePadX * 2);

        $brandW = 0.0;
        if ($logoImg !== null) {
            $brandW += self::LOGO;
        }
        if ($logoImg !== null && $siteName !== '') {
            $brandW += 5.0;
        }
        if ($siteName !== '') {
            $brandW += $siteW;
        }
        if ($hasBrand) {
            $brandW += self::GAP + self::DIVIDER_W + self::GAP;
        }

        $total = self::PAD_X + $brandW
            + self::ICON + self::GAP
            + ($prefixW > 0 ? $prefixW + 5.0 : 0.0)
            + $titleW
            + ($badgePillW > 0 ? self::GAP + $badgePillW : 0.0)
            + self::PAD_X;
        $W = (int) ceil($total);

        $big = imagecreatetruecolor($W * $S, $H * $S);
        imagealphablending($big, false);
        imagefill($big, 0, 0, imagecolorallocatealpha($big, 255, 255, 255, 127));
        imagealphablending($big, true);

        $cBorder = imagecolorallocate($big, 0xDE, 0xE2, 0xE6);
        $cFill = imagecolorallocate($big, 0xFF, 0xFF, 0xFF);
        $cBrand = imagecolorallocate($big, 0x0D, 0x6E, 0xFD);
        $cText = imagecolorallocate($big, 0x21, 0x25, 0x29);
        $cWhite = imagecolorallocate($big, 0xFF, 0xFF, 0xFF);

        // Type-specific accent & subtle tint for right-side badge
        [$cAccent, $cTint] = match ($type) {
            self::TYPE_FAQ => [
                imagecolorallocate($big, 0x19, 0x87, 0x54),
                imagecolorallocate($big, 0xE6, 0xF4, 0xEC),
            ],
            self::TYPE_TOPIC => [
                imagecolorallocate($big, 0x66, 0x10, 0xF2),
                imagecolorallocate($big, 0xF0, 0xE8, 0xFE),
            ],
            default => [ // TYPE_BLOG
                imagecolorallocate($big, 0x0D, 0x6E, 0xFD),
                imagecolorallocate($big, 0xE7, 0xF1, 0xFF),
            ],
        };

        // Outer pill
        $this->rrect($big, 0, 0, $W * $S, $H * $S, intdiv($H * $S, 2), $cBorder);
        $this->rrect($big, $S, $S, ($W - 2) * $S, ($H - 2) * $S, intdiv(($H - 2) * $S, 2), $cFill);

        $bb = imagettfbbox($this->pt(self::FONT_PX), 0, $this->regular, 'H');
        $capH = $bb !== false ? abs($bb[7] - $bb[1]) : $px(10);
        $baseline = (int) round(($H * $S + $capH) / 2);

        $x = (float) self::PAD_X;

        // Site logo + brand name + vertical divider
        if ($logoImg !== null) {
            $lw = imagesx($logoImg);
            $lh = imagesy($logoImg);
            $scale = min(self::LOGO / max(1, $lw), self::LOGO / max(1, $lh));
            $dw = $lw * $scale;
            $dh = $lh * $scale;
            $dx = $x + (self::LOGO - $dw) / 2;
            $dy = ($H - $dh) / 2;
            imagecopyresampled(
                $big,
                $logoImg,
                $px($dx),
                $px($dy),
                0,
                0,
                max(1, $px($dw)),
                max(1, $px($dh)),
                $lw,
                $lh
            );
            unset($logoImg);
            $x += self::LOGO;
            if ($siteName !== '') {
                $x += 5.0;
            }
        }
        if ($siteName !== '') {
            imagettftext($big, $this->pt(self::FONT_PX), 0, $px($x), $baseline, $cBrand, $this->bold, $siteName);
            $x += $siteW;
        }
        if ($hasBrand) {
            $x += self::GAP;
            $divH = 18;
            $divY = ($H - $divH) / 2;
            imagefilledrectangle($big, $px($x), $px($divY), $px($x + self::DIVIDER_W) - 1, $px($divY + $divH) - 1, $cBorder);
            $x += self::DIVIDER_W + self::GAP;
        }

        // Type icon (16x16 box)
        $iy = ($H - self::ICON) / 2;
        if ($type === self::TYPE_FAQ) {
            // Filled circle with "?"
            imagefilledellipse($big, $px($x + 8), $px($iy + 8), $px(16), $px(16), $cAccent);
            $qPt = $this->pt(11);
            $qb = imagettfbbox($qPt, 0, $this->bold, '?');
            $qw = $qb !== false ? ($qb[2] - $qb[0]) : $px(5);
            $qh = $qb !== false ? abs($qb[7] - $qb[1]) : $px(8);
            imagettftext(
                $big,
                $qPt,
                0,
                (int) round($px($x + 8) - $qw / 2),
                (int) round($px($iy + 8) + $qh / 2),
                $cWhite,
                $this->bold,
                '?'
            );
        } elseif ($type === self::TYPE_TOPIC) {
            // Speech bubble icon
            $this->rrect($big, $px($x + 1), $px($iy + 2), $px(14), $px(10.5), $px(3), $cAccent);
            imagefilledpolygon($big, [
                $px($x + 4), $px($iy + 12),
                $px($x + 8), $px($iy + 12),
                $px($x + 3.5), $px($iy + 15.2),
            ], $cAccent);
            imagefilledrectangle($big, $px($x + 3.5), $px($iy + 5.2), $px($x + 12.5) - 1, $px($iy + 6.7) - 1, $cWhite);
            imagefilledrectangle($big, $px($x + 3.5), $px($iy + 8.3), $px($x + 9.5) - 1, $px($iy + 9.8) - 1, $cWhite);
        } else {
            // Document/article icon for Blog
            $this->rrect($big, $px($x + 2), $px($iy + 1), $px(12), $px(14), $px(2), $cAccent);
            imagefilledrectangle($big, $px($x + 4.5), $px($iy + 4.5), $px($x + 11.5) - 1, $px($iy + 6) - 1, $cWhite);
            imagefilledrectangle($big, $px($x + 4.5), $px($iy + 7.5), $px($x + 11.5) - 1, $px($iy + 9) - 1, $cWhite);
            imagefilledrectangle($big, $px($x + 4.5), $px($iy + 10.5), $px($x + 9) - 1, $px($iy + 12) - 1, $cWhite);
        }
        $x += self::ICON + self::GAP;

        // Prefix + Title
        if ($prefix !== '') {
            imagettftext($big, $this->pt(self::FONT_PX), 0, $px($x), $baseline, $cAccent, $this->bold, $prefix);
            $x += $prefixW + 5.0;
        }
        imagettftext($big, $this->pt(self::FONT_PX), 0, $px($x), $baseline, $cText, $this->regular, $title);
        $x += $titleW;

        // Right-side tinted metric pill
        if ($badge !== '') {
            $x += self::GAP;
            $bh = 20.0;
            $by = ($H - $bh) / 2;
            $this->rrect($big, $px($x), $px($by), $px($badgePillW), $px($bh), $px($bh / 2), $cTint);

            $bPt = $this->pt(self::BADGE_FONT_PX);
            $bbb = imagettfbbox($bPt, 0, $this->bold, 'H');
            $bCapH = $bbb !== false ? abs($bbb[7] - $bbb[1]) : $px(8);
            $bBase = (int) round(($H * $S + $bCapH) / 2);
            imagettftext($big, $bPt, 0, $px($x + $badgePadX), $bBase, $cAccent, $this->bold, $badge);
        }

        // Downsample 4x -> 2x retina PNG
        $out = imagecreatetruecolor($W * self::OUT, $H * self::OUT);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
        imagecopyresampled($out, $big, 0, 0, 0, 0, $W * self::OUT, $H * self::OUT, $W * $S, $H * $S);

        $tmp = $dest . '.tmp';
        $ok = imagepng($out, $tmp, 9);
        unset($big, $out);

        if (!$ok) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot write widget PNG: ' . $tmp);
        }

        rename($tmp, $dest);
    }

    private function rrect(\GdImage $img, int $x, int $y, int $w, int $h, int $r, int $c): void
    {
        $r = max(0, min($r, intdiv(min($w, $h), 2)));
        $x2 = $x + $w - 1;
        $y2 = $y + $h - 1;
        imagefilledrectangle($img, $x + $r, $y, $x2 - $r, $y2, $c);
        imagefilledrectangle($img, $x, $y + $r, $x2, $y2 - $r, $c);
        imagefilledellipse($img, $x + $r, $y + $r, $r * 2, $r * 2, $c);
        imagefilledellipse($img, $x2 - $r, $y + $r, $r * 2, $r * 2, $c);
        imagefilledellipse($img, $x + $r, $y2 - $r, $r * 2, $r * 2, $c);
        imagefilledellipse($img, $x2 - $r, $y2 - $r, $r * 2, $r * 2, $c);
    }

    private function pt(int $fontPx): float
    {
        return $fontPx * self::S * 0.75;
    }

    private function tw(string $font, string $text, int $fontPx): float
    {
        $b = imagettfbbox($this->pt($fontPx), 0, $font, $text);
        return $b === false ? 0.0 : ($b[2] - $b[0]) / self::S;
    }

    private function fit(string $font, string $text, float $maxW, int $fontPx): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));
        if ($text === '' || $this->tw($font, $text, $fontPx) <= $maxW) {
            return $text;
        }
        $ellipsis = '…';
        $len = mb_strlen($text, 'UTF-8');
        while ($len > 1) {
            $len--;
            $candidate = rtrim(mb_substr($text, 0, $len, 'UTF-8')) . $ellipsis;
            if ($this->tw($font, $candidate, $fontPx) <= $maxW) {
                return $candidate;
            }
        }
        return $ellipsis;
    }

    private function loadLogo(?string $logoPath): ?\GdImage
    {
        if ($logoPath === null || !is_file($logoPath)) {
            return null;
        }
        $img = @imagecreatefrompng($logoPath);
        return $img instanceof \GdImage ? $img : null;
    }
}
