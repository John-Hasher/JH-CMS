<?php
declare(strict_types=1);

use JH\Http;
use JH\Log;
use JH\Network\Network;
use Symfony\Component\HttpFoundation\Response;

if (strtoupper(Http::method()) !== 'POST') {
    Http::send(new Response('', 405));
}

$raw = @file_get_contents('php://input', false, null, 0, 32768);
if (\is_string($raw) && $raw !== '') {
    $decoded = json_decode($raw, true);
    if (\is_array($decoded)) {
        // Normalize both legacy csp-report wrapper and batched Reporting API v1 arrays
        $reports = [];
        if (isset($decoded['csp-report']) && \is_array($decoded['csp-report'])) {
            $reports[] = $decoded['csp-report'];
        } elseif (array_is_list($decoded)) {
            foreach (array_slice($decoded, 0, 10) as $entry) {
                if (\is_array($entry['body'] ?? null)) {
                    $reports[] = $entry['body'];
                } elseif (\is_array($entry)) {
                    $reports[] = $entry;
                }
            }
        } else {
            $reports[] = $decoded;
        }

        $clean = static fn(array $r, string $key, ?string $altKey = null): string => mb_substr(
            preg_replace('/[\x00-\x1F\x7F]+/', ' ', (string) ($r[$key] ?? ($altKey !== null ? ($r[$altKey] ?? '') : ''))) ?? '',
            0,
            300
        );

        $logger = new Log();
        $ip = (string) Network::getIP();
        foreach ($reports as $report) {
            $context = array_filter([
                'ip'                  => $ip,
                'document_uri'        => $clean($report, 'document-uri', 'documentURL'),
                'violated_directive'  => $clean($report, 'violated-directive', 'effectiveDirective'),
                'effective_directive' => $clean($report, 'effective-directive', 'effectiveDirective'),
                'blocked_uri'         => $clean($report, 'blocked-uri', 'blockedURL'),
                'source_file'         => $clean($report, 'source-file', 'sourceFile'),
                'line_number'         => (int) ($report['line-number'] ?? ($report['lineNumber'] ?? 0)),
                'disposition'         => $clean($report, 'disposition'),
            ], static fn($v): bool => $v !== '' && $v !== 0);

            if ($context !== []) {
                $logger->warning('csp', 'CSP violation report', $context);
            }
        }
    }
}

Http::send(new Response('', 204));
