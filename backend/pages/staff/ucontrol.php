<?php
declare(strict_types=1);

use JH\DB\Dbexec;
use JH\Http;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\User\Permissions;
use JH\Misc\Misc;
use JH\User\User;
use JH\Common\Time;
use JH\Common\UploaderRequest;
use JH\Log;
use JH\Staff\Moderation\UploaderControl;
use JH\Staff\Moderation\UploaderQueue;

JH\Init\Init::loggedIn();

$user = Http::getSession('CURUSER', []);
$isAdmin = is_array($user) && Permissions::can($user, 'admin.full');
if (!is_array($user) || (int) ($user['id'] ?? 0) <= 0 || (!$isAdmin && !Permissions::can($user, 'uploads.control'))) {
    Misc::showError();
}

if (\JH\Common\Config::siteConfig()['staff_require_2fa'] ?? false) {
    if (!(new \JH\Auth\TwoFactor())->hasAnyFactor((int) ($user['id'] ?? 0))) {
        Http::redirect('/accountsettings/?require_2fa=1#security');
        exit;
    }
}

$version = null;

$userId = (int) $user['id'];
$db = new Dbexec(throwOnError: true);
$csrf = new Csrf('ucontrol_moderation_token', 'HTTP_X_CSRF_TOKEN');
$csrfToken = $csrf->getToken();
$section = (string) Http::attribute('sel', '');
$error = null;
$formValues = null;
$recordChanged = false;
$requestId = filter_var(Http::attribute('id', null), FILTER_VALIDATE_INT);

$userMarkup = static function (mixed $id): string {
    $id = (int) $id;
    if ($id <= 0) {
        return 'None';
    }
    $userObj = new User('id', $id);
    return $userObj->status() ? $userObj->link() : 'Unknown user #' . $id;
};

if ($section === 'update' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    if (!$csrf->verifyRequest()) {
        Http::response(lang()->trans('csrf.invalid', domain: 'community'), 403);
    }
    if ($requestId === false || $requestId <= 0) {
        Http::response('Invalid request.', 400);
    }

    $eligibility = Http::post('el');
    $uploaderStatus = Http::post('iu');
    $reRequest = Http::post('rr');
    $requestStatus = Http::post('rs');
    $version = Http::post('request_version');
    $logText = trim((string) Http::post('logs', ''));
    $formValues = [
        'eligible' => $eligibility,
        'isuploader' => $uploaderStatus,
        'rerequest_option' => $reRequest,
        'rstatus' => $requestStatus,
        'log' => $logText,
    ];

    if (!in_array($eligibility, ['yes', 'pending', 'no'], true)
        || !in_array($uploaderStatus, ['yes', 'no', 'none'], true)
        || !in_array($reRequest, ['yes', 'no', 'unlimited'], true)
        || !in_array($requestStatus, ['on', 'yes'], true)) {
        $error = 'Choose valid values for eligibility, uploader status, re-request, and request status.';
    } elseif (mb_strlen($logText) > 350) {
        $error = 'The log entry must be 350 characters or fewer.';
    } elseif (!is_string($version) || !preg_match('/\A[0-9a-f]{64}\z/', $version)) {
        $error = 'The request version is missing. Review the current details before saving.';
        $recordChanged = true;
    } else {
        try {
            $result = (new UploaderControl($db))->update($requestId, $userId, $isAdmin, $version, $formValues, Time::datetimeNow());
            if ($result === 'not_found') {
                Http::response('Request not found.', 404);
            }
            if ($result === 'closed') {
                Http::response('This request is already closed.', 403);
            }
            if ($result === 'changed') {
                $error = 'This request changed while you were editing. Review the latest values before saving.';
                $recordChanged = true;
            } else {
                Http::session()->getFlashBag()->add('success', 'Uploader request saved.');
                Http::redirect('/uploadercontrol/request/' . $requestId . '/');
            }
        } catch (Throwable $exception) {
            (new Log())->error('uploadercontrol', 'Failed to update uploader request', [
                'request_id' => $requestId,
                'error' => $exception->getMessage(),
            ]);
            $error = 'The request could not be updated. Please try again.';
        }
    }
}

$pageTitle = 'Uploader Control';
$tabs = [
    '' => 'New / pending',
    'finished' => 'Finished',
];
$request = null;
$requestVersion = '';
$requestLogs = [];
$logInvalid = false;
$requestUrl = '';
$listRows = [];
$page = 1;
$totalPages = 1;
$total = 0;
$summary = ['pending' => 0, 'finished' => 0, 'unviewed' => 0];
$filter = 'all';
$query = '';
$pageBase = '';
$listMode = $section === 'finished' ? 'finished' : 'pending';

if ($section === 'request' || $section === 'update') {
    if ($requestId === false || $requestId <= 0) {
        Http::response('Request not found.', 404);
    }
    $request = $db->run('SELECT * FROM ucontrol WHERE id = ?', [$requestId], 'FETCH');
    if (!is_array($request)) {
        Http::response('Request not found.', 404);
    }
    $requestVersion = UploaderControl::version($request);
    if ($section === 'update' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST'
        && is_string($version) && preg_match('/\A[0-9a-f]{64}\z/', $version)
        && !hash_equals($requestVersion, $version)) {
        $error = 'This request changed while you were editing. Review the latest values before saving.';
        $recordChanged = true;
    }

    $viewNow = Time::datetimeNow();
    $db->run(
        "UPDATE ucontrol SET view = 'yes', viewby = ?, viewon = ? WHERE id = ?",
        [$userId, $viewNow, $requestId]
    );
    $request['view'] = 'yes';
    $request['viewby'] = $userId;
    $request['viewon'] = $viewNow;
    try {
        $requestLogs = array_reverse(UploaderControl::decodeLog(isset($request['modlog']) ? (string) $request['modlog'] : null));
    } catch (RuntimeException $exception) {
        (new Log())->error('uploadercontrol', 'Could not read uploader request log', ['request_id' => $requestId]);
        $error = 'The moderator log cannot be read. Updates are disabled to avoid losing its contents.';
        $logInvalid = true;
    }
    $preloadIds = [
        (int) ($request['uid'] ?? 0),
        (int) ($request['amod'] ?? 0),
        (int) ($request['lmod'] ?? 0),
        (int) $request['viewby'],
    ];
    foreach ($requestLogs as $entry) {
        $preloadIds[] = (int) ($entry['u'] ?? 0);
    }
    User::preload($preloadIds);
    foreach ($requestLogs as &$entry) {
        $entry['user_html'] = $userMarkup($entry['u'] ?? 0);
        $entry['text'] = is_string($entry['l'] ?? null) ? $entry['l'] : '';
        $entry['time'] = is_string($entry['t'] ?? null) ? $entry['t'] : '';
    }
    unset($entry);
    $request['requester_html'] = $userMarkup($request['uid'] ?? 0);
    $request['requester_role'] = 'Unknown';
    if (!empty($request['uid'])) {
        $reqUser = new User('id', (int) $request['uid']);
        if ($reqUser->status() && $reqUser->roleName() !== '') {
            $request['requester_role'] = $reqUser->roleName();
        }
    }
    $request['assignee_html'] = $userMarkup($request['amod'] ?? 0);
    $request['last_moderator_html'] = $userMarkup($request['lmod'] ?? 0);
    $request['viewer_html'] = $userMarkup($request['viewby']);
    $request['rerequest_option'] = UploaderRequest::reRequestOption($request);
    $request['rerequest_description'] = $request['rerequest_option'] === 'unlimited'
        ? 'No time limit'
        : ($request['rerequest_option'] === 'yes' ? 'After ' . (string) $request['rereqd'] : 'Not allowed');
    $defaults = [
        'eligible' => $request['eligible'],
        'isuploader' => $request['isuploader'] ?? 'none',
        'rerequest_option' => $request['rerequest_option'],
        'rstatus' => $request['rstatus'] === 'yes' ? 'yes' : 'on',
        'log' => '',
    ];
    if ($recordChanged) {
        $defaults['log'] = $formValues['log'] ?? '';
        $formValues = null;
    }
    $formValues ??= $defaults;
    foreach ([
        'eligible' => ['yes', 'pending', 'no'],
        'isuploader' => ['yes', 'no', 'none'],
        'rerequest_option' => ['no', 'yes', 'unlimited'],
        'rstatus' => ['on', 'yes'],
    ] as $key => $allowed) {
        if (!in_array($formValues[$key], $allowed, true)) {
            $formValues[$key] = $defaults[$key];
        }
    }
    $requestUrl = '/uploadercontrol/update/' . $requestId . '/';
    $pageTitle = 'Uploader request';
} elseif (in_array($section, ['', 'finished'], true)) {
    $query = Http::query('q', '');
    $filter = Http::query('filter', 'all');
    $pageInput = Http::query('pg', '1');
    $validFilters = $listMode === 'pending' ? ['all', 'unviewed', 'unattended', 'open', 'mine'] : ['all'];
    if (!is_string($query) || mb_strlen($query) > 64 || !is_string($filter) || !in_array($filter, $validFilters, true)
        || (!is_string($pageInput) && !is_int($pageInput))
        || filter_var($pageInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
        Http::response('Invalid queue filters.', 400);
    }
    $query = trim($query);
    $queue = new UploaderQueue($db);
    $summary = $queue->summary();
    $listing = $queue->listing($listMode, $filter, $query, (int) $pageInput, $userId);
    $rows = $listing['rows'];
    $total = $listing['total'];
    $page = $listing['page'];
    $totalPages = $listing['pages'];
    $pageBase = ($listMode === 'finished' ? '/uploadercontrol/finished/' : '/uploadercontrol/')
        . '?' . http_build_query(['q' => $query, 'filter' => $filter]) . '&pg=';
    $preloadIds = [];
    foreach ($rows as $row) {
        $preloadIds[] = (int) ($row['uid'] ?? 0);
        $preloadIds[] = (int) ($row['lmod'] ?? 0);
        $preloadIds[] = (int) ($row['viewby'] ?? 0);
    }
    User::preload($preloadIds);
    foreach ($rows as &$row) {
        $reqId = (int) ($row['uid'] ?? 0);
        if ($reqId > 0) {
            $reqUser = new User('id', $reqId);
            $row['requester_html'] = $reqUser->status() ? $reqUser->link() : 'Unknown user #' . $reqId;
            $row['requester_role'] = ($reqUser->status() && $reqUser->roleName() !== '') ? $reqUser->roleName() : '—';
        } else {
            $row['requester_html'] = 'None';
            $row['requester_role'] = '—';
        }
        $row['last_moderator_html'] = $userMarkup($row['lmod'] ?? 0);
        $row['viewer_html'] = ($row['view'] ?? 'no') === 'yes' ? $userMarkup($row['viewby'] ?? 0) : '';
        $row['status_label'] = match ($row['rstatus'] ?? 'no') {
            'on' => 'Open',
            'yes' => 'Closed',
            default => 'Unattended',
        };
    }
    unset($row);
    $listRows = $rows;
} else {
    Http::response('Invalid uploader-control section.', 404);
}

$siteCfg = \JH\Common\Config::siteConfig();
$autoPromoteEnabled = !empty($siteCfg['uploader_auto_promote']);
$autoRoleId = (int) ($siteCfg['uploader_role_id'] ?? 0);
$autoRoleName = null;
if ($autoRoleId > 0) {
    $autoRoleRow = $db->run('SELECT name FROM roles WHERE id = ? LIMIT 1', [$autoRoleId], 'FETCH');
    if (is_array($autoRoleRow) && !empty($autoRoleRow['name'])) {
        $autoRoleName = (string) $autoRoleRow['name'];
    }
}

Http::response(View::render('modpanel/uploader-control.latte', [
    'title' => $pageTitle,
    'frame_caption' => 'Uploader Control',
    'show_blocks' => false,
    'canEditClosed' => $isAdmin,
    'autoPromoteEnabled' => $autoPromoteEnabled,
    'autoRoleId' => $autoRoleId,
    'autoRoleName' => $autoRoleName,
    'canConfigTorrents' => $isAdmin || Permissions::can($user, 'staff.config.torrents'),
    'tabs' => $tabs,
    'section' => $section,
    'listMode' => $listMode,
    'request' => $request,
    'requestLogs' => $requestLogs,
    'requestUrl' => $requestUrl,
    'rows' => $listRows,
    'page' => $page,
    'totalPages' => $totalPages,
    'csrfToken' => $csrfToken,
    'error' => $error,
    'formValues' => $formValues,
    'summary' => $summary,
    'filter' => $filter,
    'query' => $query,
    'total' => $total,
    'pageBase' => $pageBase,
    'canManageUserPermissions' => $isAdmin || Permissions::can($user, 'staff.users.assign'),
    'logInvalid' => $logInvalid,
    'requestVersion' => $requestVersion,
]));
