<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Textbox;
use JH\Page\SitePages;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/** Shared editor for the FAQ and the rules: categories that hold pages. */
abstract class ContentGuide extends Section
{
    /** 'faq' or 'rules' */
    abstract protected function guide(): string;

    public function key(): string
    { return $this->guide() === 'faq' ? 'faq-management' : 'rules-management'; }
    public function title(): string
    { return $this->trans($this->guide() . '.title'); }
    public function icon(): string
    { return $this->guide() === 'faq' ? 'bi-question-circle-fill' : 'bi-journal-check'; }
    public function group(): string
    { return $this->trans('group.content'); }
    public function description(): string
    { return $this->trans($this->guide() . '.description'); }
    public function permission(): string
    { return 'staff.' . $this->guide() . '.manage'; }

    public function permissions(): array
    {
        return [$this->permission() => $this->trans($this->guide() . '.permission')];
    }

    public function summary(Context $ctx): ?string
    {
        SitePages::ensure($ctx->db);
        $count = (int) $ctx->db->run(
            'SELECT COUNT(*) FROM guide_pages p JOIN guide_categories c ON c.id = p.category_id WHERE c.guide = ?',
            [$this->guide()], 'COUNT'
        );
        return $this->trans('guide.summary', ['%count%' => $count]);
    }

    public function handle(Context $ctx): Result
    {
        SitePages::ensure($ctx->db);
        $post = $ctx->isPost();
        return match ($ctx->action) {
            null, 'list' => $this->listing($ctx),
            'new-category' => $this->categoryForm($ctx, null),
            'edit-category' => $this->categoryForm($ctx, $ctx->id),
            'save-category' => $post ? $this->saveCategory($ctx) : Result::notFound(),
            'delete-category' => $post ? $this->deleteCategory($ctx) : Result::notFound(),
            'new-page' => $this->pageForm($ctx, null),
            'edit-page' => $this->pageForm($ctx, $ctx->id),
            'save-page' => $post ? $this->savePage($ctx) : Result::notFound(),
            'delete-page' => $post ? $this->deletePage($ctx) : Result::notFound(),
            'toggle-top' => ($post && $this->guide() === 'faq') ? $this->toggleTop($ctx) : Result::notFound(),
            'import' => $post ? $this->import($ctx) : Result::notFound(),
            default => Result::notFound(),
        };
    }

    private function listing(Context $ctx): Result
    {
        $categories = $ctx->db->run(
            'SELECT id, title, sort, visible FROM guide_categories WHERE guide = ? ORDER BY sort, id', [$this->guide()], 'ALL'
        ) ?: [];
        $isFaq = $this->guide() === 'faq';
        $pageCols = $isFaq ? 'p.id, p.category_id, p.title, p.sort, p.visible, p.is_top, p.tags' : 'p.id, p.category_id, p.title, p.sort, p.visible';
        $pages = $ctx->db->run(
            "SELECT {$pageCols} FROM guide_pages p
               JOIN guide_categories c ON c.id = p.category_id WHERE c.guide = ? ORDER BY p.sort, p.id", [$this->guide()], 'ALL'
        ) ?: [];
        $topPages = $isFaq
            ? array_values(array_filter($pages, static fn (array $p): bool => !empty($p['is_top'])))
            : [];
        $lowestRated = [];
        if ($isFaq) {
            try {
                $lowestRated = $ctx->db->run(
                    "SELECT p.id, p.title,
                            SUM(CASE WHEN v.vote = -1 THEN 1 ELSE 0 END) AS down_votes,
                            SUM(CASE WHEN v.vote = 1 THEN 1 ELSE 0 END) AS up_votes,
                            GROUP_CONCAT(DISTINCT NULLIF(v.reason, '') SEPARATOR ' | ') AS reasons
                       FROM guide_pages p
                       JOIN guide_categories c ON c.id = p.category_id
                       JOIN faq_votes v ON v.faq_id = p.id
                      WHERE c.guide = 'faq'
                      GROUP BY p.id, p.title
                     HAVING down_votes > 0
                      ORDER BY down_votes DESC, up_votes ASC
                      LIMIT 10",
                    null,
                    'ALL'
                ) ?: [];
            } catch (\Throwable) {
                $lowestRated = [];
            }
        }
        foreach ($categories as &$category) {
            $category['pages'] = array_values(array_filter($pages, static fn (array $p): bool => (int) $p['category_id'] === (int) $category['id']));
        }
        unset($category);
        return Result::view('sections/guide.latte', [
            'mode' => 'list',
            'guide' => $this->guide(),
            'categories' => $categories,
            'topPages' => $topPages,
            'lowestRated' => $lowestRated,
            'canImport' => $categories === [] && SitePages::legacy($this->guide()) !== '',
            'publicUrl' => '/' . $this->guide() . '/',
        ]);
    }

    private function categoryForm(Context $ctx, ?int $id, array $errors = []): Result
    {
        $category = ['id' => null, 'title' => '', 'sort' => 0, 'visible' => 'yes'];
        if ($id !== null) {
            $row = $ctx->db->run('SELECT * FROM guide_categories WHERE id = ? AND guide = ?', [$id, $this->guide()], 'FETCH');
            if (!is_array($row)) return Result::notFound();
            $category = $row;
        }
        if ($ctx->isPost()) {
            $category = array_merge($category, array_intersect_key($ctx->post, array_flip(['title', 'sort', 'visible'])));
        }
        return Result::view('sections/guide.latte', [
            'mode' => 'category-form',
            'guide' => $this->guide(),
            'category' => $category,
            'formAction' => $this->formAction($ctx, 'save-category', $id),
            'errors' => $errors,
        ]);
    }

    private function saveCategory(Context $ctx): Result
    {
        $id = $ctx->id;
        $title = $ctx->str('title');
        $sort = filter_var($ctx->str('sort'), FILTER_VALIDATE_INT);
        $visible = $ctx->str('visible');
        $errors = [];
        if ($title === '' || mb_strlen($title) > 120) $errors[] = $this->trans('guide.error.category');
        if ($sort === false || $sort < 0 || $sort > 65535) $errors[] = $this->trans('guide.error.sort');
        if (!in_array($visible, ['yes', 'no'], true)) $errors[] = $this->trans('guide.error.visible');
        if ($errors !== []) return $this->categoryForm($ctx, $id, $errors);

        if ($id === null) {
            $ctx->db->run('INSERT INTO guide_categories (guide, title, sort, visible) VALUES (?, ?, ?, ?)', [$this->guide(), $title, $sort, $visible]);
            $newId = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            Audit::log($ctx, $this->guide() . '.category.create', "{$this->guide()}-category:{$newId} {$title}");
        } else {
            if (!is_array($ctx->db->run('SELECT id FROM guide_categories WHERE id = ? AND guide = ?', [$id, $this->guide()], 'FETCH'))) return Result::notFound();
            $ctx->db->run('UPDATE guide_categories SET title = ?, sort = ?, visible = ? WHERE id = ?', [$title, $sort, $visible, $id]);
            Audit::log($ctx, $this->guide() . '.category.update', "{$this->guide()}-category:{$id} {$title}");
        }
        if ($this->guide() === 'faq') {
            SitePages::invalidateFaqCache();
            if ($id !== null) {
                \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncFaqCategory($id));
            }
        }
        return Result::redirect($ctx->baseUrl, $this->trans('guide.saved'));
    }

    private function deleteCategory(Context $ctx): Result
    {
        $category = $ctx->id ? $ctx->db->run('SELECT id, title FROM guide_categories WHERE id = ? AND guide = ?', [$ctx->id, $this->guide()], 'FETCH') : false;
        if (!is_array($category)) return Result::notFound();
        if ((int) $ctx->db->run('SELECT COUNT(*) FROM guide_pages WHERE category_id = ?', [$ctx->id], 'COUNT') > 0) {
            return Result::redirect($ctx->baseUrl, $this->trans('guide.category.has.pages'), 'danger');
        }
        $ctx->db->run('DELETE FROM guide_categories WHERE id = ?', [$ctx->id]);
        Audit::log($ctx, $this->guide() . '.category.delete', "{$this->guide()}-category:{$ctx->id} {$category['title']}");
        return Result::redirect($ctx->baseUrl, $this->trans('guide.deleted'));
    }

    private function categories(Context $ctx): array
    {
        return $ctx->db->run('SELECT id, title FROM guide_categories WHERE guide = ? ORDER BY sort, id', [$this->guide()], 'ALL') ?: [];
    }

    private function pageForm(Context $ctx, ?int $id, array $errors = []): Result
    {
        $categories = $this->categories($ctx);
        if ($categories === []) {
            return Result::redirect($ctx->baseUrl, $this->trans('guide.error.no.category'), 'danger');
        }
        $page = ['id' => null, 'category_id' => (int) ($ctx->query['category'] ?? $categories[0]['id']), 'title' => '', 'body' => '', 'sort' => 0, 'visible' => 'yes', 'is_top' => 0, 'tags' => ''];
        if ($id !== null) {
            $row = $ctx->db->run(
                'SELECT p.* FROM guide_pages p JOIN guide_categories c ON c.id = p.category_id WHERE p.id = ? AND c.guide = ?',
                [$id, $this->guide()], 'FETCH'
            );
            if (!is_array($row)) return Result::notFound();
            $page = $row;
        }
        if ($ctx->isPost()) {
            $page = array_merge($page, array_intersect_key($ctx->post, array_flip(['category_id', 'title', 'body', 'sort', 'visible', 'tags'])));
        }
        return Result::view('sections/guide.latte', [
            'mode' => 'page-form',
            'guide' => $this->guide(),
            'page' => $page,
            'categories' => $categories,
            'editor' => Textbox::textBox('guidePage', 'body', (string) $page['body'], 16, 100000),
            'formAction' => $this->formAction($ctx, 'save-page', $id),
            'errors' => $errors,
        ]);
    }

    private function savePage(Context $ctx): Result
    {
        $id = $ctx->id;
        $categoryId = filter_var($ctx->str('category_id'), FILTER_VALIDATE_INT);
        $title = $ctx->str('title');
        $body = is_string($ctx->post['body'] ?? null) ? trim(str_replace("\r\n", "\n", $ctx->post['body'])) : '';
        $sort = filter_var($ctx->str('sort'), FILTER_VALIDATE_INT);
        $visible = $ctx->str('visible');
        $isTop = ($this->guide() === 'faq' && !empty($ctx->post['is_top'])) ? 1 : 0;
        $tags = $this->guide() === 'faq' ? mb_substr(trim((string) ($ctx->post['tags'] ?? '')), 0, 255) : '';
        $errors = [];
        if ($categoryId === false || !is_array($ctx->db->run('SELECT id FROM guide_categories WHERE id = ? AND guide = ?', [$categoryId, $this->guide()], 'FETCH'))) $errors[] = $this->trans('guide.error.category.missing');
        if ($title === '' || mb_strlen($title) > 200) $errors[] = $this->trans('guide.error.page.title');
        if ($body === '' || strlen($body) > 100000) $errors[] = $this->trans('guide.error.page.body');
        if ($sort === false || $sort < 0 || $sort > 65535) $errors[] = $this->trans('guide.error.sort');
        if (!in_array($visible, ['yes', 'no'], true)) $errors[] = $this->trans('guide.error.visible');
        if ($errors !== []) return $this->pageForm($ctx, $id, $errors);

        if ($id === null) {
            $ctx->db->run('INSERT INTO guide_pages (category_id, title, body, sort, visible, is_top, tags, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())', [$categoryId, $title, $body, $sort, $visible, $isTop, $tags]);
            $newId = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
            $syncedId = $newId;
            Audit::log($ctx, $this->guide() . '.page.create', "{$this->guide()}-page:{$newId} {$title}");
        } else {
            if (!is_array($ctx->db->run('SELECT p.id FROM guide_pages p JOIN guide_categories c ON c.id = p.category_id WHERE p.id = ? AND c.guide = ?', [$id, $this->guide()], 'FETCH'))) return Result::notFound();
            $ctx->db->run('UPDATE guide_pages SET category_id = ?, title = ?, body = ?, sort = ?, visible = ?, is_top = ?, tags = ?, updated_at = NOW() WHERE id = ?', [$categoryId, $title, $body, $sort, $visible, $isTop, $tags, $id]);
            $syncedId = $id;
            Audit::log($ctx, $this->guide() . '.page.update', "{$this->guide()}-page:{$id} {$title}");
        }
        if ($this->guide() === 'faq') {
            SitePages::invalidateFaqCache();
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncFaq($syncedId));
        }
        return Result::redirect($ctx->baseUrl, $this->trans('guide.saved'));
    }

    private function toggleTop(Context $ctx): Result
    {
        $page = $ctx->id ? $ctx->db->run(
            'SELECT p.id, p.title, p.is_top FROM guide_pages p JOIN guide_categories c ON c.id = p.category_id WHERE p.id = ? AND c.guide = ?',
            [$ctx->id, $this->guide()],
            'FETCH'
        ) : false;
        if (!is_array($page)) {
            return Result::notFound();
        }
        $next = !empty($page['is_top']) ? 0 : 1;
        $ctx->db->run('UPDATE guide_pages SET is_top = ? WHERE id = ?', [$next, $ctx->id]);
        SitePages::invalidateFaqCache();
        \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncFaq((int) $ctx->id));
        Audit::log($ctx, 'faq.page.top', "faq-page:{$ctx->id}", ['is_top' => $next]);
        return Result::redirect(
            $ctx->baseUrl,
            $next ? 'Added to Top Questions.' : 'Removed from Top Questions.'
        );
    }

    private function deletePage(Context $ctx): Result
    {
        $page = $ctx->id ? $ctx->db->run(
            'SELECT p.id, p.title FROM guide_pages p JOIN guide_categories c ON c.id = p.category_id WHERE p.id = ? AND c.guide = ?',
            [$ctx->id, $this->guide()], 'FETCH'
        ) : false;
        if (!is_array($page)) return Result::notFound();
        $ctx->db->run('DELETE FROM guide_pages WHERE id = ?', [$ctx->id]);
        if ($this->guide() === 'faq') {
            SitePages::invalidateFaqCache();
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->delete(\JH\Search\ContentSearch::TYPE_FAQ, (int) $ctx->id));
        }
        Audit::log($ctx, $this->guide() . '.page.delete', "{$this->guide()}-page:{$ctx->id} {$page['title']}");
        return Result::redirect($ctx->baseUrl, $this->trans('guide.deleted'));
    }

    /** Turns the text the site shipped with into a first category with one page per heading. */
    private function import(Context $ctx): Result
    {
        $sections = SitePages::splitSections(SitePages::legacy($this->guide()));
        if ($sections === [] || (int) $ctx->db->run('SELECT COUNT(*) FROM guide_categories WHERE guide = ?', [$this->guide()], 'COUNT') > 0) {
            return Result::redirect($ctx->baseUrl, $this->trans('guide.import.unavailable'), 'danger');
        }
        $ctx->db->begin();
        $ctx->db->run('INSERT INTO guide_categories (guide, title, sort, visible) VALUES (?, ?, 0, \'yes\')', [$this->guide(), $this->trans($this->guide() . '.title')]);
        $categoryId = (int) $ctx->db->run('SELECT LAST_INSERT_ID()', null, 'COUNT');
        $order = 0;
        foreach ($sections as $heading => $body) {
            $ctx->db->run(
                'INSERT INTO guide_pages (category_id, title, body, sort, visible, updated_at) VALUES (?, ?, ?, ?, \'yes\', NOW())',
                [$categoryId, mb_substr($heading !== '' ? rtrim($heading, ': ') : $this->trans($this->guide() . '.title'), 0, 200), $body, $order++]
            );
        }
        Audit::log($ctx, $this->guide() . '.import', "{$this->guide()}-category:{$categoryId}");
        $ctx->db->commit();
        if ($this->guide() === 'faq') {
            \JH\Search\ContentSearch::syncSafe(static fn(\JH\Search\ContentSearch $cs) => $cs->syncFaqCategory($categoryId));
        }
        return Result::redirect($ctx->baseUrl, $this->trans('guide.imported'));
    }

    private function formAction(Context $ctx, string $action, ?int $id): string
    {
        return rtrim($ctx->baseUrl, '/') . '/' . $action . ($id === null ? '' : '/' . $id) . '/';
    }

    private function trans(string $key, array $parameters = []): string
    {
        return \JH\Language::service()->trans($key, $parameters, 'staff');
    }
}
