<?php
declare(strict_types=1);

namespace JH\Routes;

#[\Attribute(\Attribute::TARGET_CLASS)]
final class RouteGroup
{
    public function __construct(
        public readonly string $prefix,
        public readonly string $namePrefix = '',
    )
    {
    }
}
