<?php
declare(strict_types=1);

namespace JH\Torrent;

/**
 * Extracts structured release quality metadata (resolution, HDR, source, codec, audio, episode)
 * from torrent release names for table pills and clickable search facet chips.
 */
final class ReleaseNameParser
{
    /** @var array<string, string> */
    private const array PATTERNS = [
        '/\b(2160p|4K|UHD)\b/i'                => '4K',
        '/\b(1080p)\b/i'                       => '1080p',
        '/\b(720p)\b/i'                        => '720p',
        '/\b(480p)\b/i'                        => '480p',
        '/\b(Dolby\.?Vision|DoVi|DV)\b/i'      => 'DV',
        '/\b(HDR10\+(?=\W|$))/i'                => 'HDR10+',
        '/\b(HDR10|HDR)\b/i'                   => 'HDR',
        '/\b(REMUX)\b/i'                       => 'REMUX',
        '/\b(BluRay|Blu-Ray|BDRip)\b/i'        => 'BluRay',
        '/\b(WEB-DL|WEBRip|WEB)\b/i'           => 'WEB-DL',
        '/\b(HDTV)\b/i'                        => 'HDTV',
        '/\b(AV1)\b/i'                         => 'AV1',
        '/\b(x265|H\.?265|HEVC)\b/i'           => 'HEVC',
        '/\b(x264|H\.?264|AVC)\b/i'            => 'x264',
        '/\b(Atmos)\b/i'                       => 'Atmos',
        '/\b(TrueHD)\b/i'                      => 'TrueHD',
        '/\b(DTS-HD(?:\.?MA)?)\b/i'            => 'DTS-HD',
        '/\b(DDP5?\.?1?|E-?AC-?3)\b/i'         => 'DDP',
        '/\b(FLAC)\b/i'                        => 'FLAC',
    ];

    /** @var list<array{label: string, token: string}> */
    private const array QUICK_FACETS = [
        ['label' => '4K / 2160p', 'token' => '2160p'],
        ['label' => '1080p',      'token' => '1080p'],
        ['label' => 'HDR',        'token' => 'HDR'],
        ['label' => 'HEVC',       'token' => 'x265'],
        ['label' => 'AV1',        'token' => 'AV1'],
        ['label' => 'BluRay',     'token' => 'BluRay'],
        ['label' => 'WEB-DL',     'token' => 'WEB-DL'],
        ['label' => 'REMUX',      'token' => 'REMUX'],
        ['label' => 'Atmos',      'token' => 'Atmos'],
    ];

    /**
     * @return array{tags: list<string>, episode: ?string}
     */
    public static function parse(string $title): array
    {
        $tags = [];
        foreach (self::PATTERNS as $regex => $label) {
            if (preg_match($regex, $title) === 1 && !\in_array($label, $tags, true)) {
                $tags[] = $label;
            }
        }

        $episode = null;
        if (preg_match('/\b(S\d{1,2}E\d{1,3}|S\d{1,2})\b/i', $title, $m) === 1) {
            $episode = strtoupper($m[1]);
        }

        return ['tags' => $tags, 'episode' => $episode];
    }

    /**
     * @return list<string>
     */
    public static function pills(string $title, int $max = 4): array
    {
        $parsed = self::parse($title);
        $list = $parsed['tags'];
        if ($parsed['episode'] !== null && \count($list) < $max) {
            $list[] = $parsed['episode'];
        }
        return \array_slice($list, 0, max(1, $max));
    }

    /**
     * @return list<array{label: string, token: string}>
     */
    public static function quickFacets(): array
    {
        return self::QUICK_FACETS;
    }
}
