<?php
declare(strict_types=1);

namespace JH\Common;

use DateTimeImmutable;

final class UploaderRequest
{
    public static function reRequestOption(array $request): string
    {
        if (($request['rereq'] ?? 'no') !== 'yes') {
            return 'no';
        }
        if (empty($request['rereqd'])) {
            return 'unlimited';
        }
        $deadline = strtotime((string) $request['rereqd']);
        $lastAction = !empty($request['lact']) ? strtotime((string) $request['lact']) : false;
        return $deadline !== false && $lastAction !== false && abs($deadline - $lastAction) <= 1
            ? 'unlimited'
            : 'yes';
    }

    public static function reRequestDate(array $request, string $option, string $now): ?string
    {
        return match ($option) {
            'no', 'unlimited' => null,
            'yes' => self::reRequestOption($request) === 'yes'
                ? (string) $request['rereqd']
                : (new DateTimeImmutable($now))->modify('+3 days')->format('Y-m-d H:i:s'),
            default => throw new \InvalidArgumentException('Invalid re-request option'),
        };
    }
}
