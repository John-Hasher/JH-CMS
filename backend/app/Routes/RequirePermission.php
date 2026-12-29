<?php
declare(strict_types=1);

namespace JH\Routes;

#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final class RequirePermission
{
    public function __construct(
        public readonly string $permission,
        public readonly bool $ajax = false,
    )
    {
    }
}
