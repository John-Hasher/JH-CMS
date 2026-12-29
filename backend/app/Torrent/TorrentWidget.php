<?php
declare(strict_types=1);
namespace JH\Torrent;

/**
 * Draws the torrent widget as a PNG with GD (no browser needed) and caches it on disk.
 * Cache file name: t{id}-{version}.png. A new version means a new file,
 * and older versions of the same torrent are deleted.
 *
 * Requires: PHP GD extension with FreeType (imagettftext) and a .ttf font.
 * Drawing is done at 4x and downsampled to a 2x (retina) PNG for smooth edges.
 */
final class TorrentWidget
{
    public const int LAYOUT_VER = 2;

    private const S          = 4;     // internal supersampling factor
    private const OUT        = 2;     // output pixel density
    private const H          = 34;    // widget height in CSS px
    private const FONT_PX    = 14;
    private const PAD_X      = 14;
    private const GAP        = 8;
    private const LOGO       = 20;    // site logo box
    private const DIVIDER_W  = 1;     // vertical divider between brand and torrent info
    private const ICON       = 16;    // download icon box
    private const BADGE      = 14;    // seed/leech square
    private const MAX_SITE_W = 120;   // site name is cut with an ellipsis beyond this
    private const MAX_NAME_W = 320;   // name is cut with an ellipsis beyond this

    private string $regular;
    private string $bold;

    /**
     * @param string      $fontRegular path to the .ttf used for the name
     * @param string|null $fontBold    path to the .ttf used for prefix and numbers (defaults to $fontRegular)
     */
    public function __construct(
        private string $cacheDir,
        string $fontRegular,
        ?string $fontBold = null,
    )
    {
        if (!extension_loaded('gd') || !function_exists('imagettftext')) {
            throw new \RuntimeException('PHP GD with FreeType support is required.');
        }
        if (!is_dir($this->cacheDir) && !mkdir($this->cacheDir, 0755, true) && !is_dir($this->cacheDir)) {
            throw new \RuntimeException('Cannot create cache dir: ' . $this->cacheDir);
        }
        $this->regular = $fontRegular;
        $this->bold    = $fontBold ?? $fontRegular;
        foreach (array_unique([$this->regular, $this->bold]) as $f) {
            if (!is_file($f)) {
                throw new \RuntimeException('Font not found: ' . $f);
            }
        }
    }

    /**
     * Returns the path of the cached PNG, drawing it first if needed.
     *
     * @param array{prefix:string,name:string,seed:int,leech:int,site_name?:string,site_logo?:?string} $data plain text, NOT html-escaped
     */
    public function file(int $id, int $version, array $data): string
    {
        $siteName = trim((string) ($data['site_name'] ?? ''));
        $logoPath = isset($data['site_logo']) && is_string($data['site_logo']) ? $data['site_logo'] : null;
        $logoMtime = ($logoPath !== null && is_file($logoPath)) ? (@filemtime($logoPath) ?: 0) : 0;
        $brandKey = substr(md5(self::LAYOUT_VER . '|' . $siteName . '|' . $logoMtime), 0, 8);
        $file = "{$this->cacheDir}/t{$id}-{$version}-{$brandKey}.png";
        if (is_file($file)) {
            return $file;
        }

        $lock = fopen("{$this->cacheDir}/t{$id}.lock", 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open lock file');
        }
        flock($lock, LOCK_EX);
        try {
            if (!is_file($file)) {   // another process may have finished while we waited
                $this->draw($data, $file);

                foreach (glob("{$this->cacheDir}/t{$id}-*.png") ?: [] as $old) {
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

    // ------------------------------------------------------------------

    private function draw(array $d, string $dest): void
    {
        $S  = self::S;
        $H  = self::H;
        $px = fn(float $v): int => (int) round($v * $S);

        $prefix = (string) $d['prefix'];
        $name   = $this->fit($this->regular, (string) $d['name'], self::MAX_NAME_W);
        $seed   = (string) (int) $d['seed'];
        $leech  = (string) (int) $d['leech'];

        $rawSite  = trim((string) ($d['site_name'] ?? ''));
        $siteName = $rawSite === '' ? '' : $this->fit($this->bold, $rawSite, self::MAX_SITE_W);
        $logoImg  = $this->loadLogo(isset($d['site_logo']) && is_string($d['site_logo']) ? $d['site_logo'] : null);
        $hasBrand = $logoImg !== null || $siteName !== '';

        // ---- layout (CSS px) ----
        $siteW   = $siteName === '' ? 0.0 : $this->tw($this->bold, $siteName);
        $prefixW = $prefix === '' ? 0.0 : $this->tw($this->bold, $prefix);
        $nameW   = $this->tw($this->regular, $name);
        $seedW   = $this->tw($this->bold, $seed);
        $leechW  = $this->tw($this->bold, $leech);

        $brandW = 0.0;
        if ($logoImg !== null) {
            $brandW += self::LOGO;
        }
        if ($logoImg !== null && $siteName !== '') {
            $brandW += 5;
        }
        if ($siteName !== '') {
            $brandW += $siteW;
        }
        if ($hasBrand) {
            $brandW += self::GAP + self::DIVIDER_W + self::GAP;
        }

        $total = self::PAD_X + $brandW
               + self::ICON + self::GAP
               + ($prefixW > 0 ? $prefixW + 5 : 0)
               + $nameW + self::GAP
               + self::BADGE + 4 + $seedW + self::GAP
               + self::BADGE + 4 + $leechW
               + self::PAD_X;
        $W = (int) ceil($total);

        // ---- canvas ----
        $big = imagecreatetruecolor($W * $S, $H * $S);
        imagealphablending($big, false);
        imagefill($big, 0, 0, imagecolorallocatealpha($big, 255, 255, 255, 127));
        imagealphablending($big, true);

        $cBorder = imagecolorallocate($big, 0xDE, 0xE2, 0xE6);
        $cFill   = imagecolorallocate($big, 0xFF, 0xFF, 0xFF);
        $cBrand  = imagecolorallocate($big, 0x0D, 0x6E, 0xFD);
        $cText   = imagecolorallocate($big, 0x21, 0x25, 0x29);
        $cIcon   = imagecolorallocate($big, 0x6C, 0x75, 0x7D);
        $cGreen  = imagecolorallocate($big, 0x19, 0x87, 0x54);
        $cRed    = imagecolorallocate($big, 0xDC, 0x35, 0x45);
        $cWhite  = imagecolorallocate($big, 0xFF, 0xFF, 0xFF);

        // ---- pill ----
        $this->rrect($big, 0, 0, $W * $S, $H * $S, intdiv($H * $S, 2), $cBorder);
        $this->rrect($big, $S, $S, ($W - 2) * $S, ($H - 2) * $S, intdiv(($H - 2) * $S, 2), $cFill);

        // text baseline: vertically centre capital letters
        $bb       = imagettfbbox($this->pt(), 0, $this->regular, 'H');
        $capH     = abs($bb[7] - $bb[1]);
        $baseline = (int) round(($H * $S + $capH) / 2);

        $x = (float) self::PAD_X;

        // ---- site brand (logo + name + divider) ----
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
                $x += 5;
            }
        }
        if ($siteName !== '') {
            imagettftext($big, $this->pt(), 0, $px($x), $baseline, $cBrand, $this->bold, $siteName);
            $x += $siteW;
        }
        if ($hasBrand) {
            $x += self::GAP;
            $divH = 18;
            $divY = ($H - $divH) / 2;
            imagefilledrectangle($big, $px($x), $px($divY), $px($x + self::DIVIDER_W) - 1, $px($divY + $divH) - 1, $cBorder);
            $x += self::DIVIDER_W + self::GAP;
        }

        // ---- download icon (16x16 box) ----
        $iy = ($H - self::ICON) / 2;
        $ox = $x;
        $r  = fn(float $x1, float $y1, float $x2, float $y2) =>
            imagefilledrectangle($big, $px($ox + $x1), $px($iy + $y1), $px($ox + $x2) - 1, $px($iy + $y2) - 1, $cIcon);
        $r(7, 1, 9, 8);                                    // shaft
        imagefilledpolygon($big, [                         // arrow head
            $px($ox + 3.5), $px($iy + 7),
            $px($ox + 12.5), $px($iy + 7),
            $px($ox + 8), $px($iy + 12),
        ], $cIcon);
        $r(1, 13, 15, 15);                                 // tray bottom
        $r(1, 10, 3, 15);                                  // tray left
        $r(13, 10, 15, 15);                                // tray right
        $x += self::ICON + self::GAP;

        // ---- text ----
        if ($prefix !== '') {
            imagettftext($big, $this->pt(), 0, $px($x), $baseline, $cText, $this->bold, $prefix);
            $x += $prefixW + 5;
        }
        imagettftext($big, $this->pt(), 0, $px($x), $baseline, $cText, $this->regular, $name);
        $x += $nameW + self::GAP;

        // ---- seed badge (green, up triangle) ----
        $by = ($H - self::BADGE) / 2;
        $this->rrect($big, $px($x), $px($by), $px(self::BADGE), $px(self::BADGE), $px(2.5), $cGreen);
        imagefilledpolygon($big, [
            $px($x + 3), $px($by + 9.5),
            $px($x + 11), $px($by + 9.5),
            $px($x + 7), $px($by + 4.5),
        ], $cWhite);
        $x += self::BADGE + 4;
        imagettftext($big, $this->pt(), 0, $px($x), $baseline, $cGreen, $this->bold, $seed);
        $x += $seedW + self::GAP;

        // ---- leech badge (red, down triangle) ----
        $this->rrect($big, $px($x), $px($by), $px(self::BADGE), $px(self::BADGE), $px(2.5), $cRed);
        imagefilledpolygon($big, [
            $px($x + 3), $px($by + 4.5),
            $px($x + 11), $px($by + 4.5),
            $px($x + 7), $px($by + 9.5),
        ], $cWhite);
        $x += self::BADGE + 4;
        imagettftext($big, $this->pt(), 0, $px($x), $baseline, $cRed, $this->bold, $leech);

        // ---- downsample to output density ----
        $out = imagecreatetruecolor($W * self::OUT, $H * self::OUT);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, 255, 255, 255, 127));
        imagecopyresampled($out, $big, 0, 0, 0, 0, $W * self::OUT, $H * self::OUT, $W * $S, $H * $S);

        $tmp = $dest . '.tmp';
        $ok  = imagepng($out, $tmp, 9);
        unset($big, $out);   // GdImage objects are freed automatically

        if (!$ok) {
            @unlink($tmp);
            throw new \RuntimeException('Cannot write PNG: ' . $tmp);
        }

        rename($tmp, $dest);   // atomic publish
    }

    /** Filled rounded rectangle. x/y/w/h/r are in internal (4x) pixels. */
    private function rrect(\GdImage $img, int $x, int $y, int $w, int $h, int $r, int $c): void
    {
        $r  = max(0, min($r, intdiv(min($w, $h), 2)));
        $x2 = $x + $w - 1;
        $y2 = $y + $h - 1;
        imagefilledrectangle($img, $x + $r, $y, $x2 - $r, $y2, $c);
        imagefilledrectangle($img, $x, $y + $r, $x2, $y2 - $r, $c);
        imagefilledellipse($img, $x + $r,  $y + $r,  $r * 2, $r * 2, $c);
        imagefilledellipse($img, $x2 - $r, $y + $r,  $r * 2, $r * 2, $c);
        imagefilledellipse($img, $x + $r,  $y2 - $r, $r * 2, $r * 2, $c);
        imagefilledellipse($img, $x2 - $r, $y2 - $r, $r * 2, $r * 2, $c);
    }

    /** GD sizes are in points (96 dpi), so convert from pixels. */
    private function pt(): float
    {
        return self::FONT_PX * self::S * 0.75;
    }

    /** Text width in CSS px. */
    private function tw(string $font, string $text): float
    {
        $b = imagettfbbox($this->pt(), 0, $font, $text);
        return $b === false ? 0.0 : ($b[2] - $b[0]) / self::S;
    }

    /** Cut the text with an ellipsis if it is wider than $maxWidth. */
    private function fit(string $font, string $text, float $maxWidth = self::MAX_NAME_W): string
    {
        if ($this->tw($font, $text) <= $maxWidth) {
            return $text;
        }
        while (mb_strlen($text) > 1) {
            $text = mb_substr($text, 0, -1);
            if ($this->tw($font, $text . '…') <= $maxWidth) {
                break;
            }
        }
        return $text . '…';
    }

    /** Load site logo image for compositing inside the widget pill. */
    private function loadLogo(?string $path): ?\GdImage
    {
        if ($path === null || $path === '' || !is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        if ($raw === false || $raw === '') {
            return null;
        }
        $img = @imagecreatefromstring($raw);
        return $img instanceof \GdImage ? $img : null;
    }
}
