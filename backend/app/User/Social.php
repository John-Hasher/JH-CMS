<?php
declare(strict_types=1);
namespace JH\User;
use JH\Http;
use JH\DB\Dbexec;
use JH\Common\Time;
use JH\Language;
use RuntimeException;
use Throwable;
class Social
{
    /**
     * Unfriend / Remove relationship between two users
     */
    public static function unfriend(int $targetUserId, ?Dbexec $db = null): array
    {
        $currentUserId = (int) (Http::getSession('CURUSER')['id'] ?? 0);

        if ($currentUserId <= 0 || $targetUserId <= 0 || $currentUserId ===$targetUserId) {
            return ['success' => false, 'response' => Language::service()->trans('invalid.request', [], 'social')];
        }

        $result = ($db ?? new Dbexec(true))->run(
            "DELETE FROM social WHERE status = 'yes' AND ((ru = ? AND au = ?) OR (ru = ? AND au = ?))",
            [$currentUserId,$targetUserId, $targetUserId,$currentUserId],
            'STATUS'
        );

        return [
            'success' => $result,
            'response' => Language::service()->trans($result ? 'unfriend.success' : 'unfriend.failed', [], 'social'),
        ];
    }

    /**
     * Get the social relationship status between two users
     */
    public static function getStatus(int $fromUser, int$toUser): array
    {
        $r = new Dbexec(true)->run(
            "SELECT status FROM social WHERE ru = ? AND au = ? ORDER BY CASE status WHEN 'yes' THEN 0 WHEN 'pending' THEN 1 ELSE 2 END, id DESC LIMIT 1",
            [$fromUser,$toUser],
            "FETCH"
        );

        if (is_array($r)) {
            return [1, $r['status']];
        }

        return [0, null];
    }

    /**
     * Check if two specific users are confirmed friends.
     */
    public static function areFriends(int $userA, int $userB): bool
    {
        if ($userA <= 0 || $userB <= 0 || $userA === $userB) {
            return false;
        }

        $r = (new Dbexec(true))->run(
            "SELECT COUNT(id) AS ct FROM social WHERE status = 'yes' AND ((ru = ? AND au = ?) OR (ru = ? AND au = ?))",
            [$userA, $userB, $userB, $userA],
            'FETCH'
        );

        return !empty($r) && isset($r['ct']) && (int) $r['ct'] > 0;
    }

    /**
     * Check if two users are confirmed friends
     */
    public static function isFriend(int $targetUserId): bool
    {
        $currentUserId = (int) (Http::getSession('CURUSER')['id'] ?? 0);
        return self::areFriends($currentUserId, $targetUserId);
    }

    /**
     * Count total confirmed friends for a specific user
     */
    public static function countFriends(int $userId): int
    {
        return (int) new Dbexec()->run(
            "SELECT COUNT(*) FROM social WHERE status = 'yes' AND (ru = ? OR au = ?)",
            [$userId,$userId],
            "COUNT"
        );
    }

    /**
     * Count pending incoming friend requests for the current logged-in user
     */
    public static function countPendingRequests(): int
    {
        $currentUserId = Http::getSession('CURUSER')['id'] ?? 0;

        if ($currentUserId <= 0) {
            return 0;
        }

        return (int) new Dbexec()->run(
            "SELECT COUNT(*) FROM social WHERE status = 'pending' AND au = ?",
            [$currentUserId],
            "COUNT"
        );
    }

    /**
     * Get list of confirmed friends for a given user
     */
    public static function getAllFriends(int $userId): array
    {
        $q = new Dbexec()->run(
            "SELECT ru, au, aon FROM social WHERE status = 'yes' AND (ru = ? OR au = ?)",
            [$userId,$userId]
        );

        return new Dbexec()->fetchAll($q) ?: [];
    }

    /**
     * Get pending incoming friend requests for the current logged-in user
     */
    public static function getPendingRequests(): array
    {
        $currentUserId = Http::getSession('CURUSER')['id'] ?? 0;

        if ($currentUserId <= 0) {
            return [];
        }

        $q = new Dbexec()->run(
            "SELECT ru, ron FROM social WHERE status = 'pending' AND au = ?",
            [$currentUserId]
        );

        return new Dbexec()->fetchAll($q) ?: [];
    }

    /**
     * Render a modern HTML user card for a friend item
     */
    public static function renderFriendCard(array $friendData, int $profileOwnerId): string
    {
        $friendId = ($friendData['ru'] == $profileOwnerId) ? $friendData['au'] : $friendData['ru'];

        $fn = new User("id",$friendId);
        if (!$fn->status() || $fn->isDeleted()) {
            return '';
        }
        $friendsSince = Time::timeTag($friendData['aon']);
        $currentUserId = (int) (Http::getSession('CURUSER')['id'] ?? 0);
        $isOwner = ($currentUserId > 0 && $currentUserId === $profileOwnerId);
        $unfriendLabel = htmlspecialchars(Language::service()->trans('unfriend', [], 'social'), ENT_QUOTES, 'UTF-8');
        $safeNameAttr = htmlspecialchars($fn->name(), ENT_QUOTES, 'UTF-8');
        $safeAvatar = htmlspecialchars($fn->avatar(), ENT_QUOTES, 'UTF-8');
        $safeJsName = htmlspecialchars(json_encode($fn->name(), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?: '""', ENT_QUOTES, 'UTF-8');

        $unfriendBtn =$isOwner ? '
        <div class="mt-2 w-100">
            <button type="button"
                    data-unfriend-user="' . $safeNameAttr . '"
                    data-unfriend-id="' . (int) $friendId . '"
                    class="btn btn-outline-danger btn-sm w-100 rounded-pill">
                <i class="bi bi-person-x me-1"></i>' . $unfriendLabel . '
            </button>
        </div>' : '';

        return '
        <div id="friend_card_' . (int) $friendId . '" class="d-flex flex-column align-items-center text-center p-2 h-100">
            <div class="position-relative mb-2">
                <img src="' . $safeAvatar . '"
                     alt="' . $safeNameAttr . '"
                     loading="lazy"
                     decoding="async"
                     class="rounded-circle img-thumbnail shadow-sm"
                     style="width: 4.5rem; height: 4.5rem; object-fit: cover;">
            </div>
            <h6 class="mb-1 text-truncate w-100 fw-bold fs-6">
                ' . $fn->useronline(true) . '
            </h6>
            <span class="text-muted small mb-auto" style="font-size: 0.75rem;">
                <i class="bi bi-calendar-heart me-1"></i>' . $friendsSince . '
            </span>
            ' . $unfriendBtn . '
        </div>';
    }

    /**
     * Render a modern HTML user card for a pending request item
     */
    public static function renderRequestCard(array $requestData): string
    {
        $requestingUserId = (int) $requestData['ru'];
        $fn = new User('id', $requestingUserId);

        if (!$fn->status() || $fn->isDeleted() || $fn->accountStatus() === 'pending') {
            return '';
        }

        $requestedOn = Time::timeTag($requestData['ron']);
        $safeAvatar = htmlspecialchars($fn->avatar(), ENT_QUOTES, 'UTF-8');
        $safeNameAttr = htmlspecialchars($fn->name(), ENT_QUOTES, 'UTF-8');

        return '
        <div id="req_' . $requestingUserId . '" class="d-flex flex-column align-items-center text-center p-2 h-100">
            <div class="position-relative mb-2">
                <img src="' . $safeAvatar . '"
                     alt="' . $safeNameAttr . '"
                     loading="lazy"
                     decoding="async"
                     class="rounded-circle img-thumbnail shadow-sm"
                     style="width: 4.5rem; height: 4.5rem; object-fit: cover;">
            </div>
            <h6 class="mb-1 text-truncate w-100 fw-bold fs-6">
                ' . $fn->useronline(true) . '
            </h6>
            <span class="text-muted mb-2" style="font-size: 0.75rem;">
                <i class="bi bi-clock me-1"></i>' . $requestedOn . '
            </span>
            <div class="d-flex gap-2 w-100 mt-auto">
                <button type="button"
                        data-resfriend-id="' . $requestingUserId . '"
                        data-resfriend-action="1"
                        class="btn btn-primary btn-sm flex-fill rounded-pill shadow-sm">
                    Accept
                </button>
                <button type="button"
                        data-resfriend-id="' . $requestingUserId . '"
                        data-resfriend-action="0"
                        class="btn btn-outline-danger btn-sm flex-fill rounded-pill">
                    Reject
                </button>
            </div>
        </div>';
    }

    /**
     * Respond to an incoming friend request (Accept / Reject)
     */
    public static function respondToRequest(int $requestingUserId, string $action, ?Dbexec $db = null): array
    {
        $statusMap = [
            '1' => ['status' => 'yes', 'message' => 'request.accepted'],
            '0' => ['status' => 'no', 'message' => 'request.rejected'],
        ];
        $currentUserId = (int) (Http::getSession('CURUSER')['id'] ?? 0);
        if (!isset($statusMap[$action]) || $currentUserId <= 0 || $requestingUserId <= 0 || $requestingUserId === $currentUserId) {
            return ['success' => false, 'response' => Language::service()->trans('invalid.request', [], 'social')];
        }
        $updated = ($db ?? new Dbexec(true))->run(
            "UPDATE social SET status = ?, aon = ? WHERE ru = ? AND au = ? AND status = 'pending'",
            [$statusMap[$action]['status'], Time::datetimeNow(), $requestingUserId, $currentUserId],
            'STATUS'
        );
        return [
            'success' => $updated,
            'response' => Language::service()->trans($updated ? $statusMap[$action]['message'] : 'request.not.pending', [], 'social'),
        ];
    }

    /**
     * Send a new friend request to another user
     */
    public static function sendRequest(int $targetUserId, ?Dbexec $db = null): array
    {
        $currentUserId = (int) (Http::getSession('CURUSER')['id'] ?? 0);
        $lang = Language::service();
        if ($currentUserId <= 0 || $targetUserId <= 0 || $targetUserId === $currentUserId) {
            return ['success' => false, 'response' => $lang->trans('invalid.request', [], 'social')];
        }
        $db ??= new Dbexec(true);
        if (!$db->begin()) throw new RuntimeException('Could not start friend request transaction');
        try {
            $users = $db->run("SELECT id FROM users WHERE id IN (?, ?) AND deleted = 0 AND status <> 'deleted' ORDER BY id FOR UPDATE", [$currentUserId, $targetUserId], 'ALL');
            if (count($users) !== 2) {
                $db->rollBack();
                return ['success' => false, 'response' => $lang->trans('invalid.request', [], 'social')];
            }
            $rows = $db->run(
                'SELECT id, ru, status FROM social WHERE (ru = ? AND au = ?) OR (ru = ? AND au = ?) ORDER BY id DESC',
                [$currentUserId, $targetUserId, $targetUserId, $currentUserId],
                'ALL'
            );
            $rejectedId = null;
            foreach ($rows as $row) {
                if ($row['status'] === 'yes' || $row['status'] === 'pending') {
                    $db->rollBack();
                    $key = $row['status'] === 'pending' && (int) $row['ru'] !== $currentUserId ? 'request.incoming' : 'request.exists';
                    return ['success' => false, 'response' => $lang->trans($key, [], 'social')];
                }
                if ($rejectedId === null && (int) $row['ru'] === $currentUserId && $row['status'] === 'no') $rejectedId = (int) $row['id'];
            }
            $now = Time::datetimeNow();
            if ($rejectedId !== null) {
                $db->run("UPDATE social SET status = 'pending', ron = ?, aon = ?, rem = 'no', remon = NULL WHERE id = ?", [$now, $now, $rejectedId]);
            } else {
                $db->run("INSERT INTO social (ru, au, ron, aon) VALUES (?, ?, ?, ?)", [$currentUserId, $targetUserId, $now, $now]);
            }
            if (!$db->commit()) throw new RuntimeException('Could not commit friend request');
            return ['success' => true, 'response' => $lang->trans('request.sent', [], 'social')];
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
}
