<?php
/**
 * Generate a P-256 VAPID keypair for Web Push notifications.
 *
 * Usage:
 *   php bin/generate_vapid.php          # print keys only
 *   php bin/generate_vapid.php --save   # also store keys in app_config_settings and enable webpush_enabled=true
 */

use JH\Common\Config;
use JH\DB\Dbexec;
use JH\Init\Init;
use JH\Push\Vapid;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/../backend/bootstrap.php';

$keys = Vapid::generateKeys();
$save = in_array('--save', $argv ?? [], true);

echo "Public Key:  {$keys['publicKey']}\n";
echo "Private Key: {$keys['privateKey']}\n";

if ($save) {
    $db = new Dbexec(true);
    $settings = [
        'webpush_vapid_public_key'  => ['features', $keys['publicKey']],
        'webpush_vapid_private_key' => ['features', $keys['privateKey']],
        'webpush_enabled'           => ['features', true],
    ];
    foreach ($settings as $key => [$group, $val]) {
        $json = json_encode($val, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $db->run(
            'INSERT INTO app_config_settings (setting_key, setting_group, setting_value)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE setting_group = VALUES(setting_group), setting_value = VALUES(setting_value)',
            [$key, $group, $json],
            'STATUS'
        );
    }
    Config::reset();
    try {
        Init::cache()->delete('app_config_settings');
        Init::cache()->delete('site_config');
    } catch (\Throwable) {
    }
    echo "Saved keys to app_config_settings and enabled webpush_enabled=true.\n";
}
