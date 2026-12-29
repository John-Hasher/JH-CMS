<?php
declare(strict_types=1);

namespace JH;

use JH\Network\HttpClientFactory;

class Worker
{
public static function do(string $url, array $params = []): void
{
    $client = HttpClientFactory::get([
        'timeout'      => 1.0, // idle timeout (fast fail on connect)
        'max_duration' => 2.0, // force-close after this many seconds
        'verify_peer'  => true, // adjust SSL verification as needed
        'verify_host'  => true,
    ]);

    try {
        // array body is sent as application/x-www-form-urlencoded
        $response = $client->request('POST', $url, [
            'body' => $params,
        ]);

        // requests are lazy: wait for the headers so the request actually goes over the wire
        $response->getStatusCode();
    } catch (\Throwable $e) {
        // Silently ignore timeouts/disconnections since it's a background task
    }
}
}
