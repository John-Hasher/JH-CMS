<?php
declare(strict_types=1);

namespace JH\Torrent;

use Mhor\MediaInfo\MediaInfo;

/**
 * Parses MediaInfo / BDInfo logs and CP437 NFO files into structured technical specs and UI badges.
 */
final class MediaInfoParser
{
    private const int MAX_LENGTH = 262144;

    /**
     * Parses raw MediaInfo/BDInfo/NFO text (with CP437 -> UTF-8 conversion for classic NFO art).
     *
     * @return array{
     *     badges: list<array{label: string, icon: string, theme: string}>,
     *     specs: array<string, string>,
     *     isNfo: bool,
     *     text: string
     * }
     */
    public static function parse(string $raw): array
    {
        $text = self::normalizeText($raw);
        if ($text === '') {
            return ['badges' => [], 'specs' => [], 'isNfo' => false, 'text' => ''];
        }

        $isNfo = (bool) preg_match('/[\x{2500}-\x{259F}]/u', $text)
            || (!preg_match('/^(?:General|Video|Audio)\b\s*$/im', $text) && preg_match('/^[ \t]*[\|=*+#-]{5,}/m', $text));

        $badges = [];
        $specs = [];

        // Extract top MediaInfo key-value metadata if structured blocks exist
        $container = self::matchField($text, ['Format', 'Container']);
        $duration  = self::matchField($text, ['Duration']);
        $bitrate   = self::matchField($text, ['Overall bit rate', 'Overall Bitrate']);
        $width     = self::matchIntField($text, ['Width']);
        $height    = self::matchIntField($text, ['Height']);
        $hdrFmt    = self::matchField($text, ['HDR format', 'Transfer characteristics']);
        $audioFmt  = self::matchSectionField($text, 'Audio', ['Format', 'Codec ID', 'Commercial name']);
        $channels  = self::matchSectionField($text, 'Audio', ['Channel\(s\)', 'Channels']);
        $videoFmt  = self::matchSectionField($text, 'Video', ['Format', 'Writing library']);

        if ($container !== '') {
            $specs['Container'] = $container;
        }
        if ($duration !== '') {
            $specs['Duration'] = $duration;
        }
        if ($bitrate !== '') {
            $specs['Overall Bitrate'] = $bitrate;
        }

        // Resolution badge
        $resBadge = self::detectResolution($text, $width, $height);
        if ($resBadge !== null) {
            $badges[] = ['label' => $resBadge, 'icon' => 'bi-badge-hd-fill', 'theme' => 'theme-primary'];
            if ($width > 0 && $height > 0) {
                $specs['Video'] = trim($resBadge . ' (' . $width . 'x' . $height . ')' . ($videoFmt !== '' ? ' · ' . $videoFmt : ''));
            }
        } elseif ($videoFmt !== '') {
            $specs['Video'] = $videoFmt;
        }

        // Video codec badge
        $vCodec = self::detectVideoCodec($videoFmt . "\n" . $text);
        if ($vCodec !== null) {
            $badges[] = ['label' => $vCodec, 'icon' => 'bi-film', 'theme' => 'theme-info'];
        }

        // HDR badge
        $hdr = self::detectHdr($hdrFmt . "\n" . $text);
        if ($hdr !== null) {
            $badges[] = ['label' => $hdr, 'icon' => 'bi-brightness-high-fill', 'theme' => 'theme-warning'];
        }

        // Audio badge
        $audio = self::detectAudio($audioFmt . "\n" . $text, $channels);
        if ($audio !== null) {
            $badges[] = ['label' => $audio, 'icon' => 'bi-volume-up-fill', 'theme' => 'theme-success'];
            $specs['Audio'] = $audio . ($channels !== '' ? ' (' . $channels . ')' : '');
        } elseif ($audioFmt !== '') {
            $specs['Audio'] = $audioFmt . ($channels !== '' ? ' (' . $channels . ')' : '');
        }

        // Subtitles count / languages
        if (preg_match_all('/^Text(?:\s*#\d+)?\s*$/im', $text, $subMatches) > 0) {
            $cnt = count($subMatches[0]);
            $badges[] = ['label' => $cnt > 1 ? "Subtitles ({$cnt})" : 'Subtitles', 'icon' => 'bi-badge-cc-fill', 'theme' => 'theme-secondary'];
            $specs['Subtitles'] = $cnt . ' track' . ($cnt === 1 ? '' : 's');
        } elseif (preg_match('/^\s*Subtitles?\s*[:=]\s*([^\r\n]+)/im', $text, $m)) {
            $badges[] = ['label' => 'Subtitles', 'icon' => 'bi-badge-cc-fill', 'theme' => 'theme-secondary'];
            $specs['Subtitles'] = trim($m[1]);
        }

        return [
            'badges' => $badges,
            'specs'  => $specs,
            'isNfo'  => $isNfo,
            'text'   => $text,
        ];
    }

    /**
     * Converts raw uploaded/pasted MediaInfo/NFO content to clean UTF-8 (decoding CP437 NFOs when needed).
     */
    public static function normalizeText(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        if (\strlen($raw) > self::MAX_LENGTH) {
            $raw = substr($raw, 0, self::MAX_LENGTH);
        }

        // Check if input is legacy CP437/DOS NFO bytes (non-UTF-8 OR DOS high-bit box drawing)
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @iconv('CP437', 'UTF-8//IGNORE', $raw);
            if (\is_string($converted) && $converted !== '') {
                $raw = $converted;
            } else {
                $raw = mb_convert_encoding($raw, 'UTF-8', 'CP850,Windows-1252,ISO-8859-1');
            }
        }

        $raw = str_replace(["\r\n", "\r"], "\n", $raw);
        $raw = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $raw) ?? $raw;
        return trim($raw);
    }

    /**
     * Inspects a local media file with mhor/php-mediainfo when the system `mediainfo` CLI binary is available.
     *
     * @return array<string, mixed>|null
     */
    public static function inspectLocalFile(string $filePath): ?array
    {
        if (!is_file($filePath)) {
            return null;
        }
        try {
            $mi = new MediaInfo();
            $container = $mi->getInfo($filePath);
            $videos = $container->getVideos();
            $audios = $container->getAudios();
            $subtitles = $container->getSubtitles();
            $general = $container->getGeneral();

            return [
                'format'    => $general?->get('format')?->getFullName() ?? null,
                'videos'    => count($videos),
                'audios'    => count($audios),
                'subtitles' => count($subtitles),
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    private static function matchField(string $text, array $labels): string
    {
        foreach ($labels as $label) {
            if (preg_match('/^\s*' . preg_quote($label, '/') . '\s*:\s*([^\r\n]+)/im', $text, $m)) {
                return trim($m[1]);
            }
        }
        return '';
    }

    private static function matchIntField(string $text, array $labels): int
    {
        $val = self::matchField($text, $labels);
        if ($val === '') {
            return 0;
        }
        $digits = preg_replace('/[^\d]/', '', $val);
        return $digits !== '' ? (int) $digits : 0;
    }

    private static function matchSectionField(string $text, string $section, array $fieldPatterns): string
    {
        if (!preg_match('/(?:^|\n)' . preg_quote($section, '/') . '(?:\s*#\d+)?\s*\n([\s\S]{1,1800}?)(?:\n\s*\n|$)/i', $text, $sec)) {
            return '';
        }
        $block = $sec[1];
        foreach ($fieldPatterns as $pat) {
            if (preg_match('/^\s*' . $pat . '\s*:\s*([^\r\n]+)/im', $block, $m)) {
                return trim($m[1]);
            }
        }
        return '';
    }

    private static function detectResolution(string $text, int $width, int $height): ?string
    {
        if ($width >= 3800 || $height >= 2100 || preg_match('/\b(2160p|4K|UHD)\b/i', $text)) {
            return '2160p 4K';
        }
        if ($width >= 2500 || $height >= 1400 || preg_match('/\b1440p\b/i', $text)) {
            return '1440p';
        }
        if ($width >= 1900 || $height >= 1000 || preg_match('/\b1080[pi]\b/i', $text)) {
            return '1080p';
        }
        if ($width >= 1200 || $height >= 700 || preg_match('/\b720p\b/i', $text)) {
            return '720p';
        }
        if ($height >= 540 || preg_match('/\b576[pi]\b/i', $text)) {
            return '576p';
        }
        if ($height >= 400 || preg_match('/\b480[pi]\b/i', $text)) {
            return '480p';
        }
        return null;
    }

    private static function detectVideoCodec(string $haystack): ?string
    {
        if (preg_match('/\b(AV1|AOMedia Video 1)\b/i', $haystack)) {
            return 'AV1';
        }
        if (preg_match('/\b(HEVC|H\.?265|x265)\b/i', $haystack)) {
            return 'HEVC';
        }
        if (preg_match('/\b(AVC|H\.?264|x264)\b/i', $haystack)) {
            return 'H.264';
        }
        if (preg_match('/\bVP9\b/i', $haystack)) {
            return 'VP9';
        }
        if (preg_match('/\bVC-?1\b/i', $haystack)) {
            return 'VC-1';
        }
        return null;
    }

    private static function detectHdr(string $haystack): ?string
    {
        if (preg_match('/\b(Dolby\s*Vision|DV\b.*HDR)/i', $haystack)) {
            return 'Dolby Vision';
        }
        if (preg_match('/\bHDR10\+/i', $haystack)) {
            return 'HDR10+';
        }
        if (preg_match('/\b(HDR10|SMPTE ST 2086|PQ)\b/i', $haystack)) {
            return 'HDR10';
        }
        if (preg_match('/\bHLG\b/i', $haystack)) {
            return 'HLG';
        }
        return null;
    }

    private static function detectAudio(string $haystack, string $channels): ?string
    {
        $base = null;
        if (preg_match('/\b(Dolby\s*Atmos|JOC|MLP FBA 16-ch)\b/i', $haystack)) {
            $base = 'Dolby Atmos';
        } elseif (preg_match('/\bTrueHD\b/i', $haystack)) {
            $base = 'TrueHD';
        } elseif (preg_match('/\b(DTS-HD(?:\s*Master\s*Audio|\s*MA)?|DTS:X)\b/i', $haystack, $m)) {
            $base = stripos($m[0], 'DTS:X') !== false ? 'DTS:X' : 'DTS-HD MA';
        } elseif (preg_match('/\b(E-?AC-?3|DD\+|Dolby Digital Plus)\b/i', $haystack)) {
            $base = 'DD+';
        } elseif (preg_match('/\b(AC-?3|DD5\.1|Dolby Digital)\b/i', $haystack)) {
            $base = 'AC-3';
        } elseif (preg_match('/\bFLAC\b/i', $haystack)) {
            $base = 'FLAC';
        } elseif (preg_match('/\bOpus\b/i', $haystack)) {
            $base = 'Opus';
        } elseif (preg_match('/\bAAC\b/i', $haystack)) {
            $base = 'AAC';
        }

        if ($base === null) {
            return null;
        }
        if (preg_match('/\b8\s*channel/i', $channels) || preg_match('/7\.1/', $channels)) {
            return $base . ' 7.1';
        }
        if (preg_match('/\b6\s*channel/i', $channels) || preg_match('/5\.1/', $channels)) {
            return $base . ' 5.1';
        }
        return $base;
    }
}
