<?php
declare(strict_types=1);

namespace JH\Staff\Panel;

/** What a section hands back to the panel. */
final class Result
{
    private function __construct(
        public readonly string $kind,            // view | redirect | notfound
        public readonly string $target = '',     // template (relative to staff/) or URL
        public readonly array $data = [],
        public readonly ?string $message = null,
        public readonly string $type = 'success',
    )
    {
    }

    /** Render a template, e.g. 'sections/roles.latte' (path is relative to staff/panel.latte) */
    public static function view(string $template, array $data = []): self
    {
        return new self('view', $template, $data);
    }

    /** Redirect (303) with an optional flash message. Use only URLs built by your own code. */
    public static function redirect(string $url, ?string $message = null, string $type = 'success'): self
    {
        return new self('redirect', $url, [], $message, $type);
    }

    /** Raw download response (e.g. CSV export). */
    public static function download(string $content, string $filename, string $contentType = 'text/csv; charset=UTF-8'): self
    {
        return new self('download', $filename, [
            'content'     => $content,
            'contentType' => $contentType,
        ]);
    }

    public static function notFound(): self
    {
        return new self('notfound');
    }
}
