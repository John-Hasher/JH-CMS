<?php
declare(strict_types=1);
namespace JH\Report;

use JH\DB\Dbexec;
use JH\Language;
use Symfony\Component\Translation\Translator;
use function utf8_str;

class Check
{
    private array $typeMap = [
        'torrents' => ['table' => 'torrents', 'column' => 'owner'],
        'comments' => ['table' => 'comments', 'column' => 'user'],
        'userwall' => ['table' => 'userwall', 'column' => 'uby'],
        'users'    => ['table' => 'users',    'column' => 'id'],
        'blog'     => ['table' => 'blog',     'column' => 'pby'],
        'forum'    => ['table' => 'thread',   'column' => null],
        'images'   => ['table' => 'images',   'column' => 'user_id'],
    ];
    private Dbexec $db;
    private Translator $lang;

    public function __construct()
    {
        $this->db = new Dbexec();
        $this->lang = Language::service();
    }

    public function execute(int $userId, int $resourceId, string $type): array
    {
        if ($this->isOwner($userId, $resourceId, $type)) {
            return $this->formatResponse('1', $this->lang->trans('own.post',domain:'report'));
        }

        $existing = $this->db->run(
            "SELECT id FROM reports WHERE type = ? AND votedfor = ? AND addedby = ? LIMIT 1",
            [$type, $resourceId, $userId],
            "FETCH"
        );

        if (!empty($existing['id'])) {
            return $this->formatResponse('1', $this->lang->trans('report.excist',domain:'report'));
        }

        return $this->formatResponse('0', 'success');
    }

    private function isOwner(int $userId, int $resourceId, string $type): bool
    {
        if (!isset($this->typeMap[$type])) {
            return false;
        }

        if ($type === 'users') {
            return $userId === $resourceId;
        }

        $config = $this->typeMap[$type];
        if (!$config['table'] || !$config['column']) {
            return false;
        }

        $res = $this->db->run(
            "SELECT {$config['column']} FROM {$config['table']} WHERE id = ?",
            [$resourceId],
            "FETCH"
        );

        return isset($res[$config['column']]) && (int)$res[$config['column']] === $userId;
    }

    private function formatResponse(string $status, string $message): array
    {
        return [
            'status'   => utf8_str($status),
            'response' => utf8_str($message)
        ];
    }
}
