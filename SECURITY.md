# Security Policy

Thank you for helping keep **JH CMS** and its users safe.

## Supported Versions

Only the latest minor release in the active major branch receives security updates.

| Version | Supported |
| ------- | --------- |
| `1.x`   | Yes       |
| `< 1.0` | No        |

## Reporting a Vulnerability

**Please do not report security vulnerabilities through public GitHub issues, discussions, or pull requests.**

Report suspected vulnerabilities privately using one of the following methods:

1. **GitHub Private Vulnerability Reporting (Preferred)**: Use the repository's **Security → Advisories → Report a vulnerability** button.
2. **Email**: Send details to `admin@jhsoftworks.xyz`.

### What to Include

To help us reproduce and fix the issue quickly, please include:

- A clear description of the vulnerability and its potential impact
- Affected JH CMS version, PHP version, and relevant configuration flags (e.g., `torrents_enabled`, `csp_enforce`, `MEMBERSONLY`)
- Step-by-step reproduction instructions or a minimal proof of concept (PoC)
- Any suggested remediation or patch, if available

### Response Timeline

- **Acknowledgment**: Within **72 hours** of receipt
- **Triage & Initial Assessment**: Within **7 business days**
- **Fix & Advisory**: Coordinated once a verified patch is ready (typically within **30–90 days** depending on severity)

Please avoid accessing, modifying, or deleting real user data during testing, and give us a reasonable window to ship a fix before public disclosure.

## Scope

### In Scope

- Authentication, session handling, password reset, TOTP 2FA, and WebAuthn passkey bypasses
- Privilege escalation or authorization bypasses across RBAC permissions, Staff Panel, or Moderation Panel
- Injection vulnerabilities (SQLi, XSS, template injection, command injection, header injection)
- CSRF bypasses on state-changing routes
- SSRF or redirect validation bypasses (e.g., Web Push, webhooks, external fetching)
- Arbitrary file upload, path traversal, or `.zip` attachment validation bypasses
- REST API v1 key authentication, scope enforcement, or rate-limit bypasses
- Cryptographic issues in `SecretBox` keyring or token handling

### Out of Scope

- Vulnerabilities in third-party self-hosted deployments caused by misconfiguration (e.g., running with `APP_DEBUG=true`, missing HTTPS, exposed `DB.env` or `cache/`)
- Denial-of-service attacks relying solely on volumetric flooding
- Missing security headers on non-default web server configurations not using the provided Nginx/Apache templates
- Theoretical issues without a realistic attack vector or proof of concept
- Vulnerabilities exclusively in outdated, unsupported PHP versions (`< 8.5`) or end-of-life dependencies

## Hardening Checklist for Self-Hosters

When deploying JH CMS to production:

- Keep `APP_DEBUG=false` and ensure `backend/DB.env` and `cache/config/env.cache.php` are outside the web root with restrictive permissions (`0600`)
- Generate a strong `APP_KEY` for `SecretBox` encryption and store backups securely
- Serve the application strictly over **HTTPS** so `__Host-PHPSESSID` secure cookies and WebAuthn passkeys work properly
- Configure `TRUSTED_PROXIES` and `TRUSTED_HOSTS` in `DB.env` when running behind Nginx, Cloudflare, or a load balancer
- Enable `csp_enforce` and `staff_require_2fa` in the Staff Panel
- Run `composer audit` periodically (or from **Staff Panel → Server Info**) and keep PHP, MariaDB/MySQL, Redis, and Manticore Search up to date
- Use the provided Nginx or Apache hardening rules to block direct access to dotfiles, backups, and non-`index.php` PHP scripts
