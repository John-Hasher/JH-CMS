<?php
declare(strict_types=1);

namespace JH\Staff\Moderation;

use JH\Common\Config;
use JH\Common\UploaderRequest;
use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Chat\Chat;
use JH\Push\PushQueue;
use JH\User\Permissions;
use JH\User\User;
use RuntimeException;
use Throwable;

final class UploaderControl
{
    public function __construct(private Dbexec $db)
    {
    }

    public static function decodeLog(?string $raw): array
    {
        if ($raw === null || $raw === '') {
            return [];
        }
        $entries = \JH\Misc\Misc::decodeStructured($raw);
        if ($entries === null) {
            throw new RuntimeException('Invalid uploader request log format');
        }
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                throw new RuntimeException('Invalid uploader request log entry');
            }
        }
        return $entries;
    }

    public static function version(array $record): string
    {
        $fields = ['uid', 'rdate', 'rstatus', 'amod', 'lmod', 'eligible', 'isuploader', 'rereq', 'rereqd', 'lact', 'modlog', 'rtext', 'rerdate'];
        $values = [];
        foreach ($fields as $field) {
            $values[] = $record[$field] ?? null;
        }
        return hash('sha256', json_encode($values, JSON_THROW_ON_ERROR));
    }

    public function update(int $requestId, int $userId, bool $isAdmin, string $version, array $values, string $now): string
    {
        if (!$this->db->begin()) {
            throw new RuntimeException('Could not start uploader request transaction');
        }
        try {
            $record = $this->db->run('SELECT * FROM ucontrol WHERE id = ? FOR UPDATE', [$requestId], 'FETCH');
            if (!is_array($record)) {
                $this->db->rollBack();
                return 'not_found';
            }
            if (($record['rstatus'] ?? 'no') === 'yes' && !$isAdmin) {
                $this->db->rollBack();
                return 'closed';
            }
            if (!hash_equals(self::version($record), $version)) {
                $this->db->rollBack();
                return 'changed';
            }

            $logs = self::decodeLog(isset($record['modlog']) ? (string) $record['modlog'] : null);
            if ((int) ($record['amod'] ?? 0) !== $userId && !empty($record['amod'])) {
                $logs[] = ['u' => $userId, 'l' => 'SYSTEM: MODERATOR TOOK OVER REQUEST', 't' => $now];
            }
            $logs[] = ['u' => $userId, 'l' => $values['log'] !== '' ? $values['log'] : 'STAFF MADE NO ENTRY', 't' => $now];
            $changes = [];
            foreach ([
                'eligibility' => [($record['eligible'] ?? 'pending'), $values['eligible']],
                'uploader decision' => [($record['isuploader'] ?? 'none'), $values['isuploader']],
                're-request' => [UploaderRequest::reRequestOption($record), $values['rerequest_option']],
                'status' => [($record['rstatus'] ?? 'no'), $values['rstatus']],
            ] as $label => [$before, $after]) {
                if ($before !== $after) {
                    $changes[] = $label . ': ' . $before . ' -> ' . $after;
                }
            }
            if ($changes !== []) {
                $logs[] = ['u' => $userId, 'l' => 'SYSTEM: ' . implode('; ', $changes), 't' => $now];
            }

            $promotedRoleName = null;
            $requesterUid = (int) ($record['uid'] ?? 0);
            $effectiveUploader = $values['isuploader'];

            if ($values['eligible'] === 'yes' && $values['isuploader'] !== 'no' && $requesterUid > 0) {
                $siteCfg = Config::siteConfig();
                $autoPromoteEnabled = !empty($siteCfg['uploader_auto_promote']);
                $targetRoleId = (int) ($siteCfg['uploader_role_id'] ?? 0);
                if ($autoPromoteEnabled && $targetRoleId > 0) {
                    $roleRow = $this->db->run('SELECT id, name FROM roles WHERE id = ? LIMIT 1', [$targetRoleId], 'FETCH');
                    $targetUser = $this->db->run('SELECT id, username, class FROM users WHERE id = ? FOR UPDATE', [$requesterUid], 'FETCH');
                    if (is_array($roleRow) && is_array($targetUser)) {
                        $isStaffMember = Permissions::can($targetUser, 'admin.full') || Permissions::can($targetUser, 'staff.panel');
                        if (!$isStaffMember && (int) ($targetUser['class'] ?? 0) !== $targetRoleId) {
                            $this->db->run('UPDATE users SET class = ? WHERE id = ?', [$targetRoleId, $requesterUid], 'STATUS');
                            $promotedRoleName = (string) $roleRow['name'];
                            $effectiveUploader = 'yes';
                            $logs[] = [
                                'u' => $userId,
                                'l' => "SYSTEM: AUTO-PROMOTED TO UPLOADER ROLE (#{$targetRoleId} - {$promotedRoleName})",
                                't' => $now,
                            ];
                        } elseif ((int) ($targetUser['class'] ?? 0) === $targetRoleId) {
                            $effectiveUploader = 'yes';
                        }
                    }
                }
            }

            $this->db->run(
                'UPDATE ucontrol SET amod = ?, lmod = ?, eligible = ?, isuploader = ?,
                    rereq = ?, rereqd = ?, rstatus = ?, lact = ?, modlog = ? WHERE id = ?',
                [
                    $userId, $userId, $values['eligible'],
                    $effectiveUploader === 'none' ? null : $effectiveUploader,
                    $values['rerequest_option'] === 'no' ? 'no' : 'yes',
                    UploaderRequest::reRequestDate($record, $values['rerequest_option'], $now),
                    $values['rstatus'], $now,
                    json_encode($logs, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $requestId,
                ]
            );
            if (!$this->db->commit()) {
                throw new RuntimeException('Could not commit uploader request transaction');
            }

            if ($promotedRoleName !== null && $requesterUid > 0) {
                try {
                    Init::invalidateAuthState($requesterUid);
                    $uRow = $this->db->run('SELECT username FROM users WHERE id = ? LIMIT 1', [$requesterUid], 'FETCH');
                    User::invalidateCache($requesterUid, (string) ($uRow['username'] ?? ''));
                    Chat::sendPMWithId(0, $requesterUid, "Congratulations! Your uploader request has been marked eligible and your account has been promoted to the {$promotedRoleName} role.");
                    PushQueue::sendToUser($requesterUid, 'Uploader Status Approved', "You have been promoted to {$promotedRoleName}.", '/torrent/add/', 'uploader-promo-' . $requestId);
                } catch (Throwable) {
                }
            }

            return 'updated';
        } catch (Throwable $exception) {
            $this->db->rollBack();
            throw $exception;
        }
    }
}
