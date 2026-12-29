<?php
declare(strict_types=1);

namespace JH\Routes;

#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class RateLimit
{
    public function __construct(
        public readonly int $max,
        public readonly int $window,
        public readonly string $scope = 'ip',
        public readonly bool $ajax = false,
        public readonly bool $postOnly = false,
    )
    {
    }
}
