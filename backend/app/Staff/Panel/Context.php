<?php
declare(strict_types=1);

namespace JH\Staff\Panel;

use JH\DB\Dbexec;
use JH\User\Permissions;
use PDO;

/** Everything a section needs for one request. */
final class Context
{
    public function __construct(
        public readonly array $user,        // the logged-in staff member (CURUSER)
        public readonly Dbexec $db,         // throws on error, so a failed write aborts the request
        public readonly string $method,
        public readonly array $post,
        public readonly array $query,
        public readonly ?string $action,    // /staff/{section}/{action}/
        public readonly ?int $id,           // /staff/{section}/{action}/{id}/
        public readonly string $baseUrl,    // e.g. /staff/roles/  (always ends with a slash)
    )
    {
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }

    public function userId(): int
    {
        return (int) ($this->user['id'] ?? 0);
    }

    public function roleId(): int
    {
        return (int) ($this->user['class'] ?? 0);
    }

    /** POST value, then query value */
    public function input(string $key, mixed $default = null): mixed
    {
        return $this->post[$key] ?? $this->query[$key] ?? $default;
    }

    /** Trimmed POST string ('' when missing or not a string) */
    public function str(string $key): string
    {
        $value = $this->post[$key] ?? '';
        return is_string($value) ? trim($value) : '';
    }

    public function can(string $permission): bool
    {
        return $this->isSuperAdmin() || Permissions::can($this->user, $permission);
    }

    public function isSuperAdmin(): bool
    {
        return Permissions::can($this->user, 'admin.full');
    }

    /** True only when the actor holds every key. */
    public function canAll(array $keys): bool
    {
        foreach ($keys as $key) {
            if (!$this->can((string) $key)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Escalation guard: may the actor edit or assign this role?
     * Only when every permission the role holds is also held by the actor.
     * Reads the database directly (not the cache) because this is a security decision,
     * and returns false if the query fails.
     */
    public function canManageRole(int $roleId): bool
    {
        $keys = $this->db->run(
            'SELECT p.perm_key FROM role_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE rp.role_id = ?',
            [$roleId], 'ALL', PDO::FETCH_COLUMN
        );
        return is_array($keys) && $this->canAll($keys);
    }
}
