<?php
declare(strict_types=1);

namespace JH\Common;

use Jfcherng\Diff\DiffHelper;

/**
 * Generates clean HTML diffs for audit logs, configuration changes, and content revisions.
 */
final class DiffRenderer
{
    public static function html(string $old, string $new, string $renderer = 'Combined'): string
    {
        if ($old === $new) {
            return '';
        }
        try {
            return DiffHelper::calculate(
                $old,
                $new,
                $renderer,
                ['context' => 3, 'ignoreWhitespace' => false],
                ['detailLevel' => 'word']
            );
        } catch (\Throwable) {
            return '';
        }
    }

    /**
     * Renders an HTML diff when a staff_audit details JSON object contains old/new or before/after values.
     */
    public static function fromAuditDetails(mixed $decoded): string
    {
        if (!\is_array($decoded)) {
            return '';
        }

        if (array_key_exists('before', $decoded) && array_key_exists('after', $decoded)) {
            return self::html(
                self::stringify($decoded['before']),
                self::stringify($decoded['after'])
            );
        }

        if (array_key_exists('old', $decoded) && array_key_exists('new', $decoded)) {
            return self::html(
                self::stringify($decoded['old']),
                self::stringify($decoded['new'])
            );
        }

        if (isset($decoded['changes']) && \is_array($decoded['changes'])) {
            $oldLines = [];
            $newLines = [];
            foreach ($decoded['changes'] as $k => $change) {
                if (\is_array($change) && (array_key_exists('old', $change) || array_key_exists('before', $change))) {
                    $o = $change['old'] ?? $change['before'] ?? '';
                    $n = $change['new'] ?? $change['after'] ?? '';
                    $oldLines[] = $k . ': ' . self::stringify($o);
                    $newLines[] = $k . ': ' . self::stringify($n);
                }
            }
            if ($oldLines !== [] || $newLines !== []) {
                return self::html(implode("\n", $oldLines), implode("\n", $newLines));
            }
        }

        return '';
    }

    private static function stringify(mixed $value): string
    {
        if (\is_string($value)) {
            return $value;
        }
        if (\is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if ($value === null) {
            return 'null';
        }
        if (\is_scalar($value)) {
            return (string) $value;
        }
        $json = json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json !== false ? $json : '';
    }
}
