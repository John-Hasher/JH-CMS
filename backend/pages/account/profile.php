<?php
use JH\Http;
use JH\Security\Csrf;
use JH\Common\Config;
use JH\Language;
use JH\Log;
use JH\Network\Network;
use JH\Theme\View;
use JH\Misc\Misc;
use JH\Common\Time;
use JH\User\Social;

$site_config = Config::siteConfig();
$lang        = Language::service();
$curuser     = Http::getSession('CURUSER');
$csrfKey     = 'auth_token';
$csrf        = new Csrf($csrfKey, 'HTTP_X_CSRF_TOKEN');

$usern = Http::attribute('usern');
$pg    = Http::attribute('pg', null);

// ---------------------------------------------------------------------------
// 1. Load target user
// ---------------------------------------------------------------------------
if (empty($usern)) {
    Misc::showError();
}
$user = new JH\User\User('u', $usern);
if (!$user->status()) {
    Misc::showError();
}

$id        = (int) $user->id();
$name      = (string) $user->name();
$canEdit   = permission('users.edit');
$canDelete = permission('users.delete');
$isStaff   = $canEdit || $canDelete;
$isOwner   = (int) ($curuser['id'] ?? 0) === $id;
$isAdmin   = permission('admin.full');
$actorSort = (int) ((new JH\DB\Dbexec())->run('SELECT staff_sort FROM roles WHERE id = ? LIMIT 1', [(int) ($curuser['class'] ?? 0)], 'FETCH')['staff_sort'] ?? 0);
$canManage = !$isOwner && ($isAdmin || (!$user->can('staff.panel') && $actorSort > (int) $user->class()));
$canAssignRole = static function (int $roleId, int $roleSort) use ($isAdmin, $actorSort, $curuser): bool {
    if ($isAdmin) {
        return true;
    }
    if ($roleSort >= $actorSort || !is_array($curuser)) {
        return false;
    }
    foreach (array_keys(JH\User\Permissions::forRole($roleId)) as $permKey) {
        if (!JH\User\Permissions::can($curuser, (string) $permKey)) {
            return false;
        }
    }
    return true;
};
$base      = '/user/' . urlencode($name) . '/';

// ---------------------------------------------------------------------------
// 2. Access checks
// ---------------------------------------------------------------------------
//($curuser['view_users'] ?? '') === 'no'
if (!permission('users.view') && !$isOwner) {
    Misc::showError();
}
if (($user->activated() === 'no' || $user->userstatus() === 'pending') && !$isStaff) {
    Misc::showError(null, $lang->trans('error.account_disabled', [], 'error'));
}

// ---------------------------------------------------------------------------
// 3. Which tab?
// ---------------------------------------------------------------------------
$tab = match ($pg) {
    null, ''    => 'profile',
    'uploads'   => 'uploads',
    'friends'   => 'friends',
    'blog'      => 'blog',
    'prcontrol' => 'prcontrol',
    'reputation' => 'reputation',
    default     => null,
};
$profileHide = $user->profileHideOptions();
if ($tab === null || ($tab === 'prcontrol' && !$isStaff) || ($tab === 'reputation' && !$isStaff && !$isOwner)
    || ($tab === 'uploads' && !Config::featureEnabled('torrents_enabled'))
    || ($tab === 'blog' && !Config::featureEnabled('blog_enabled'))
    || (!$isStaff && \JH\User\ProfileVisibility::isTabHidden($profileHide, $tab))) {
    Misc::showError();
}

// ---------------------------------------------------------------------------
// 4. Staff update (POST, CSRF protected)
// ---------------------------------------------------------------------------
$alert = null;
$flash = Http::getSession('profile_flash', null);
if (is_array($flash)) {
    $alert = $flash;
    Http::setSession('profile_flash', null);
}

// Account controls (ban, warn, watch, tools => users.edit; delete, restore => users.delete).
$ctl = Http::method() === 'POST' ? Http::post('ctl', null) : null;
if ($ctl !== null && $isStaff) {
    $flashTo = static function (string $type, string $text) use ($base): never {
        Http::setSession('profile_flash', ['type' => $type, 'text' => $text]);
        Http::redirect($base . 'prcontrol/');
    };
    if (!$csrf->verifyRequest()) {
        $flashTo('warning', 'Session expired. Please refresh the page and try again.');
    }
    $me = (int) ($curuser['id'] ?? 0);
    // Staff accounts can only be controlled by an admin, and nobody controls their own account here.
    if (!$canManage) {
        $flashTo('danger', 'You cannot manage this account.');
    }
    $isDeleteAction = in_array($ctl, ['delete', 'restore'], true);
    if ($isDeleteAction && !$canDelete) {
        $flashTo('danger', 'You are not allowed to delete accounts.');
    }
    if (!$isDeleteAction && !$canEdit) {
        $flashTo('danger', 'You are not allowed to edit accounts.');
    }
    $control = new JH\User\AccountControl();
    $reason  = trim((string) Http::post('reason', ''));
    $logLine = static fn(string $what) => (new Log())->warning('staff', $what, ['staff' => $me, 'target' => $id, 'ip' => Network::getIP()]);

    try {
        $clearUserCache = static function () use ($id, $name): void {
            JH\User\User::invalidateCache($id, $name);
            JH\Init\Init::invalidateAuthState($id);
        };
        switch ($ctl) {
            case 'ban':
                $custom = trim((string) Http::post('ban_custom', ''));
                $choice = $custom !== '' ? $custom : (string) Http::post('ban_days', '');
                $days   = $choice === 'perm' ? null : filter_var($choice, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
                if ($reason === '' || ($choice !== 'perm' && $days === false)) {
                    $flashTo('danger', 'A reason and a valid duration are required to ban an account.');
                }
                $control->ban($id, $me, $reason, $days);
                $clearUserCache();
                $logLine('ban');
                $flashTo('success', 'Account banned.');
            case 'unban':
                $control->unban($id, $me);
                $clearUserCache();
                $logLine('unban');
                $flashTo('success', 'Ban lifted.');
            case 'delete':
            case 'restore':
                if (!permission('users.delete')) {
                    $flashTo('danger', 'You are not allowed to delete accounts.');
                }
                if ($ctl === 'delete') {
                    if ($reason === '') {
                        $flashTo('danger', 'A reason is required to delete an account.');
                    }
                    $control->softDelete($id, $reason);
                    $clearUserCache();
                    $logLine('soft delete');
                    $flashTo('success', 'Account marked as deleted. All records were kept.');
                }
                $control->restore($id);
                $clearUserCache();
                $logLine('restore');
                $flashTo('success', 'Account restored.');
            case 'watch':
                $control->watch($id, $me, $reason);
                $flashTo('success', 'User added to the watch list.');
            case 'unwatch':
                $control->unwatch($id);
                $flashTo('success', 'User removed from the watch list.');
            case 'warn':
                $days = filter_var(Http::post('expiry', ''), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3650]]);
                if ($reason === '' || $days === false) {
                    $flashTo('danger', 'A reason and the number of days are required for a warning.');
                }
                $warnType = trim((string) Http::post('type', '')) ?: 'Warning';
                $control->warn($id, $me, $reason, $days, $warnType);
                $clearUserCache();
                $logLine('warning');
                $flashTo('success', 'Warning added.');
            case 'reset2fa':
                $control->reset2fa($id);
                $clearUserCache();
                $logLine('2fa reset');
                $flashTo('success', 'Two-factor authentication was turned off for this user.');
            case 'confirm':
                $control->confirmAccount($id);
                $clearUserCache();
                $logLine('account confirmed');
                $flashTo('success', 'Account confirmed and enabled.');
            case 'logout':
                $control->forceLogout($id);
                $clearUserCache();
                $logLine('force logout');
                $flashTo('success', 'The user will be signed out on their next request.');
            case 'unlock_password':
                $control->unlockPasswordLogin($id);
                $clearUserCache();
                $logLine('unlock password login');
                $flashTo('success', 'Password login unlocked and failed attempts cleared.');
            default:
                $flashTo('danger', 'Unknown action.');
        }
    } catch (Throwable $e) {
        (new Log())->warning('staff', 'Account control failed: ' . $e->getMessage(), ['staff' => $me, 'target' => $id]);
        $flashTo('danger', 'The action failed. Make sure database/029_user_account_control.sql was applied.');
    }
}
if (Http::method() === 'POST' && $canEdit && Http::post('uaction', null) !== null) {
    $flashAccount = static function (string $type, string $text, ?string $targetBase = null) use ($base): never {
        Http::setSession('profile_flash', ['type' => $type, 'text' => $text]);
        Http::redirect(($targetBase ?? $base) . 'prcontrol/');
    };

    if (!$csrf->verifyRequest()) {
        (new Log())->warning('staff', 'CSRF check failed on user edit', [
            'staff'  => $curuser['id'] ?? 0,
            'target' => $id,
            'ip'     => Network::getIP(),
        ]);
        $flashAccount('warning', 'Session expired. Please refresh the page and try again.');
    }

    if ($isOwner) {
        $flashAccount('danger', 'Use Account Settings to edit your own account.');
    }

    if (!$isAdmin && $actorSort <= (int) $user->class()) {
        $flashAccount('danger', 'You cannot manage this account.');
    }

    $qry      = [];
    $newuname = $name;

    $uname = Http::post('uname', null);
    if ($uname !== null) {
        $uname = trim((string) $uname);
        if ($uname !== $name) {
            if (!(new JH\Auth\Register())->validateUsername($uname, false)) {
                $flashAccount('danger', 'Invalid or already taken username.');
            }
            $newuname = $uname;
            $qry[]    = [$uname, $name, 'username'];
        }
    }
    if (($v = Http::post('title',  null)) !== null) { $qry[] = [trim((string) $v), $user->usertitle(true), 'title']; }
    if (($v = Http::post('email',  null)) !== null) {
        $v = trim((string) $v);
        if ($v !== $user->email()) {
            if ($v === '' || !filter_var($v, FILTER_VALIDATE_EMAIL)) {
                $flashAccount('danger', 'Please enter a valid email address.');
            }
            $qry[] = [$v, $user->email(), 'email'];
        }
    }
    if (($v = Http::post('avatar', null)) !== null) {
        $avatarVal = trim((string) $v);
        if ($avatarVal !== '' && !(str_starts_with($avatarVal, '/') && !str_starts_with($avatarVal, '//')) && !preg_match('~^https://~i', $avatarVal)) {
            $flashAccount('danger', 'Avatar URL must be a relative path or HTTPS URL.');
        }
        $qry[] = [$avatarVal, $user->avatar(), 'avatar'];
    }

    $canSetClassPost = $isAdmin || (!$isOwner && $actorSort > (int) $user->class());
    if ($canSetClassPost && ($v = Http::post('class', null)) !== null) {
        $newClass = filter_var($v, FILTER_VALIDATE_INT);
        if ($newClass !== false && $newClass >= 1) {
            $roleRow = (new JH\DB\Dbexec())->run('SELECT id, staff_sort FROM roles WHERE id = ? LIMIT 1', [$newClass], 'FETCH');
            if (is_array($roleRow) && $canAssignRole((int) $roleRow['id'], (int) $roleRow['staff_sort'])) {
                $qry[] = [(int) $roleRow['id'], $user->rankid(), 'class'];
            }
        }
    }

    $passwordHash = null;
    if (Http::post('passbox', null) === 'yes') {
        $newPassword = (string) Http::post('password', '');
        if (!JH\Auth\Register::passwordMeetsRequirements($newPassword)) {
            $flashAccount('warning', 'Password must be 8–256 characters and include a letter, a number, and a special character.');
        }
        $passwordHash = password_hash($newPassword, PASSWORD_ARGON2ID);
    }
    if (($v = Http::post('accountstatus', null)) !== null) { $qry[] = [$v === 'yes' ? 'yes' : 'no', $user->activated(), 'enabled']; }
    if (($v = Http::post('warned',        null)) !== null) { $qry[] = [$v === 'yes' ? 'yes' : 'no', $user->warned(),    'warned']; }
    if (($v = Http::post('forumbanned',   null)) !== null) { $qry[] = [$v === 'yes' ? 'yes' : 'no', $user->forumban(),  'forumbanned']; }

    $sets = [];
    $params = [];
    foreach ($qry as [$newVal, $oldVal, $col]) {
        if ((string) $newVal !== (string) $oldVal) {
            $sets[] = "`{$col}` = ?";
            $params[] = $newVal;
        }
    }
    if ($sets !== [] || $passwordHash !== null) {
        $dbExec = new JH\DB\Dbexec();
        if ($sets !== []) {
            $dbExec->run('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id = ?', [...$params, $id]);
        }
        if ($passwordHash !== null) {
            $dbExec->run(
                'INSERT INTO auth (id, password, token, ptoken, expiry, failed_logins, password_locked)
                 VALUES (?, ?, ?, NULL, NULL, 0, 0)
                 ON DUPLICATE KEY UPDATE password = VALUES(password), token = VALUES(token), ptoken = NULL, expiry = NULL, failed_logins = 0, password_locked = 0',
                [$id, $passwordHash, bin2hex(random_bytes(26))]
            );
        }
        JH\User\User::invalidateCache($id, $name);
        JH\Init\Init::invalidateAuthState($id);
        if ($newuname !== $name) {
            JH\User\User::invalidateCache($id, $newuname);
        }
        $csrf->refreshToken();
        $flashAccount('success', 'Account updated.', $site_config['SITEURL'] . '/user/' . urlencode($newuname) . '/');
    }
    $flashAccount('info', 'Nothing to update.');
}

// ---------------------------------------------------------------------------
// 5. View data shared by every tab
// ---------------------------------------------------------------------------
if ($isOwner) {
    $achEvalKey = 'ach_eval_' . $id;
    $achCache = JH\Init\Init::cache();
    if ($achCache->get($achEvalKey) === false) {
        JH\User\Achievement::evaluateForUser($id);
        try {
            $achCache->set($achEvalKey, 1, 60);
        } catch (Throwable) {
        }
    }
}
$earned = JH\User\Achievement::earnedForUser($id);
try {
    $profileStats = JH\User\UserStats::forUser($id);
} catch (Throwable) {
    $profileStats = array_fill_keys(JH\User\UserStats::COLUMNS, 0);
}
$profileStats['upvotes'] = $profileStats['upvotes_received'] + $profileStats['forum_upvotes_received'];
$profileStats['downvotes'] = $profileStats['downvotes_received'] + $profileStats['forum_downvotes_received'];
$profileStats['votes_given'] = $profileStats['upvotes_given'] + $profileStats['downvotes_given']
    + $profileStats['forum_upvotes_given'] + $profileStats['forum_downvotes_given'];
$data = [
    'lang'          => $lang,
    'csrf_key'      => $csrfKey,
    'csrf_token'    => $csrf->getToken(),
    'alert'         => $alert,
    'user'          => $user,
    'id'            => $id,
    'name'          => $name,
    'base'          => $base,
    'avatar'        => (string) $user->avatar(),
    'tab'           => $tab,
    'isOwner'       => $isOwner,
    'isStaff'       => $isStaff,
    'hasBlog'       => (bool) $user->blog(),
    'achievements'  => JH\User\Achievement::groupByCategory($earned),
    'achievementCount' => count($earned),
    'trackedTasks'  => ($isOwner && ($tab === 'achievements' || $tab === '')) ? JH\User\Achievement::trackedTasksForUser($id) : [],
    'profileStats'  => $profileStats,
    'numTorrents'   => $profileStats['torrent_uploads'],
    'numComments'   => $profileStats['comments'],
    'numForumPosts' => $profileStats['forum_topics'] + $profileStats['forum_replies'],
    'pendingBadge'  => $isOwner && Social::countPendingRequests() > 0,
    'friendBtn'     => null,
    'accountStatus' => (new JH\User\AccountControl())->status($id),
    'isAdmin'       => $isAdmin,
    'hideTabsBar'   => !$isStaff && $profileHide['hide_tabs'],
    'hiddenTabs'    => $isStaff ? [] : $profileHide['hidden_tabs'],
    'hideMessageBtn'=> !$isStaff && $profileHide['hide_message'],
    'hideReportBtn' => !$isStaff && $profileHide['hide_report'],
    'hideFriendBtn' => !$isStaff && $profileHide['hide_add_friend'],
    'hideReputation'=> !$isStaff && $profileHide['hide_reputation'],
    'hideProfileGrid' => !$isStaff && $profileHide['hide_profile_grid'],
    'hideProfileWall' => !$isStaff && $profileHide['hide_profile_wall'],
];
$data['showBlogRss'] = Config::featureEnabled('rss_enabled')
    && Config::featureEnabled('blog_enabled')
    && (bool) $user->blog()
    && ($isStaff || !in_array('blog', $data['hiddenTabs'], true));
$profileLevels = (new JH\User\AccountSettings())->visibility($id);
$viewerId = (int) ($curuser['id'] ?? 0);
$viewerIsFriend = !$isOwner && $viewerId > 0 && Social::isFriend($id);
$canSee = static fn(string $field): bool => JH\User\AccountSettings::canView($profileLevels[$field], $isOwner, $isStaff, $viewerIsFriend);
$data['showCountry']  = $canSee('show_country');
$data['showBirthday'] = $canSee('show_birthday');
$data['showFriends']  = $canSee('show_friends');
$data['showUploads']  = $canSee('show_uploads');
$viewerCanStaff = $isStaff || (is_array($curuser) && JH\User\Permissions::can($curuser, 'staff.panel'));
$targetAcceptPms = $user->acceptPms();
$data['canMessage'] = JH\User\AccountSettings::canMessage($targetAcceptPms, $isOwner, $viewerCanStaff, $viewerIsFriend);
$data['pmBlockedTitle'] = !$data['canMessage']
    ? $lang->trans($targetAcceptPms === 'friends' ? 'pm.restricted.friends' : 'pm.restricted.staff', [], 'account')
    : null;
/*
foreach ($data['achievements'] as &$achievement) {
    $achievement['badge_class'] = $achievement['style_class'];
}
unset($achievement);
*/
// Add-friend button
if (!$isOwner && $viewerId > 0 && !$viewerIsFriend && !$data['hideFriendBtn']) {
    $me   = $viewerId;
    $sent = Social::getStatus($me, $id);
    $recv = Social::getStatus($id, $me);

    $title    = $lang->trans('send.req', [], 'social');
    $disabled = false;

    if (($sent[1] ?? null) === 'pending') {
        $title    = $lang->trans('req.send', [], 'social');
        $disabled = true;
    } elseif (($recv[1] ?? null) === 'pending') {
        $title    = $lang->trans('req.excist', ['%name%' => $name], 'social');
        $disabled = true;
    }
    $data['friendBtn'] = ['title' => $title, 'disabled' => $disabled];
}

// ---------------------------------------------------------------------------
// 6. Tab specific data
// ---------------------------------------------------------------------------
switch ($tab) {
    case 'profile':
        $data['wallPid']     = $id;
        $data['wallPages']   = (string) (new JH\Comment\CommentService())->pages('l', $id, true);
        $data['wallTextbox'] = JH\Common\Textbox::textBox('comment', 'cbody', '', 4, 250);
        break;

    case 'reputation':
        $reputationPage = max(1, (int) Http::attribute('page', 1));
        $history = JH\User\Reputation::historyPage($id, $reputationPage, 20);
        foreach ($history['rows'] as &$entry) {
            $entry['action_label'] = match (true) {
                $entry['action'] === 'staff_adjustment' => 'Staff adjustment',
                str_starts_with((string) $entry['action'], 'revoke:') => 'Revoke: ' . str_replace('_', ' ', substr((string) $entry['action'], 7)),
                str_starts_with((string) $entry['action'], 'vote:') => 'Vote on ' . (['forum' => 'community post'][explode(':', (string) $entry['action'])[1] ?? ''] ?? (explode(':', (string) $entry['action'])[1] ?? 'post')),
                default => ucfirst(str_replace('_', ' ', (string) $entry['action'])),
            };
        }
        unset($entry);
        $reputationTotal = JH\User\Reputation::total($id);
        $reputationTitle = JH\User\Reputation::level($reputationTotal);
        $data['reputationTotal'] = $reputationTotal;
        $data['reputationTitle'] = $reputationTitle;
        $data['reputationEntries'] = $history['rows'];
        $data['reputationPage'] = $history['page'];
        $data['reputationTotalPages'] = $history['totalPages'];
        $data['reputationTotalEntries'] = $history['total'];
        break;

    case 'uploads':
        //($curuser['control_panel'] ?? '') === 'yes'
        $data['canSeeUploads'] = ($user->privacy() !== 'strong' && $data['showUploads'])
            || permission('mod.panel')
            || $isOwner;
        $data['uploadsHtml'] = '';

        if ($data['canSeeUploads']) {
            $page    = (int) Http::attribute('page', 1);
            $uploads = new JH\Search\Search();
            $uploads->setPage($page);
            $found = $uploads->userUploads($id);

            if ($uploads->checkStatus()) {
                $uploads->pagination($base . 'uploads/');
                if ($page > 1 && $page > $uploads->totalPages()) {
                    Misc::showError();
                }
            }

            // TorrentTable echoes directly, so capture its output
            ob_start();
            if ($uploads->checkStatus() && $found > 0) {
                new JH\Page\TorrentTable('uploadList', $uploads->result(), [null, null, null]);
                $data['uploadsHtml']  = ob_get_clean();
                $data['uploadsPager'] = $uploads->viewPagination();
            } else {
                ob_end_clean();
                $data['uploadsPager'] = '';
            }
            $data['uploadsFound'] = $uploads->checkStatus() && $found > 0;
        }
        break;

    case 'friends':
        if (!$data['showFriends']) {
            $data['friendCount']  = 0;
            $data['requestCount'] = 0;
            $data['friends']      = [];
            $data['requests']     = [];
            break;
        }
        $rawFriends  = Social::getAllFriends($id);
        $rawRequests = $isOwner ? Social::getPendingRequests() : [];

        $preloadIds = [];
        foreach ($rawFriends as $f) {
            $preloadIds[] = ((int) $f['ru'] === $id) ? (int) $f['au'] : (int) $f['ru'];
        }
        foreach ($rawRequests as $r) {
            $preloadIds[] = (int) $r['ru'];
        }
        if ($preloadIds !== []) {
            JH\User\User::preload($preloadIds);
        }

        $friends = [];
        foreach ($rawFriends as $f) {
            $fid = ((int) $f['ru'] === $id) ? (int) $f['au'] : (int) $f['ru'];
            $fu  = new JH\User\User('id', $fid);
            if (!$fu->status() || $fu->accountStatus() === 'deleted') {
                continue;
            }
            $friends[] = [
                'id'       => $fid,
                'name'     => (string) $fu->name(),
                'nameHtml' => (string) $fu->name(true),
                'url'      => (string) $fu->url(),
                'avatar'   => (string) $fu->avatar(),
                'online'   => $fu->online() === 'Online',
                'rank'     => (string) $fu->roleName(),
                'since'    => Time::timeTag($f['aon']),
                'isSelf'   => (int) ($curuser['id'] ?? 0) === $fid,
            ];
        }

        $requests = [];
        foreach ($rawRequests as $r) {
            $rid = (int) $r['ru'];
            $ru  = new JH\User\User('id', $rid);
            if (!$ru->status() || $ru->accountStatus() === 'deleted' || $ru->accountStatus() === 'pending') {
                continue;
            }
            $requests[] = [
                'id'       => $rid,
                'name'     => (string) $ru->name(),
                'nameHtml' => (string) $ru->name(true),
                'url'      => (string) $ru->url(),
                'avatar'   => (string) $ru->avatar(),
                'online'   => $ru->online() === 'Online',
                'rank'     => (string) $ru->roleName(),
                'since'    => Time::timeTag($r['ron']),
            ];
        }

        $data['friendCount']  = count($friends);
        $data['requestCount'] = count($requests);
        $data['friends']      = $friends;
        $data['requests']     = $requests;
        break;

    case 'blog':
        $blogHtml = '';
        $blog     = new JH\Blog\Blog('USER', $id);
        if ($blog->getTotal() > 0) {
            $page = (int) Http::attribute('page', 1);
            $blog->setPage($page <= 0 ? 1 : $page);
            $blogHtml = $blog->viewTable() . $blog->pagination($base . 'blog/');
        }
        $data['blogHtml'] = $blogHtml;
        break;

    case 'prcontrol':
        // Reports
        $oRep    = new JH\Staff\Moderation\Report()->getOpenReports($id, 'users');
        $reports = [];
        if (($oRep['status'] ?? null) == '1') {
            for ($i = 0; $i < $oRep['count']; $i++) {
                $reports[] = [
                    'text' => $oRep['data'][$i]['r'] ?? '',
                    'by'   => $oRep['data'][$i]['b'] ?? '',
                    'on'   => $oRep['data'][$i]['o'] ?? '',
                ];
            }
        }

        // Class dropdown
        $canSetClass  = $isAdmin || (!$isOwner && $actorSort > (int) $user->class());
        $classOptions = [];
        if ($canSetClass) {
            $roleRows = (new JH\DB\Dbexec())->run('SELECT id, name, staff_sort FROM roles WHERE id >= 1 ORDER BY staff_sort DESC, id', null, 'ALL');
            foreach (is_array($roleRows) ? $roleRows : [] as $role) {
                $rid = (int) $role['id'];
                if (!$canAssignRole($rid, (int) $role['staff_sort'])) {
                    continue;
                }
                $classOptions[] = [
                    'id'       => $rid,
                    'label'    => (string) $role['name'],
                    'selected' => $user->rankid() === $rid,
                ];
            }
        }

        $watchLog = [];
        $banHistory = [];
        try {
            if ($data['accountStatus']['watched']) {
                $watchLog = (new JH\User\AccountControl())->recentActivity($id, 30);
            }
            $banRows = (new JH\DB\Dbexec())->run(
                'SELECT b.reason, b.created_at, b.ban_until, b.lifted_at, u.username AS by_name
                   FROM user_bans b LEFT JOIN users u ON u.id = b.banned_by
                  WHERE b.user_id = ? ORDER BY b.id DESC LIMIT 20',
                [$id],
                'ALL'
            );
            $banHistory = is_array($banRows) ? $banRows : [];
        } catch (Throwable) {
        }

        // Warnings
        $warnings = [];
        $res = (new JH\DB\Dbexec())->run(
            'SELECT w.*, u.username AS warnedby_username
               FROM warnings w LEFT JOIN users u ON w.warnedby = u.id
              WHERE w.userid = ? ORDER BY w.id DESC',
            [$id]
        );
        if ($res && $res->rowCount() > 0) {
            while ($row = $res->fetch(PDO::FETCH_ASSOC)) {
                $added  = Time::dateTime($row['added']);
                $expiry = Time::dateTime($row['expiry']);
                $warnings[] = [
                    'added'      => substr($added,  0, (int) strpos($added,  ' ')),
                    'expiry'     => substr($expiry, 0, (int) strpos($expiry, ' ')),
                    'reasonHtml' => JH\Page\ViewFormat::formatContent($row['reason']),
                    'by'         => $row['warnedby'] == 0 ? "System" : ($row['warnedby_username'] ?? ''),
                    'type'       => $row['type'] ?? '',
                ];
            }
        }

        $data += [
            'ip'           => (string) ($user->ip() ?? ''),
            'staffTitle'   => (string) ($user->usertitle(true) ?? ''),
            'staffEmail'   => (string) ($user->email() ?? ''),
            'modComments'  => new JH\Staff\Moderation\ModComment()->renderComments('users',$id),
            'changeLog'    => new JH\Staff\Moderation\Activity()->renderPostLog($id, 'users'),
            'reports'      => $reports,
            'reportStatus' => $reports ? 'Open' : 'No records found',
            'reportTotal'  => $reports ? count($reports) : 'No Reports',
            'canSetClass'  => $canSetClass,
            'classOptions' => $classOptions,
            'warnings'     => $warnings,
            'watchLog'     => $watchLog,
            'banHistory'   => $banHistory,
            'canManage'    => $canManage,
            'canEdit'      => $canEdit,
            'canDelete'    => $canDelete,
        ];
        break;
}

$followSvc = new JH\User\FollowService();
$viewerId = (int) ($curuser['id'] ?? 0);
$data['isFollowing'] = $viewerId > 0 ? $followSvc->isFollowing($viewerId, $id) : false;
$data['followerCount'] = $followSvc->followerCount($id);
$data['followingCount'] = $followSvc->followingCount($id);

Http::response(View::render('account/profile.latte', $data));
