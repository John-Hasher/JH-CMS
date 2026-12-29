<?php
use JH\Auth\Auth;
use JH\Misc\Misc;
use JH\Http;
use JH\Init\Init;
$user = Http::getSession('CURUSER');
Init::checkOrigin();
if($user && $user['id']>0){
    $t = Http::post('t');
    if(isset($t)){
        $stat = Auth::authUser($t);
        Http::json(["status"=>utf8_str($stat)]);
    }
}else{
    Http::json(["error" => lang()->trans('login.required', domain: 'error')], 401);
}
