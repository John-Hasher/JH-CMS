<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Auth\Register;
use JH\Language;
use JH\Staff\Panel\Audit;
use JH\Staff\Panel\Context;
use JH\Staff\Panel\Panel;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;
use JH\User\AccountControl;
use JH\User\Permissions;
use JH\User\User;
use PDO;

/**
 * Search, filter, and edit user accounts from the Staff Panel:
 * profile & account details, password reset, security tools (2FA reset, unlock password login,
 * force logout, confirm), watch list, bans, warnings, and soft-delete/restore.
 */
final class UserAccountsSection extends Section
{
    private const int PAGE_SIZE = 25;

    private const array FILTERS = ['all', 'pending', 'disabled', 'banned', 'locked', 'warned', 'deleted'];

    public function key(): string
    {
        return 'user-accounts';
    }

    public function title(): string
    {
        return self::t('accounts.title');
    }

    public function icon(): string
    {
        return 'bi-person-lines-fill';
    }

    public function order(): int
    {
        return 21;
    }

    public function permission(): string
    {
        return 'staff.users.manage';
    }

    public function canAccess(array $user): bool
    {
        return Permissions::can($user, 'staff.users.manage')
            || Permissions::can($user, 'users.edit')
            || Permissions::can($user, 'users.delete');
    }

    public function group(): string
    {
        return self::t('group.access.control');
    }

    public function description(): string
    {
        return self::t('accounts.description');
    }

    public function summary(Context $ctx): ?string
    {
        try {
            $count = (int) $ctx->db->run('SELECT COUNT(*) FROM users WHERE deleted = 0', null, 'COUNT');
            return self::t('accounts.summary', ['%count%' => $count]);
        } catch (\Throwable) {
            return null;
        }
    }

    public function permissions(): array
    {
        return [$this->permission() => self::t('accounts.permission')];
    }

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->listing($ctx),
            'edit'       => $ctx->isPost() ? $this->saveAccount($ctx) : $this->form($ctx),
            'tool'       => $ctx->isPost() ? $this->runTool($ctx) : Result::notFound(),
            default      => Result::notFound(),
        };
    }

    // ---- paginated list & filters ----

    private function listing(Context $ctx): Result
    {
        $q      = trim((string) ($ctx->query['q'] ?? ''));
        $filter = (string) ($ctx->query['filter'] ?? 'all');
        if (!\in_array($filter, self::FILTERS, true)) {
            $filter = 'all';
        }
        $page = max(1, (int) ($ctx->query['page'] ?? 1));

        $clauses = [];
        $params  = [];

        if ($q !== '') {
            $like = '%' . addcslashes($q, '%_\\') . '%';
            if (preg_match('/^#?(\d+)$/', $q, $m)) {
                $clauses[] = '(u.id = ? OR u.username LIKE ? OR u.email LIKE ?)';
                $params[]  = (int) $m[1];
                $params[]  = $like;
                $params[]  = $like;
            } else {
                $clauses[] = '(u.username LIKE ? OR u.email LIKE ? OR u.ip LIKE ?)';
                $params[]  = $like;
                $params[]  = $like;
                $params[]  = $like;
            }
        }

        match ($filter) {
            'pending'  => $clauses[] = "u.status = 'pending'",
            'disabled' => $clauses[] = "u.enabled = 'no'",
            'banned'   => $clauses[] = 'u.banned = 1 AND (u.ban_until IS NULL OR u.ban_until > NOW())',
            'locked'   => $clauses[] = 'COALESCE(a.password_locked, 0) = 1',
            'warned'   => $clauses[] = "u.warned = 'yes'",
            'deleted'  => $clauses[] = 'u.deleted = 1',
            default    => null,
        };

        $where = $clauses !== [] ? implode(' AND ', $clauses) : '1 = 1';

        $total = (int) $ctx->db->run(
            "SELECT COUNT(*)
               FROM users u
               LEFT JOIN auth a ON a.id = u.id
              WHERE {$where}",
            $params ?: null,
            'COUNT'
        );

        $totalPages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page       = min($page, $totalPages);
        $offset     = ($page - 1) * self::PAGE_SIZE;
        $orderBy    = $q !== '' ? 'u.username ASC, u.id ASC' : 'u.id DESC';

        $rows = $ctx->db->run(
            "SELECT u.id, u.username, u.email, u.status, u.enabled, u.class, u.ip, u.added, u.last_access,
                    u.warned, u.forumbanned, u.banned, u.ban_until, u.deleted,
                    COALESCE(r.name, '') AS role_name,
                    COALESCE(a.password_locked, 0) AS password_locked
               FROM users u
               LEFT JOIN roles r ON r.id = u.class
               LEFT JOIN auth a ON a.id = u.id
              WHERE {$where}
              ORDER BY {$orderBy}
              LIMIT " . self::PAGE_SIZE . ' OFFSET ' . $offset,
            $params ?: null,
            'ALL'
        );

        $watchedMap = array_flip(AccountControl::watchedIds());
        $users      = [];
        foreach (\is_array($rows) ? $rows : [] as $row) {
            $uid = (int) $row['id'];
            $row['ban_active'] = AccountControl::banActive($row);
            $row['watched']    = isset($watchedMap[$uid]);
            $users[]           = $row;
        }

        return Result::view('sections/user-accounts.latte', [
            'view'          => 'list',
            'q'             => $q,
            'filter'        => $filter,
            'filters'       => self::FILTERS,
            'users'         => $users,
            'total'         => $total,
            'page'          => $page,
            'totalPages'    => $totalPages,
            'me'            => $ctx->userId(),
            'canAssignRole' => $ctx->can('staff.users.assign'),
            'rolesBase'     => Panel::BASE . 'users/',
        ]);
    }

    // ---- edit form ----

    private function form(Context $ctx, array $errors = [], array $old = []): Result
    {
        $target = $this->loadTarget($ctx);
        if ($target === null) {
            return Result::notFound();
        }

        $userId     = (int) $target['id'];
        $roleId     = (int) $target['class'];
        $isSelf     = $userId === $ctx->userId();
        $effective  = $this->effectiveKeys($ctx, $userId, $roleId);
        $manageable = $effective !== null && $ctx->canAll($effective);
        $canEdit    = $this->canEditAccounts($ctx);
        $canDelete  = $ctx->can('users.delete');
        $editable   = !$isSelf && $manageable && $canEdit;

        $control       = new AccountControl($ctx->db);
        $accountStatus = $control->status($userId);

        $hasTotp      = false;
        $passkeyCount = 0;
        try {
            $hasTotp      = (int) $ctx->db->run('SELECT COUNT(*) FROM user_totp WHERE user_id = ?', [$userId], 'COUNT') > 0;
            $passkeyCount = (int) $ctx->db->run('SELECT COUNT(*) FROM pkauth WHERE userid = ?', [$userId], 'COUNT');
        } catch (\Throwable) {
        }

        $countries = [];
        try {
            $countries = $ctx->db->run('SELECT id, name FROM countries ORDER BY name, id', null, 'ALL') ?: [];
        } catch (\Throwable) {
        }

        $banHistory = [];
        $warnings   = [];
        try {
            $banHistory = $ctx->db->run(
                'SELECT b.created_at, b.ban_until, b.reason, b.lifted_at, COALESCE(u.username, CONCAT(\'#\', b.banned_by)) AS by_name
                   FROM user_bans b LEFT JOIN users u ON u.id = b.banned_by
                  WHERE b.user_id = ? ORDER BY b.id DESC LIMIT 10',
                [$userId],
                'ALL'
            ) ?: [];
            $warnings = $ctx->db->run(
                'SELECT w.added, w.expiry, w.reason, w.type, COALESCE(u.username, CONCAT(\'#\', w.warnedby)) AS by_name
                   FROM warnings w LEFT JOIN users u ON u.id = w.warnedby
                  WHERE w.userid = ? ORDER BY w.id DESC LIMIT 10',
                [$userId],
                'ALL'
            ) ?: [];
        } catch (\Throwable) {
        }

        $formValues = [
            'username'     => (string) ($old['username'] ?? $target['username']),
            'email'        => (string) ($old['email'] ?? $target['email']),
            'title'        => (string) ($old['title'] ?? ($target['title'] ?? '')),
            'avatar'       => (string) ($old['avatar'] ?? ($target['avatar'] ?? '')),
            'signature'    => (string) ($old['signature'] ?? ($target['signature'] ?? '')),
            'country'      => (int) ($old['country'] ?? ($target['country'] ?? 0)),
            'privacy'      => (string) ($old['privacy'] ?? ($target['privacy'] ?? 'normal')),
            'status'       => (string) ($old['status'] ?? ($target['status'] ?? 'confirmed')),
            'enabled'      => (string) ($old['enabled'] ?? ($target['enabled'] ?? 'yes')),
            'warned'       => (string) ($old['warned'] ?? ($target['warned'] ?? 'no')),
            'forumbanned'  => (string) ($old['forumbanned'] ?? ($target['forumbanned'] ?? 'no')),
            'hideshoutbox' => (string) ($old['hideshoutbox'] ?? ($target['hideshoutbox'] ?? 'no')),
        ];

        return Result::view('sections/user-accounts.latte', [
            'view'          => 'form',
            'target'        => $target,
            'form'          => $formValues,
            'profileHide'   => \is_array($old['profile_hide'] ?? null)
                ? $old['profile_hide']
                : \JH\User\ProfileVisibility::decode(isset($target['profile_hide_options']) ? (string) $target['profile_hide_options'] : null),
            'countries'     => $countries,
            'isSelf'        => $isSelf,
            'manageable'    => $manageable,
            'editable'      => $editable,
            'canDelete'     => !$isSelf && $manageable && $canDelete,
            'accountStatus' => $accountStatus,
            'hasTotp'       => $hasTotp,
            'passkeyCount'  => $passkeyCount,
            'banHistory'    => $banHistory,
            'warnings'      => $warnings,
            'errors'        => $errors,
            'canAssignRole' => $ctx->can('staff.users.assign'),
            'roleEditUrl'   => Panel::BASE . "users/edit/{$userId}/",
            'watchlistUrl'  => Panel::BASE . "watchlist/log/{$userId}/",
        ]);
    }

    // ---- save account fields ----

    private function saveAccount(Context $ctx): Result
    {
        $target = $this->loadTarget($ctx);
        if ($target === null) {
            return Result::notFound();
        }

        $userId      = (int) $target['id'];
        $oldUsername = (string) $target['username'];
        $roleId      = (int) $target['class'];
        $editUrl     = $ctx->baseUrl . "edit/{$userId}/";

        if (!$this->canEditAccounts($ctx)) {
            return Result::redirect($editUrl, self::t('user.edit.denied'), 'danger');
        }
        if ($userId === $ctx->userId()) {
            return Result::redirect($editUrl, self::t('accounts.self.denied'), 'danger');
        }
        $effective = $this->effectiveKeys($ctx, $userId, $roleId);
        if ($effective === null || !$ctx->canAll($effective)) {
            return Result::redirect($editUrl, self::t('user.edit.denied'), 'danger');
        }

        $username     = $ctx->str('username');
        $email        = strtolower($ctx->str('email'));
        $title        = $ctx->str('title');
        $avatar       = $ctx->str('avatar');
        $signature    = $ctx->str('signature');
        $country      = max(0, (int) ($ctx->post['country'] ?? 0));
        $privacy      = $ctx->str('privacy');
        $status       = $ctx->str('status');
        $enabled      = ($ctx->post['enabled'] ?? 'no') === 'yes' ? 'yes' : 'no';
        $warned       = ($ctx->post['warned'] ?? 'no') === 'yes' ? 'yes' : 'no';
        $forumbanned  = ($ctx->post['forumbanned'] ?? 'no') === 'yes' ? 'yes' : 'no';
        $hideshoutbox = ($ctx->post['hideshoutbox'] ?? 'no') === 'yes' ? 'yes' : 'no';
        $changePass   = ($ctx->post['change_password'] ?? '') === '1';
        $newPassword  = (string) ($ctx->post['new_password'] ?? '');
        $profileHide  = \JH\User\ProfileVisibility::fromPost($ctx->post);

        $submitted = [
            'username'     => $username,
            'email'        => $email,
            'title'        => $title,
            'avatar'       => $avatar,
            'signature'    => $signature,
            'country'      => $country,
            'privacy'      => $privacy,
            'status'       => $status,
            'enabled'      => $enabled,
            'warned'       => $warned,
            'forumbanned'  => $forumbanned,
            'hideshoutbox' => $hideshoutbox,
            'profile_hide' => $profileHide,
        ];

        $errors = [];

        if ($username !== $oldUsername) {
            $reg = new Register();
            $sameCaseChangeOnly = strtolower($username) === strtolower($oldUsername);
            if (!$reg->validateUsername($username, !$sameCaseChangeOnly)) {
                $errors[] = implode(' ', $reg->getErrors()) ?: self::t('accounts.error.username');
            }
        }

        if ($email === '' || mb_strlen($email) > 80 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = self::t('accounts.error.email');
        } elseif (strtolower($email) !== strtolower((string) $target['email'])) {
            $dup = (int) $ctx->db->run(
                'SELECT COUNT(*) FROM users WHERE LOWER(email) = ? AND id != ?',
                [$email, $userId],
                'COUNT'
            );
            if ($dup > 0) {
                $errors[] = self::t('accounts.error.email.duplicate');
            }
        }

        if (mb_strlen($title) > 30) {
            $errors[] = self::t('accounts.error.title');
        }
        if (mb_strlen($avatar) > 100) {
            $errors[] = self::t('accounts.error.avatar');
        }
        if (mb_strlen($signature) > 200) {
            $errors[] = self::t('accounts.error.signature');
        }
        if ($country > 0) {
            $countryExists = $ctx->db->run('SELECT id FROM countries WHERE id = ?', [$country], 'FETCH');
            if (!\is_array($countryExists)) {
                $errors[] = self::t('accounts.error.country');
            }
        }
        if (!\in_array($privacy, ['normal', 'low', 'strong'], true)) {
            $privacy = 'normal';
        }
        if (!\in_array($status, ['confirmed', 'pending'], true)) {
            $status = (string) ($target['status'] ?? 'confirmed');
        }
        if ($changePass && !Register::passwordMeetsRequirements($newPassword)) {
            $errors[] = self::t('accounts.error.password');
        }

        if ($errors !== []) {
            return $this->form($ctx, $errors, $submitted);
        }

        $candidates = [
            'username'             => $username,
            'email'                => $email,
            'title'                => $title,
            'avatar'               => $avatar,
            'signature'            => $signature,
            'country'              => $country,
            'privacy'              => $privacy,
            'status'               => $status,
            'enabled'              => $enabled,
            'warned'               => $warned,
            'forumbanned'          => $forumbanned,
            'hideshoutbox'         => $hideshoutbox,
            'profile_hide_options' => \JH\User\ProfileVisibility::encode($profileHide),
        ];

        $sets    = [];
        $params  = [];
        $changed = [];
        foreach ($candidates as $col => $newVal) {
            $oldVal = $target[$col] ?? '';
            if ((string) ($newVal ?? '') !== (string) $oldVal) {
                $sets[]        = "`{$col}` = ?";
                $params[]      = $newVal;
                $changed[$col] = ['from' => $oldVal, 'to' => $newVal];
            }
        }

        if ($sets === [] && !$changePass) {
            return Result::redirect($editUrl, self::t('accounts.no.changes'), 'info');
        }

        $ctx->db->begin();
        if ($sets !== []) {
            $ctx->db->run(
                'UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?',
                [...$params, $userId]
            );
        }
        if ($changePass) {
            $hash  = password_hash($newPassword, PASSWORD_ARGON2ID);
            $token = bin2hex(random_bytes(26));
            $ctx->db->run(
                'INSERT INTO auth (id, password, token, ptoken, expiry, failed_logins, password_locked)
                 VALUES (?, ?, ?, NULL, NULL, 0, 0)
                 ON DUPLICATE KEY UPDATE
                    password = VALUES(password),
                    token = VALUES(token),
                    ptoken = NULL,
                    expiry = NULL,
                    failed_logins = 0,
                    password_locked = 0',
                [$userId, $hash, $token]
            );
            $changed['password'] = 'reset';
        }
        Audit::log($ctx, 'user.account.edit', "user:{$userId} {$username}", $changed);
        $ctx->db->commit();

        $this->flushUserCaches($userId, $oldUsername, $username);

        return Result::redirect($editUrl, self::t('accounts.saved'));
    }

    // ---- moderation & security tools ----

    private function runTool(Context $ctx): Result
    {
        $target = $this->loadTarget($ctx);
        if ($target === null) {
            return Result::notFound();
        }

        $userId   = (int) $target['id'];
        $username = (string) $target['username'];
        $roleId   = (int) $target['class'];
        $editUrl  = $ctx->baseUrl . "edit/{$userId}/";

        if ($userId === $ctx->userId()) {
            return Result::redirect($editUrl, self::t('accounts.self.denied'), 'danger');
        }
        $effective = $this->effectiveKeys($ctx, $userId, $roleId);
        if ($effective === null || !$ctx->canAll($effective)) {
            return Result::redirect($editUrl, self::t('user.edit.denied'), 'danger');
        }

        $tool           = $ctx->str('ctl');
        $isDeleteAction = \in_array($tool, ['delete', 'restore'], true);
        if ($isDeleteAction && !$ctx->can('users.delete')) {
            return Result::redirect($editUrl, self::t('accounts.delete.denied'), 'danger');
        }
        if (!$isDeleteAction && !$this->canEditAccounts($ctx)) {
            return Result::redirect($editUrl, self::t('user.edit.denied'), 'danger');
        }

        $control = new AccountControl($ctx->db);
        $actorId = $ctx->userId();
        $reason  = $ctx->str('reason');

        switch ($tool) {
            case 'confirm':
                $control->confirmAccount($userId);
                Audit::log($ctx, 'user.confirm', "user:{$userId} {$username}");
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.confirmed'));

            case 'unlock_password':
                $control->unlockPasswordLogin($userId);
                Audit::log($ctx, 'user.unlock_password', "user:{$userId} {$username}");
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.unlocked'));

            case 'logout':
                $control->forceLogout($userId);
                Audit::log($ctx, 'user.force_logout', "user:{$userId} {$username}");
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.logged_out'));

            case 'reset2fa':
                $control->reset2fa($userId);
                Audit::log($ctx, 'user.reset_2fa', "user:{$userId} {$username}");
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.2fa_reset'));

            case 'watch':
                $control->watch($userId, $actorId, $reason);
                Audit::log($ctx, 'user.watch', "user:{$userId} {$username}", ['reason' => $reason]);
                return Result::redirect($editUrl, self::t('accounts.tool.watched'));

            case 'unwatch':
                $control->unwatch($userId);
                Audit::log($ctx, 'user.unwatch', "user:{$userId} {$username}");
                return Result::redirect($editUrl, self::t('accounts.tool.unwatched'));

            case 'ban':
                $custom = $ctx->str('ban_custom');
                $choice = $custom !== '' ? $custom : $ctx->str('ban_days');
                $days   = $choice === 'perm'
                    ? null
                    : filter_var($choice, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
                if ($reason === '' || ($choice !== 'perm' && $days === false)) {
                    return Result::redirect($editUrl, self::t('accounts.error.ban'), 'danger');
                }
                $control->ban($userId, $actorId, $reason, $days === false ? null : $days);
                Audit::log($ctx, 'user.ban', "user:{$userId} {$username}", ['days' => $days ?? 'permanent', 'reason' => $reason]);
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.banned'));

            case 'unban':
                $control->unban($userId, $actorId);
                Audit::log($ctx, 'user.unban', "user:{$userId} {$username}");
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.unbanned'));

            case 'warn':
                $days = filter_var($ctx->str('expiry'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
                if ($reason === '' || $days === false) {
                    return Result::redirect($editUrl, self::t('accounts.error.warn'), 'danger');
                }
                $warnType = $ctx->str('type') ?: 'Warning';
                $control->warn($userId, $actorId, $reason, $days, $warnType);
                Audit::log($ctx, 'user.warn', "user:{$userId} {$username}", ['days' => $days, 'type' => $warnType, 'reason' => $reason]);
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.warned'));

            case 'delete':
                if ($reason === '') {
                    return Result::redirect($editUrl, self::t('accounts.error.delete_reason'), 'danger');
                }
                $control->softDelete($userId, $reason);
                Audit::log($ctx, 'user.soft_delete', "user:{$userId} {$username}", ['reason' => $reason]);
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.deleted'));

            case 'restore':
                $control->restore($userId);
                Audit::log($ctx, 'user.restore', "user:{$userId} {$username}");
                $this->flushUserCaches($userId, $username);
                return Result::redirect($editUrl, self::t('accounts.tool.restored'));

            default:
                return Result::notFound();
        }
    }

    // ---- helpers ----

    private function canEditAccounts(Context $ctx): bool
    {
        return $ctx->can('staff.users.manage') || $ctx->can('users.edit');
    }

    private function loadTarget(Context $ctx): ?array
    {
        if ($ctx->id === null || $ctx->id <= 0) {
            return null;
        }
        $row = $ctx->db->run(
            'SELECT u.id, u.username, u.email, u.status, u.enabled, u.class, u.title, u.avatar, u.signature,
                    u.country, u.privacy, u.warned, u.forumbanned, u.hideshoutbox, u.profile_hide_options,
                    u.ip, u.added, u.last_login, u.last_access,
                    COALESCE(r.name, \'\') AS role_name
               FROM users u
               LEFT JOIN roles r ON r.id = u.class
              WHERE u.id = ?',
            [$ctx->id],
            'FETCH'
        );
        return \is_array($row) ? $row : null;
    }

    /** @return list<string>|null */
    private function effectiveKeys(Context $ctx, int $userId, int $roleId): ?array
    {
        $role = $ctx->db->run(
            'SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?',
            [$roleId],
            'ALL',
            PDO::FETCH_COLUMN
        );
        $ovr = $ctx->db->run(
            'SELECT p.perm_key, up.allowed FROM user_permissions up JOIN permissions p ON p.id = up.permission_id WHERE up.user_id = ?',
            [$userId],
            'ALL',
            PDO::FETCH_KEY_PAIR
        );
        if (!\is_array($role) || !\is_array($ovr)) {
            return null;
        }

        $set = array_fill_keys($role, true);
        foreach ($ovr as $key => $allowed) {
            if ((int) $allowed === 1) {
                $set[$key] = true;
            } else {
                unset($set[$key]);
            }
        }
        return array_map('strval', array_keys($set));
    }

    private function flushUserCaches(int $userId, string $oldUsername, string $newUsername = ''): void
    {
        Panel::forgetUser($userId, $oldUsername);
        if ($newUsername !== '' && $newUsername !== $oldUsername) {
            Panel::forgetUser($userId, $newUsername);
        }
        User::clearMemoryCache();
    }

    private static function t(string $key, array $params = []): string
    {
        return Language::service()->trans($key, $params, 'staff');
    }
}
