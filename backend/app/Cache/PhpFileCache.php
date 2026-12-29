<?php
declare(strict_types=1);

namespace JH\Cache;

use Symfony\Component\VarExporter\VarExporter;

/**
 * Atomic, OPcache-friendly PHP array/data cache writer backed by symfony/var-exporter.
 */
final class PhpFileCache
{
    public static function write(string $path, mixed $data, string $tmpPrefix = 'phpcache_', int $mode = 0640): bool
    {
        $dir = \dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }

        try {
            $exported = VarExporter::export($data);
        } catch (\Throwable) {
            $exported = var_export($data, true);
        }

        $tmp = @tempnam($dir, $tmpPrefix);
        if ($tmp === false) {
            return false;
        }

        $content = "<?php\nreturn " . $exported . ";\n";
        if (@file_put_contents($tmp, $content, LOCK_EX) === false) {
            @unlink($tmp);
            return false;
        }
        @chmod($tmp, $mode);

        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }

        if (\function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }

        return true;
    }
}
