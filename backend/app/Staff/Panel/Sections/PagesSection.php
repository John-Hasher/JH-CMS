<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Textbox;
use JH\Page\SitePages;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/** Edits the about, terms, contact and privacy pages. */
final class PagesSection extends Section
{
    private const string ACCESS = 'staff.pages.manage';

    public function key(): string
    { return 'site-pages'; }
    public function title(): string
    { return $this->trans('pages.title'); }
    public function icon(): string
    { return 'bi-file-earmark-text-fill'; }
    public function order(): int
    { return 40; }
    public function permission(): string
    { return self::ACCESS; }
    public function group(): string
    { return $this->trans('group.content'); }
    public function description(): string
    { return $this->trans('pages.description'); }

    public function permissions(): array
    {
        return [self::ACCESS => $this->trans('pages.permission')];
    }

    public function handle(Context $ctx): Result
    {
        SitePages::ensure($ctx->db);
        return match ($ctx->action) {
            null, 'list' => $this->listing($ctx),
            'edit' => $this->form($ctx, $this->slug($ctx->id)),
            'save' => $ctx->isPost() ? $this->save($ctx) : Result::notFound(),
            default => Result::notFound(),
        };
    }

    private function slug(?int $id): ?string
    {
        return $id !== null ? (SitePages::TEXT_PAGES[$id - 1] ?? null) : null;
    }

    private function listing(Context $ctx): Result
    {
        $slugs = SitePages::TEXT_PAGES;
        $placeholders = implode(', ', array_fill(0, \count($slugs), '?'));
        $stored = $ctx->db->run(
            "SELECT slug, updated_at FROM site_pages WHERE slug IN ({$placeholders})",
            $slugs,
            'PAIRS'
        );
        $stored = \is_array($stored) ? $stored : [];

        $rows = [];
        foreach ($slugs as $index => $slug) {
            $rows[] = [
                'id' => $index + 1,
                'slug' => $slug,
                'label' => \JH\Language::service()->trans($slug, [], 'common'),
                'url' => '/' . $slug . '/',
                'updated' => isset($stored[$slug]) ? (string) $stored[$slug] : '',
            ];
        }
        return Result::view('sections/site-pages.latte', ['mode' => 'list', 'pages' => $rows]);
    }

    private function form(Context $ctx, ?string $slug, array $errors = []): Result
    {
        if ($slug === null) {
            return Result::notFound();
        }
        $page = SitePages::text($ctx->db, $slug);
        if ($ctx->isPost()) {
            $page['title'] = $ctx->str('title');
            $page['body'] = is_string($ctx->post['body'] ?? null) ? $ctx->post['body'] : $page['body'];
        }
        return Result::view('sections/site-pages.latte', [
            'mode' => 'form',
            'slug' => $slug,
            'label' => \JH\Language::service()->trans($slug, [], 'common'),
            'page' => $page,
            'editor' => Textbox::textBox('sitePage', 'body', $page['body'], 20, 200000),
            'formAction' => rtrim($ctx->baseUrl, '/') . '/save/' . $ctx->id . '/',
            'errors' => $errors,
        ]);
    }

    private function save(Context $ctx): Result
    {
        $slug = $this->slug($ctx->id);
        if ($slug === null) {
            return Result::notFound();
        }
        $title = $ctx->str('title');
        $body = is_string($ctx->post['body'] ?? null) ? trim(str_replace("\r\n", "\n", $ctx->post['body'])) : '';
        $errors = [];
        if (mb_strlen($title) > 150) $errors[] = $this->trans('pages.error.title');
        if ($body === '') $errors[] = $this->trans('pages.error.body');
        if (strlen($body) > 200000) $errors[] = $this->trans('pages.error.long');
        if ($errors !== []) {
            return $this->form($ctx, $slug, $errors);
        }
        $ctx->db->run(
            'INSERT INTO site_pages (slug, title, body, updated_by, updated_at) VALUES (?, ?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE title = VALUES(title), body = VALUES(body), updated_by = VALUES(updated_by), updated_at = NOW()',
            [$slug, $title, $body, $ctx->userId()]
        );
        Audit::log($ctx, 'page.update', "page:{$slug}");
        return Result::redirect($ctx->baseUrl, $this->trans('pages.saved'));
    }

    private function trans(string $key, array $parameters = []): string
    {
        return \JH\Language::service()->trans($key, $parameters, 'staff');
    }
}
