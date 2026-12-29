<?php
use JH\Auth\Register as  R;
use JH\Misc\Misc;
use JH\Http;
use JH\Init\Init;
Init::checkOrigin();
$un = Http::post('un');
if(isset($un)){
    $u = new R()->validateUsername(trim($un));
    $r = ($u)?1:0;
    Http::json(["response"=> utf8_str($r)]);
}else{
    Misc::showError();
}
