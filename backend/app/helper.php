<?php
declare(strict_types=1);

use Symfony\Component\Translation\Translator;

if (!function_exists('lang')) {
    function lang(): Translator
    {
        return \JH\Language::service();
    }
}

if (!function_exists('utf8_str')) {
    function utf8_str(mixed $s): mixed
    {
        if (is_array($s)) {
            return array_map('utf8_str', $s);
        }
        if (!is_string($s) || $s === '' || mb_check_encoding($s, 'UTF-8')) {
            return $s;
        }
        return mb_convert_encoding($s, 'UTF-8', 'Windows-1252');
    }
}

if (!function_exists('permission')) {
    function permission(string $permission): bool
    {
        return \JH\User\Permissions::can(
            \JH\Http::getSession('CURUSER', \JH\Common\Config::guests()),
            $permission
        );
    }
}

if (!function_exists('route_url')) {
    function route_url(string $name, array $params = [], array $query = []): string
    {
        return \JH\Routes\Load::url($name, $params, $query);
    }
}
