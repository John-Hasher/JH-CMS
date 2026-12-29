# Adding Staff Panel Sections

Staff panel sections are discovered automatically. No route or section registry needs to be edited.

## 1. Add the section class

Create `backend/app/Staff/Panel/Sections/ExampleSection.php`. The class name must end in `Section`, extend `JH\Staff\Panel\Section`, and use the `JH\Staff\Panel\Sections` namespace. The panel loads matching files from this directory and sorts them by `order()`.

Implement the required methods: `key()`, `title()`, `permission()`, and `handle(Context $ctx): Result`. The key must be unique and contain only lowercase letters, digits, or hyphens; it becomes the URL path, for example `/staffpanel/example/`.

```php
<?php
declare(strict_types=1);

namespace JH\Staff\Panel\Sections;

use JH\Staff\Panel\Context;
use JH\Staff\Panel\Result;
use JH\Staff\Panel\Section;

final class ExampleSection extends Section
{
    public function key(): string
    {
        return 'example';
    }

    public function title(): string
    {
        return \JH\Language::service()->trans('example.title', [], 'staff');
    }

    public function permission(): string
    {
        return 'staff.example.view';
    }

    public function handle(Context $ctx): Result
    {
        if ($ctx->action !== null && $ctx->action !== 'list') {
            return Result::notFound();
        }

        return Result::view('sections/example.latte', [
            'message' => \JH\Language::service()->trans('example.message', [], 'staff'),
        ]);
    }
}
```

## 2. Add the view and translations

Create `view/staff/sections/example.latte`. It is included inside the shared staff-panel layout. Data passed to `Result::view()` is available as template variables.

```latte
<h2>{=t('example.title', 'staff')}</h2>
<p>{$message}</p>
```

Add `example.title` and `example.message` to `assets/lang/en/staff.php` and the corresponding catalogs for supported languages. Use translation keys for visible text rather than hardcoding it in the section or template.

## 3. Configure access and navigation

The section appears in the sidebar and home page for users who can access its `permission()`. That permission is added to the `Staff panel` category automatically. Open **Staff panel > Roles** once to synchronize newly declared permissions, then grant `staff.example.view` to the intended roles. Users with `admin.full` can access every section.

Override these optional methods when useful:

- `group()` controls the sidebar and home-page heading.
- `description()` supplies the section card's short description.
- `icon()` supplies a Bootstrap Icons class.
- `order()` controls its position; lower values appear first.
- `summary(Context $ctx)` supplies a small live value on the home-page card. Keep its query cheap; failures are ignored on the home page.
- `permissions()` declares extra permission keys. Check them with `$ctx->can('permission.key')` before sensitive actions.

## Request and form conventions

The route is already registered at `/staffpanel/{section}/{action}/{id}/`. `$ctx->action` and `$ctx->id` come from that URL; `$ctx->input()` reads POST then query data, and `$ctx->str()` reads a trimmed POST string. Return `Result::view()`, `Result::redirect()`, or `Result::notFound()` from the handler.

POST requests are CSRF-checked by the panel before `handle()` runs. The shared template provides `$csrfKey`, `$csrfToken`, and `$base` for forms and links. Continue to enforce section-specific permissions in handlers, validate submitted values, and use parameterized database queries through `$ctx->db`.

Validate the new class with `php -l backend/app/Staff/Panel/Sections/ExampleSection.php`, then open the section as an authorized role and verify its permission assignment and view.

## System logs

The read-only **System logs** section lists application log channels and their rotated files, with line filtering and pagination. It requires `staff.logs.view`; synchronize permissions in **Roles** and grant access only to trusted staff because logs can contain sensitive data.
Block direct web access to the configured `LOG_LOC`. The default `exports/Logs/` includes Apache `.htaccess` protection; configure an equivalent deny rule for Nginx, servers that ignore `.htaccess`, and any custom log directory.
Run its isolated checks with `php backend/tests/system_logs.php`.

## OMDb

Configure the OMDb API key and cache lifetime under **Staff panel > Site**. The key is hidden in the form; leave it blank to keep it or select the clear checkbox to remove it. A cache lifetime of 0 disables response caching, but posters are still saved.

Use `JH\Common\Omdb` to fetch JSON data by IMDb ID, title, or search term:

```php
$omdb = new \JH\Common\Omdb();
$movie = $omdb->fetch(['i' => 'tt1285016', 'plot' => 'full']);
$results = $omdb->fetch(['s' => 'The Matrix', 'type' => 'movie', 'page' => 1]);
```

Failures are logged to the `omdb` log channel and throw an exception. Only successful responses are cached. Available posters in title and search results are downloaded to `images/poster/` and their `Poster` fields contain local URLs. Posters remain on disk until removed; missing files are downloaded again even when the OMDb response is cached.

Run the isolated checks with `php backend/tests/omdb.php`.

## Moderation panel

The separate `/modpanel/` requires `mod.panel` and the relevant category's `.edit` permission. **History** lists closed reports only for permitted categories, with category filtering and numbered pagination (25 reports per page). Review is read-only and shows the item's current moderator updates, not a snapshot of its past state; deleted items cannot be reviewed.

The staff-menu badge counts individual open reports in permitted categories. It refreshes every minute while the page is visible and immediately after closing reports; counts above 99 are shown as `99+` with the exact count in the accessible label.

Forum post reports use the `forum_post` type, distinct from legacy `forum` reports. Staff need both `forum.edit` and access to read the reported topic; the forum queue, history, and pending badge only include posts they can read. The moderation dialog displays the exact current text of reported forum posts, comments, and user-wall posts and links to the specific visible post or comment when its source is accessible. Links from the moderation panel highlight the target with a border. Comment links load the page containing the target and expand its replies; unsupported, deleted, or inaccessible targets have no link. Deleted forum posts cannot be reviewed. Legacy `forum` reports remain separate and cannot be reviewed through this workflow.

Before deploying, apply `database/012_forum_post_reports.sql` to create the forum-post moderation-state table and extend the report-type enum. Check the existing enum for any local custom values before applying it. Run the isolated checks with `php backend\tests\forum_reports.php` and `php backend\tests\modpanel.php`.

## Uploader control

The separate `/uploadercontrol/` requires `uploads.control` or `admin.full`. Staff can search by username, filter pending requests by view, status, or assignee, and review finished requests. Saving assigns the request to the current moderator; concurrent edits must be reviewed again before saving. Recording an uploader decision does not change the user's upload permission: authorized staff must manage that separately in the Users section.

Run the isolated checks with `php backend\tests\uploader_control.php` and `php backend\tests\uploader_control_controller.php`.