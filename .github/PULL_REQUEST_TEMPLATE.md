## Summary

<!-- Describe what this PR changes and why. -->

## Related Issue

<!-- e.g. Closes #123 -->

## Type of Change

- [ ] Bug fix (non-breaking change fixing an issue)
- [ ] New feature (non-breaking change adding functionality)
- [ ] Refactor / code quality / PSR compliance
- [ ] Security hardening
- [ ] Documentation / DX / CI
- [ ] Breaking change (explain migration impact below)

## Verification Checklist

- [ ] Follows PSR-1 / PSR-4 / PSR-12 coding standards (`declare(strict_types=1);` in `backend/app/`)
- [ ] `php -l` passes on all modified PHP files
- [ ] `php backend/vendor/bin/phpstan analyse -c backend/phpstan.neon --no-progress` passes
- [ ] `php backend/vendor/bin/phpunit -c backend/phpunit.xml` passes
- [ ] If frontend CSS/JS changed, rebuilt minified assets (`node bin/minify_assets.mjs`)
- [ ] If database schema changed, added a numbered migration in `database/migrations/` and updated `database/schema.sql`
- [ ] No secrets, personal domains, IPs, or local config files (`backend/DB.env`) included
