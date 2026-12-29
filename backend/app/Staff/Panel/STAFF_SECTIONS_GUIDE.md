# Adding a staff panel section and handling form submits

Staff panel URLs look like `/staffpanel/{section}/{action}/{id}/` (base: `Panel::BASE`). Every section is one class plus one Latte view. Nothing needs registering: sections are auto-discovered.

Worked example in the repo: `Sections\BlocksSection.php` with `view\staff\sections\blocks.latte` (list, save, add, delete).

## 1. The section class

Create `backend/app/Staff/Panel/Sections/NameSection.php`. The file name must end in `Section.php` and the class extends `JH\Staff\Panel\Section`.

```php
final class NotesSection extends Section
{
    public function key(): string { return 'notes'; }            // URL slug: /staffpanel/notes/
    public function title(): string { return \JH\Language::service()->trans('notes.title', [], 'staff'); }
    public function permission(): string { return 'staff.notes.manage'; }
    public function group(): string { return \JH\Language::service()->trans('group.community', [], 'staff'); }
    public function icon(): string { return 'bi-journal'; }      // Bootstrap Icons class
    public function order(): int { return 60; }                  // sidebar order, lower first

    public function handle(Context $ctx): Result
    {
        return match ($ctx->action) {
            null, 'list' => $this->index($ctx),
            'save' => $ctx->isPost() ? $this->save($ctx) : Result::notFound(),
            'delete' => $ctx->isPost() ? $this->delete($ctx) : Result::notFound(),
            default => Result::notFound(),
        };
    }
}
```

Optional overrides: `description()` (home-page card text), `summary(Context)` (cheap live figure, or `null`), `permissions()` (extra role-editor permissions as `key => label`), `canAccess(array $user)`.

### Permissions
- `permission()` is default-deny: nobody has it until a role is granted it in the role editor. Declared permissions are registered automatically, so no SQL is needed. Super admins always pass.
- Check a finer permission inside `handle` with `$ctx->can('staff.notes.delete')`.

### Grouping and order
`group()` is the sidebar heading. Reuse an existing key (`group.general`, `group.community`, `group.configuration`) or add a new `group.*` string in `assets/lang/en/staff.php`.

## 2. The Context

| Property | Meaning |
|---|---|
| `$ctx->action` | second URL segment (`save`, `delete`, ...) or `null` |
| `$ctx->id` | third URL segment as `?int` |
| `$ctx->post` / `$ctx->query` | `$_POST` / `$_GET` arrays |
| `$ctx->baseUrl` | section URL, always ends with `/` (use for redirects) |
| `$ctx->db` | `Dbexec` that **throws** on error, so a failed write aborts the request |
| `$ctx->isPost()`, `$ctx->userId()`, `$ctx->can()`, `$ctx->str($key)`, `$ctx->input($key, $default)` | helpers |

## 3. Results

`handle()` must return a `Result`:
- `Result::view('sections/notes.latte', $data)`: renders `view/staff/sections/notes.latte`.
- `Result::redirect($ctx->baseUrl, 'Saved.', 'success')`: 303 redirect with a flash message. Type is `success` or `danger`. Only pass URLs built by your own code.
- `Result::notFound()`: 404. Redirecting to a wrong URL also shows as 404, so always build URLs from `$ctx->baseUrl`.

## 4. The view

Create `view/staff/sections/notes.latte`. The panel injects `$base` (same as `$ctx->baseUrl`), `$csrfKey` and `$csrfToken` into every view.

```latte
<form method="post" action="{$base}save/">
    <input type="hidden" name="{$csrfKey}" value="{$csrfToken}">
    <input type="text" name="title" class="form-control">
    <button type="submit" class="btn-solid theme-primary">{=t('notes.save', 'staff')}</button>
</form>
```

Rules:
- Every POST form **must** include the CSRF hidden field. The panel rejects a POST with a missing or expired token before your code runs (flash: "expired").
- Use `method="post"` for anything that changes data. Links (GET) must never change data. In `handle()` guard actions with `$ctx->isPost()`.
- Action URL = `{$base}{action}/` or `{$base}{action}/{id}/`.
- Per-row buttons: one form with `<button formaction="{$base}delete/{$row['id']}/" formmethod="post">` works. The form's CSRF field is submitted with it.
- Arrays of rows: name fields `rows[{$id}][field]`. A checkbox needs a hidden `0` input before it so unchecked values are submitted.
- Show text from the language files with `{=t('key', 'staff')}`. Add keys to `assets/lang/en/staff.php`. Latte escapes output by default; never use `|noescape` on user data.

## 5. Handling a submit safely

```php
private function save(Context $ctx): Result
{
    $title = trim((string) ($ctx->post['title'] ?? ''));
    if ($title === '' || mb_strlen($title) > 100) {
        return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('notes.invalid', [], 'staff'), 'danger');
    }

    $ctx->db->begin();
    $ctx->db->run('INSERT INTO notes (title, created_by) VALUES (?, ?)', [$title, $ctx->userId()]);
    Audit::log($ctx, 'notes.create', $this->key(), ['title' => $title]);
    $ctx->db->commit();

    return Result::redirect($ctx->baseUrl, \JH\Language::service()->trans('notes.saved', [], 'staff'));
}
```

Checklist:
1. **Validate everything**: types (`filter_var(..., FILTER_VALIDATE_INT)`), ranges, lengths, allowed values (`in_array(..., true)`), and that ids you update exist.
2. **Use prepared statements** (`?` placeholders). Never concatenate user input into SQL. Only whitelisted identifiers (such as column names) may be interpolated.
3. **Transaction + audit**: wrap writes in `$ctx->db->begin()` / `commit()` and call `Audit::log($ctx, 'section.action', $this->key(), [details])`. Transactions cannot be nested, so do not start one if a helper you call already does.
4. **Post/Redirect/Get**: always answer a successful POST with `Result::redirect` so a refresh does not resubmit.
5. **Show form errors in place** (instead of redirecting) by returning `Result::view(...)` with the submitted values and an `$errors` list, as `ReputationSection::formError` does.
6. **Clear caches** a change affects (for example `Init::cache()->delete('blocks_left')`).

## 6. Storing settings

Simple options belong in `app_config_settings` (`setting_key`, `setting_group`, JSON `setting_value`):

```php
$ctx->db->run(
    'INSERT INTO app_config_settings (setting_key, setting_group, setting_value, updated_by) VALUES (?, ?, ?, ?)
     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by), updated_at = CURRENT_TIMESTAMP',
    ['my_key', 'site', json_encode($value, JSON_THROW_ON_ERROR), $ctx->userId()]
);
```

`Config::site_config()` only reads keys listed in `Config::SETTING_GROUPS` and present in the defaults array, so register new keys in both places. For a plain settings form with no custom logic, extend `ConfigGroupSection` instead and add the key to a group, which gives you the form, validation and audit for free.

## 7. Tests

Follow `backend/tests/blocks_section.php` and `staff_reputation.php`: compile the view with Latte, and unit-test validation with a fake `Dbexec`. Avoid `Language::service()`, `Config::site_config()` and `new Dbexec()` unless stubbed. Run with `php backend/tests/<name>.php`, and `php -l` every changed file.

## 8. Checklist for a new section

1. `Sections/NameSection.php` (key, title, permission, group, icon, order, `handle`).
2. `view/staff/sections/name.latte` with the CSRF field on every POST form.
3. Language keys in `assets/lang/en/staff.php`.
4. Migration in `database/` if you add tables (use `CREATE TABLE IF NOT EXISTS`).
5. Grant the new permission to a role in the role editor.
