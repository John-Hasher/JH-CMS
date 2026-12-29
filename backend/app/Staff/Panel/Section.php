<?php
declare(strict_types=1);

namespace JH\Staff\Panel;

use JH\User\Permissions;

/**
 * A section of the staff panel. To add a new one, drop a class named *Section.php
 * into src/Sections/ that extends this. It is discovered automatically: it shows up in
 * the sidebar for anyone holding permission(), and its permissions appear in the role editor.
 */
abstract class Section
{
    /** URL slug, lowercase letters, digits and dashes: /staff/{key}/ */
    abstract public function key(): string;

    abstract public function title(): string;

    /** Permission needed to see and use this section. Default deny: nobody has it until a role is granted it. */
    abstract public function permission(): string;

    /** Whether this user may open the section. Sections can allow multiple independent permissions. */
    public function canAccess(array $user): bool
    {
        return Permissions::can($user, $this->permission());
    }

    /** Handle GET and POST. $ctx->action and $ctx->id come from /staff/{key}/{action}/{id}/ */
    abstract public function handle(Context $ctx): Result;

    /** Heading this section is listed under in the sidebar and on the home page. Sections with the same name are grouped. */
    public function group(): string
    {
        return \JH\Language::service()->trans('group.general', [], 'staff');
    }

    /** One line shown on the section's card on the home page */
    public function description(): string
    {
        return '';
    }

    /** Optional live figure for the home page card, e.g. "12 roles". Return null for none. Keep the query cheap. */
    public function summary(Context $ctx): ?string
    {
        return null;
    }

    /** Bootstrap Icons class for the sidebar */
    public function icon(): string
    {
        return 'bi-grid-fill';
    }

    /** Sidebar order, lower first */
    public function order(): int
    {
        return 100;
    }

    /**
     * Permissions this section adds to the role editor (perm_key => label).
     * Registered automatically; override to declare more than the access permission.
     * @return array<string, string>
     */
    public function permissions(): array
    {
        return [$this->permission() => 'Access: ' . $this->title()];
    }

    /**
     * Compute clamped pagination metadata for section listings.
     * @return array{page: int, pages: int, offset: int, perPage: int}
     */
    protected function paginate(int $total, int $page, int $perPage): array
    {
        $perPage = max(1, $perPage);
        $pages = max(1, (int) ceil(max(0, $total) / $perPage));
        $page = max(1, min($page, $pages));
        return [
            'page'    => $page,
            'pages'   => $pages,
            'offset'  => ($page - 1) * $perPage,
            'perPage' => $perPage,
        ];
    }
}
