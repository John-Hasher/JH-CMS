<?php
declare(strict_types=1);

namespace JH\Routes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class Route
{
    public function __construct(
        public readonly array|string $methods,
        public readonly string $path,
        public readonly ?string $group = null,
        public readonly ?string $name = null,
    )
    {
    }
}
