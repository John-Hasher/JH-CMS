<?php
declare(strict_types=1);
namespace JH\Security;

use JH\Log;
use JH\Common\Config;
use JH\Http;
use JH\Network\Network as N;

class SessionGuard
{
    /**
     * Validates the active session against hijacking and inactivity.
     */
    public static function validate(): bool
    {
        if (HTTP::getSession('logged') !== 'yes' || (int) HTTP::getSession('uid', 0) <= 0) {
            return false;
        }
        if (SessionRegistry::isRevoked(HTTP::session()->getId())) {
            return false;
        }

        $site_config  = Config::siteConfig();
        $timeout      = $site_config['sitol'] ?? 1800;

        $currentAgent = HTTP::request()->headers->get('User-Agent');
        $savedAgent   = HTTP::getSession('uagent');
        $lastTime     = (int) HTTP::getSession('ltime', 0);
        $currentTime  = time();

        if ($savedAgent && $currentAgent !== $savedAgent) {
            (new Log())->warning('auth', 'Session hijacking attempt detected: User-Agent mismatch.', [
                'uid'           => HTTP::getSession('uid'),
                'saved_agent'   => $savedAgent,
                'current_agent' => $currentAgent,
                'ip'            => N::getIP()
            ]);
            return false;
        }

        // Inactivity Timeout Check
        if (($currentTime - $lastTime) > $timeout) {
           // (new Log())->info('auth', 'User session expired due to inactivity.', ['uid' => HTTP::getSession('uid')]);
            return false;
        }

        return true;
    }
}
