<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Common\Config;
use JH\Language;
use JH\Page\ViewFormat;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

/**
 * Staff Panel section to add, edit, delete, and toggle censored words (`censor` table).
 */
final class CensorSection extends Section
{
    public function key(): string
    {
        return 'censor';
    }

    public function title(): string
    {
        return Language::service()->trans('censor.title', [], 'staff');
    }

    public function icon(): string
    {
        return 'bi-slash-circle';
    }

    public function order(): int
    {
        return 43;
    }

    public function permission(): string
    {
        return 'staff.censor.manage';
    }

    public function group(): string
    {
        return Language::service()->trans('group.content', [], 'staff');
    }

    public function description(): string
    {
        return Language::service()->trans('censor.description', [], 'staff');
    }

    public function summary(Context $ctx): ?string
    {
        try {
            $count = (int) $ctx->db->run('SELECT COUNT(*) FROM censor', null, 'COUNT');
            $enabled = (bool) (Config::siteConfig()['OLD_CENSOR'] ?? false);
            $state = $enabled ? 'Enabled' : 'Disabled';
            return $count === 1 ? "1 word ({$state})" : "{$count} words ({$state})";
        } catch (\Throwable) {
            return null;
        }
    }

    public function permissions(): array
    {
        return ['staff.censor.manage' => 'Manage censored words and replacements'];
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->isPost()) {
            return match ($ctx->action) {
                'toggle' => $this->toggle($ctx),
                'add'    => $this->add($ctx),
                'edit'   => $this->edit($ctx),
                'delete' => $this->delete($ctx),
                default  => Result::redirect($ctx->baseUrl, 'Invalid action.', 'warning'),
            };
        }

        $q = trim((string) ($ctx->query['q'] ?? ''));
        $page = max(1, (int) ($ctx->query['page'] ?? 1));
        $perPage = 50;

        $where = '';
        $bind = [];
        if ($q !== '') {
            $like = '%' . $q . '%';
            $where = ' WHERE word LIKE ? OR censor LIKE ?';
            $bind = [$like, $like];
        }

        $total = (int) $ctx->db->run("SELECT COUNT(*) FROM censor{$where}", $bind, 'COUNT');
        $pg = $this->paginate($total, $page, $perPage);
        $page = $pg['page'];
        $pages = $pg['pages'];
        $offset = $pg['offset'];

        $rows = $ctx->db->run(
            "SELECT word, censor FROM censor{$where} ORDER BY word ASC LIMIT {$perPage} OFFSET {$offset}",
            $bind,
            'ALL'
        );

        return Result::view('sections/censor.latte', [
            'rows'          => \is_array($rows) ? $rows : [],
            'total'         => $total,
            'page'          => $page,
            'pages'         => $pages,
            'q'             => $q,
            'censorEnabled' => (bool) (Config::siteConfig()['OLD_CENSOR'] ?? false),
        ]);
    }

    private function toggle(Context $ctx): Result
    {
        $enabled = (($ctx->post['old_censor'] ?? '0') === '1');
        Config::set($ctx->db, 'OLD_CENSOR', 'community', $enabled, (int) $ctx->user['id']);
        ViewFormat::clearCensorCache();
        Audit::log($ctx, 'censor.toggle', 'OLD_CENSOR', ['enabled' => $enabled]);

        return Result::redirect(
            $ctx->baseUrl,
            $enabled ? 'Word censor filter enabled.' : 'Word censor filter disabled.',
            'success'
        );
    }

    private function add(Context $ctx): Result
    {
        $word = trim((string) ($ctx->post['word'] ?? ''));
        $replacement = trim((string) ($ctx->post['censor'] ?? ''));
        if ($replacement === '') {
            $replacement = '****';
        }

        if ($word === '' || mb_strlen($word) > 25 || mb_strlen($replacement) > 25) {
            return Result::redirect($ctx->baseUrl, 'Word (1-25 chars) and replacement (up to 25 chars) are required.', 'warning');
        }

        $exists = (int) $ctx->db->run(
            'SELECT COUNT(*) FROM censor WHERE LOWER(word) = LOWER(?)',
            [$word],
            'COUNT'
        );
        if ($exists > 0) {
            return Result::redirect($ctx->baseUrl, 'That word already exists in the censor list.', 'warning');
        }

        $ctx->db->run('INSERT INTO censor (word, censor) VALUES (?, ?)', [$word, $replacement]);
        ViewFormat::clearCensorCache();
        Audit::log($ctx, 'censor.add', $word, ['censor' => $replacement]);

        return Result::redirect($ctx->baseUrl, 'Word added to censor list.', 'success');
    }

    private function edit(Context $ctx): Result
    {
        $originalWord = trim((string) ($ctx->post['original_word'] ?? ''));
        $word = trim((string) ($ctx->post['word'] ?? ''));
        $replacement = trim((string) ($ctx->post['censor'] ?? ''));
        if ($replacement === '') {
            $replacement = '****';
        }

        if ($originalWord === '' || $word === '' || mb_strlen($word) > 25 || mb_strlen($replacement) > 25) {
            return Result::redirect($ctx->baseUrl, 'Word (1-25 chars) and replacement (up to 25 chars) are required.', 'warning');
        }

        if (mb_strtolower($word) !== mb_strtolower($originalWord)) {
            $dup = (int) $ctx->db->run(
                'SELECT COUNT(*) FROM censor WHERE LOWER(word) = LOWER(?)',
                [$word],
                'COUNT'
            );
            if ($dup > 0) {
                return Result::redirect($ctx->baseUrl, 'Another entry with that word already exists.', 'warning');
            }
        }

        $ctx->db->run(
            'UPDATE censor SET word = ?, censor = ? WHERE word = ? LIMIT 1',
            [$word, $replacement, $originalWord]
        );
        ViewFormat::clearCensorCache();
        Audit::log($ctx, 'censor.edit', $originalWord, ['word' => $word, 'censor' => $replacement]);

        return Result::redirect($ctx->baseUrl, 'Censor entry updated.', 'success');
    }

    private function delete(Context $ctx): Result
    {
        $word = trim((string) ($ctx->post['word'] ?? ''));
        if ($word === '') {
            return Result::redirect($ctx->baseUrl, 'Missing word to delete.', 'warning');
        }

        $ctx->db->run('DELETE FROM censor WHERE word = ? LIMIT 1', [$word]);
        ViewFormat::clearCensorCache();
        Audit::log($ctx, 'censor.delete', $word);

        return Result::redirect($ctx->baseUrl, 'Word removed from censor list.', 'success');
    }
}
