<?php
declare(strict_types=1);

use JH\DB\Dbexec;
use JH\Http;
use JH\Security\Csrf;
use JH\Theme\View;
use JH\Init\Init;
use JH\Misc\Misc;
use JH\Common\Time;
use JH\Common\UploaderRequest;

Init::loggedIn();

$user = Http::getSession('CURUSER', []);
$userId = (int) ($user['id'] ?? 0);
$canUpload = permission('torrents.upload');
$db = new Dbexec(throwOnError: true);
$csrf = new Csrf('ucontrol_request_token', 'HTTP_X_CSRF_TOKEN');
$error = null;
$success = null;
$body = '';

$findRequest = static fn (bool $lock = false): mixed => $db->run(
    'SELECT id, rtext, rdate, rereq, rereqd, rstatus, lact FROM ucontrol WHERE uid = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''),
    [$userId],
    'FETCH'
);
$isRerequestDue = static function (mixed $request): bool {
    if (!is_array($request) || ($request['rereq'] ?? 'no') !== 'yes') {
        return false;
    }
    if (empty($request['rereqd'])) {
        return true;
    }
    $deadline = strtotime((string) $request['rereqd']);
    return $deadline !== false && $deadline <= time();
};
$isUnlimitedRerequest = static fn(mixed $request): bool =>
    is_array($request) && UploaderRequest::reRequestOption($request) === 'unlimited';

$request = $findRequest();
$canResubmit = $isRerequestDue($request);
$unlimitedRerequest = $isUnlimitedRerequest($request);

    if (Http::method() === 'POST') {
    if (!$csrf->verifyRequest()) {
        Http::response(lang()->trans('csrf.invalid', domain: 'community'), 403);
    }

    $postedBody = Http::post('body', '');
    $body = is_string($postedBody) ? trim($postedBody) : '';
    $bodyLength = mb_strlen($body);
    if ($bodyLength < 20 || $bodyLength > 200) {
        $error = 'Request must be between 20 and 200 characters.';
    } elseif ($canUpload) {
        $error = 'Only users without uploader status can submit a request.';
    } else {
        $db->begin();
        try {
            $request = $findRequest(true);
            if (is_array($request)) {
                if (!$isRerequestDue($request)) {
                    $db->rollBack();
                    $error = 'An existing request cannot be resubmitted yet.';
                } else {
                    $updated = $db->run(
                        "UPDATE ucontrol
                            SET rtext = ?, rerdate = ?, rereq = 'no', rereqd = NULL,
                                rstatus = 'no', amod = NULL, eligible = 'pending',
                                isuploader = NULL, view = 'no', viewby = NULL, viewon = NULL
                          WHERE id = ? AND uid = ?",
                        [$body, Time::datetimeNow(), (int) $request['id'], $userId],
                        'STATUS'
                    );
                    if (!$updated) {
                        throw new RuntimeException('The request could not be reopened.');
                    }
                    $db->commit();
                    $success = 'Your request has been resubmitted.';
                    $body = '';
                }
            } else {
                $db->run(
                    "INSERT INTO ucontrol (uid, rtext, rdate, rstatus) VALUES (?, ?, ?, 'no')",
                    [$userId, $body, Time::datetimeNow()]
                );
                $db->commit();
                $success = 'Your request has been submitted.';
                $body = '';
            }
        } catch (Throwable) {
            $db->rollBack();
            $error = 'The request could not be saved. Refresh the page and try again.';
        }

        $request = $findRequest();
        $canResubmit = $isRerequestDue($request);
        $unlimitedRerequest = $isUnlimitedRerequest($request);
    }
}

$statusLabels = ['no' => 'Unattended', 'on' => 'Open', 'yes' => 'Closed'];
$requestStatus = is_array($request) ? ($statusLabels[$request['rstatus'] ?? ''] ?? 'Unknown') : null;

Http::response(View::render('request/uploader-request.latte', [
    'title' => 'Request Uploader Status',
    'frame_caption' => 'Request Uploader Status',
    'show_blocks' => false,
    'canUpload' => $canUpload,
    'request' => is_array($request) ? $request : null,
    'requestStatus' => $requestStatus,
    'canResubmit' => $canResubmit,
    'unlimitedRerequest' => $unlimitedRerequest,
    'error' => $error,
    'success' => $success,
    'body' => $body,
    'csrfToken' => $csrf->getToken(),
]));
