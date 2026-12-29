<?php
declare(strict_types=1);

namespace JH\Security;

use JH\Common\Config;
use JH\Log;

/**
 * Lightweight malware/payload scanner for uploaded files.
 *  - Detects embedded PHP tags inside image payloads (defense-in-depth for animated GIFs).
 *  - Optionally streams files to ClamAV clamd (zINSTREAM) when `clamav_enabled` is true.
 */
final class UploadScanner
{
    /**
     * @return array{safe: bool, reason: ?string}
     */
    public static function scanFile(string $path, bool $isImage = false): array
    {
        if ($path === '' || !is_file($path) || !is_readable($path)) {
            return ['safe' => false, 'reason' => 'Uploaded file is unreadable.'];
        }

        if ($isImage && self::containsPhpTag($path)) {
            return ['safe' => false, 'reason' => 'Image contains disallowed executable script tags.'];
        }

        $cfg = Config::siteConfig();
        if (!empty($cfg['clamav_enabled'])) {
            $socket = trim((string) ($cfg['clamav_socket'] ?? '/run/clamav/clamd.ctl'));
            if ($socket !== '') {
                return self::scanWithClamAv($path, $socket);
            }
        }

        return ['safe' => true, 'reason' => null];
    }

    public static function containsPhpTag(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if (!\is_resource($handle)) {
            return false;
        }
        $prev = '';
        $found = false;
        while (!feof($handle)) {
            $chunk = fread($handle, 65536);
            if (!\is_string($chunk) || $chunk === '') {
                break;
            }
            $buf = $prev . $chunk;
            if (preg_match('/<\?(?:php|=|\s)/i', $buf) === 1) {
                $found = true;
                break;
            }
            $prev = substr($buf, -8);
        }
        fclose($handle);
        return $found;
    }

    /**
     * Stream a file to clamd using zINSTREAM.
     *
     * @return array{safe: bool, reason: ?string}
     */
    public static function scanWithClamAv(string $path, string $socket): array
    {
        $target = (str_starts_with($socket, 'unix://') || str_starts_with($socket, 'tcp://'))
            ? $socket
            : (str_starts_with($socket, '/') ? 'unix://' . $socket : 'tcp://' . $socket);

        $errno = 0;
        $errstr = '';
        $fp = @stream_socket_client($target, $errno, $errstr, 2.0);
        if (!\is_resource($fp)) {
            Log::shared()->warning('security', 'ClamAV daemon unreachable; skipping AV scan', [
                'socket' => $socket,
                'errno'  => $errno,
                'error'  => $errstr,
            ]);
            return ['safe' => true, 'reason' => null];
        }

        stream_set_timeout($fp, 5);
        $handle = @fopen($path, 'rb');
        if (!\is_resource($handle)) {
            fclose($fp);
            return ['safe' => false, 'reason' => 'Uploaded file could not be opened for scanning.'];
        }

        try {
            fwrite($fp, "zINSTREAM\0");
            while (!feof($handle)) {
                $chunk = fread($handle, 65536);
                if (!\is_string($chunk) || $chunk === '') {
                    break;
                }
                fwrite($fp, pack('N', \strlen($chunk)) . $chunk);
            }
            fwrite($fp, pack('N', 0));
            $reply = trim((string) fgets($fp, 1024));
        } finally {
            fclose($handle);
            fclose($fp);
        }

        if ($reply !== '' && str_contains(strtoupper($reply), 'FOUND')) {
            Log::shared()->warning('security', 'ClamAV flagged uploaded file', [
                'reply' => $reply,
            ]);
            return ['safe' => false, 'reason' => 'Upload rejected by malware scanner.'];
        }

        return ['safe' => true, 'reason' => null];
    }
}
