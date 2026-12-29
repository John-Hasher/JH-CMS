<?php
use JH\Http;
use JH\Auth\Register;
use JH\Language;
use JH\Security\Csrf;
use JH\Theme\View;
$site_config = JH\Common\Config::siteConfig();
$lang = Language::service();
$user = Http::getSession('CURUSER');
if(isset($user) && $user['id']>0){
    Http::redirect($site_config['SITEURL']);
    exit();
}else{
$error = [];
$success = NULL;
$registrationEnabled = JH\Common\Config::featureEnabled('registration_enabled');
$captcha = new JH\Auth\HVerify();
$csrf = new Csrf('register_csrf');

if (Http::method() === 'POST'){
    if (!$csrf->verifyRequest()) {
        $error[] = $lang->trans('csrf.expiry', domain: 'common');
    } elseif (!$registrationEnabled) {
        $error[] = $lang->trans('feature.registration.disabled', domain: 'common');
    } else {
    $token = match ($site_config['captcha']) {
        "turnstile" => 'cf-turnstile-response',
        "hcaptcha"  => 'h-captcha-response',
        default 	=> 'code',
    };
    if (!$captcha->verifyChallenge(Http::post($token))) {
        $error[] = $lang->trans('verify.failed',domain:'auth');
    } else {
        $username  = (string) Http::post('username', '');
        $email     = (string) Http::post('email', '');
        $password  = (string) Http::post('password', '');
        $passagain = (string) Http::post('confirm_password', '');
        if($password===$passagain){
            $registration = new Register();
            $do = $registration->register($username,$email,$password);
            if(!$do){
                $error = array_merge($error, $registration->getErrors());
            }else{
                $csrf->refreshToken();
                $success = $registration->wasPromotedToAdmin()
                    ? 'Administrator account created and activated. You can sign in now.'
                    : $lang->trans('register.success', domain: 'auth');
            }
        }else{
            $error[] = $lang->trans('check.pass',domain:'auth');
        }
    }
    }
}

Http::response(View::render('auth/register.latte', [
    'success'             => $success,
    'error'               => $error,
    'captcha'             => $captcha,
    'registrationEnabled' => $registrationEnabled,
    'csrfKey'             => 'register_csrf',
    'csrfToken'           => $csrf->getToken(),
]));
}
