<?php
use JH\Http;
use JH\Auth\Register as RG;
use JH\Misc\Misc;
use JH\Theme\View;

$user = Http::getSession("CURUSER");
if($user['id'] > 0){
    Misc::showError();
}
$id = filter_var(Http::query('id'), FILTER_VALIDATE_INT);
$token = (string) Http::query('t', '');
$verify = ($id !== false && $id > 0 && $token !== '')
    ? (new RG())->verifyAccount($id, $token)
    : false;
if(!$verify){
   Misc::showError();
}else{
    Http::response(View::render('auth/verify.latte', [
        'verify'   => $verify,
    ]));
}
