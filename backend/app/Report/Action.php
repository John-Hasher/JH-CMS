<?php
declare(strict_types=1);

namespace JH\Report;
use JH\DB\Dbexec;
use JH\Language;
use JH\Common\Time;
use Symfony\Component\Translation\Translator;
use function utf8_str;

class Action
{
    private array $tableMap = [
        'torrents' => 'torrents',
        'comments' => 'comments',
        'userwall' => 'userwall',
        'users'    => 'users',
        'forum'    => 'thread',
        'blog'     => 'blog',
        'images'   => 'images',
    ];
    private Dbexec $db;
    private Translator $lang;

    public function __construct()
    {
        $this->db = new Dbexec();
        $this->lang = Language::service();
    }

    public function execute(int $userId, int $resourceId, string $type, string $reason): array
    {
        if (!isset($this->tableMap[$type]) || $resourceId < 1 || $userId < 1) {
            return $this->formatResponse('0', $this->lang->trans('invalid.parameters', domain: 'report'));
        }

        $reason = trim($reason);
        $length = mb_strlen($reason);

        if ($length <= 3 || $length > 150) {
            return $this->formatResponse('0', $this->lang->trans('reason.ack',domain:'report'));
        }

        $targetTable = $this->tableMap[$type];
        $exists = $this->db->run("SELECT id FROM `{$targetTable}` WHERE id = ? LIMIT 1", [$resourceId], 'FETCH');
        if (!\is_array($exists)) {
            return $this->formatResponse('0', $this->lang->trans('invalid.parameters', domain: 'report'));
        }

        $duplicate = $this->db->run(
            "SELECT id FROM reports WHERE addedby = ? AND votedfor = ? AND type = ? AND dealtwith = '0' LIMIT 1",
            [$userId, $resourceId, $type],
            'FETCH'
        );
        if (\is_array($duplicate)) {
            return $this->formatResponse('0', $this->lang->trans('already.reported', domain: 'report'));
        }

        $reportId = $this->db->run(
            "INSERT INTO reports (addedby, votedfor, type, reason, addedon) VALUES (?, ?, ?, ?, ?)",
            [$userId, $resourceId, $type, $reason, Time::datetimeNow()],
            "ID"
        );

        if (is_numeric($reportId) && $reportId > 0) {
            $this->db->run("UPDATE `{$targetTable}` SET reported = ? WHERE id = ?", ["yes", $resourceId], "STATUS");

            // F5: Auto-hide pending review when distinct open reports reach configured threshold
            try {
                $threshold = (int) (\JH\Common\Config::siteConfig()['report_auto_hide_threshold'] ?? 3);
                if ($threshold > 0) {
                    $openCount = (int) $this->db->run(
                        "SELECT COUNT(DISTINCT addedby) FROM reports WHERE type = ? AND votedfor = ? AND dealtwith = '0'",
                        [$type, $resourceId],
                        'COUNT'
                    );
                    if ($openCount >= $threshold) {
                        match ($type) {
                            'images'   => $this->db->run("UPDATE images SET is_spoiler = 1, onreview = 'yes' WHERE id = ?", [$resourceId]),
                            'blog'     => $this->db->run("UPDATE blog SET status = 'hide', onreview = 'yes' WHERE id = ?", [$resourceId]),
                            'torrents' => $this->db->run("UPDATE torrents SET visible = 'no', onreview = 'yes' WHERE id = ?", [$resourceId]),
                            'comments', 'userwall' => $this->db->run("UPDATE `{$targetTable}` SET onreview = 'yes' WHERE id = ?", [$resourceId]),
                            default    => null,
                        };
                        \JH\Log::shared()->warning('moderation', 'Item auto-hidden after reaching report threshold', [
                            'type'      => $type,
                            'item_id'   => $resourceId,
                            'reporters' => $openCount,
                            'threshold' => $threshold,
                        ]);
                    }
                }
            } catch (\Throwable) {
            }

            try {
                (new StaffNotifier($this->db))->notifyOnlineModerators($type, $resourceId, $userId, $reason);
            } catch (\Throwable) {
            }

            return $this->formatResponse('1', 'success');
        }

        return $this->formatResponse('0', 'failed');
    }

    private function formatResponse(string $status, string $message): array
    {
        return [
            'status'   => utf8_str($status),
            'response' => utf8_str($message)
        ];
    }
}
