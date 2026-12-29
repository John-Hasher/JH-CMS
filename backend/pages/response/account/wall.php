<?php
use JH\Http;
use JH\Misc\Misc;
use JH\DB\Dbexec;
use JH\Common\Time;
use JH\Init\Init;
use JH\User\User;
Init::loggedIn(true);

$sessionUser = Http::getSession('CURUSER', []);
$user = (int) ($sessionUser['id'] ?? 0);
if($user <= 0){
    Http::json(['success' => false, 'message' => lang()->trans('login.required', domain: 'error')], 401);
}
$sel = Http::query('init');
if($sel === "init"){
    $status = (new User('id', $user))->wall(false);
    Http::json([
        'success' => true,
        'wall_status' => $status
    ]);
}
if (Http::method() !== 'POST') {
    Http::json(['success' => false, 'message' => lang()->trans('method.not.allowed', domain: 'error')], 405);
}
Init::verifyAjaxCsrf();
$status = trim((string) Http::post('status', ''));
if(strlen($status) > 550){
    Http::json([
        'success' => false,
        'message' => lang()->trans('wall.text.len',domain:'account')
    ]);
}
try {
    $stmt = new Dbexec()->run("
        UPDATE users
        SET
        wall_status = ?,
        wall_status_update = ?
        WHERE id = ?
    ",[$status,Time::datetimeNow(),$user],'STATUS');

    $formatted = \JH\Page\ViewFormat::formatContent($status);
    User::invalidateCache($user, (string) ($sessionUser['username'] ?? ''));

    Http::json([
        'success' => true,
        'formatted_content' => $formatted,
        'on' => lang()->trans('wall.on',['%date%' => Time::timeTag(Time::datetimeNow())],'account')
    ]);
} catch (Exception $e) {
    Http::json([
        'success' => false,
        'message' => lang()->trans('error.save',domain:'error')
    ]);
}
