<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use JH\Http;
use JH\Common\Time;
use JH\DB\Dbexec;
use JH\Language;
use function utf8_str;

class ModComment extends Moderation
{

    public function __construct(?Dbexec $db = null)
    {
        parent::__construct($db);
    }

    /**
     * Appends a new moderator comment/log entry to a resource
     */
    public function addComment(string $table, int $itemId, ?string $comment = null, ?int $userId = null): void
    {
        if (!\in_array($table, self::ALLOWED_TABLES, true)) {
            return;
        }

        $userId = $userId ?? Http::getSession('CURUSER')['id'] ?? null;
        if (!$userId) {
            return;
        }

        $comment = !empty(trim($comment ?? '')) ? trim($comment) : Language::service()->trans('mod.comments.empty.default', [], 'staff');

        $comments = $this->loadComments($table, $itemId);

        $comments[] = [
            'mc'   => utf8_str($comment),
            'mcby' => utf8_str((string)$userId),
            'mcon' => utf8_str(Time::datetimeNow())
        ];

        $column = $table === 'userwall' ? 'mod_comment' : 'mca';
        $resourceTable = self::resourceTable($table);
        $this->db->run("UPDATE {$resourceTable} SET {$column} = ? WHERE id = ?", [
            json_encode($comments, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $itemId
        ]);
    }

    /**
     * Renders formatted HTML for all moderator comments attached to a resource
     */
    public function renderComments(string $table, int $itemId, bool $asList = false): string
    {
        if (!\in_array($table, self::ALLOWED_TABLES, true)) {
            return '<div class="small ps-2 mb-1">' . Language::service()->trans('mod.resource.invalid', [], 'staff') . '</div>';
        }

        $comments = $this->loadComments($table, $itemId);

        if (empty($comments)) {
            return '<div class="small ps-2 mb-1">' . Language::service()->trans('mod.comments.empty', [], 'staff') . '</div>';
        }

        \JH\User\User::preload(array_column($comments, 'mcby'));

        $title = htmlspecialchars(Language::service()->trans('mod.comment.title', [], 'staff'), ENT_QUOTES, 'UTF-8');
        $html = $asList
            ? '<div class="d-flex flex-column gap-2" role="list">'
            : '<div class="alert alert-primary" role="alert" title="' . $title . '">';
        foreach ($comments as $entry) {
            $userId = (int) ($entry['mcby'] ?? 0);
            $userO = $userId > 0 ? new \JH\User\User('id', $userId) : null;
            $userLink = $userO ? $userO->link() : 'Unknown';
            $commentText = htmlspecialchars($entry['mc'] ?? '', ENT_QUOTES, 'UTF-8');
            $userStatus = $userO ? $userO->online(true) : '';
            $timeTag = !empty($entry['mcon']) ? Time::timeTag($entry['mcon']) : '';

            $item = \sprintf(
                '<div class="fw-semibold">%s</div><p class="small fw-normal ps-1%s">%s %s%s %s %s</p>',
                $commentText,
                $asList ? ' mb-0' : '',
                Language::service()->trans('report.added.by', [], 'account'),
                $userStatus,
                $userLink,
                Language::service()->trans('on', [], 'account'),
                $timeTag
            );
            $html .= $asList
                ? '<div class="alert alert-primary mb-0 flex-shrink-0 text-break" role="listitem" title="' . $title . '">' . $item . '</div>'
                : '<div class="mb-1">' . $item . '</div><hr>';
        }
        $html .= '</div>';

        return $html;
    }

    private function loadComments(string $table, int $itemId): array
    {
        $columns = $table === 'userwall' ? 'mod_comment AS mca, mcby' : 'mca';
        $resourceTable = self::resourceTable($table);
        $record = $this->db->run("SELECT {$columns} FROM {$resourceTable} WHERE id = ?", [$itemId], 'FETCH');
        if (!is_array($record)) {
            throw new \RuntimeException('Moderation item no longer exists');
        }
        $data = $record['mca'] ?? null;
        $comments = $this->parseJsonData($data);
        if ($table === 'userwall' && $comments === [] && is_string($data) && $data !== ''
            && $data !== '[]' && $data !== 'a:0:{}') {
            $comments[] = ['mc' => $data, 'mcby' => $record['mcby'] ?? 0, 'mcon' => null];
        }
        return $comments;
    }

    /**
     * Safely decodes stored JSON logs with fallback for legacy serialized PHP data
     */
    private function parseJsonData(?string $data): array
    {
        if (empty($data)) {
            return [];
        }

        return \JH\Misc\Misc::decodeStructured((string) $data) ?? [];
    }
}
