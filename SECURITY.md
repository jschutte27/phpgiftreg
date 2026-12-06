# Security Implementation Guide

How the PHP Gift Registry protects itself, what to configure when deploying it, and what is still left to do.

## Protections

### 1. Output Escaping (XSS)
- Templates use Smarty 5 (installed with Composer) with `escape_html` enabled, so every `{$variable}` is HTML-escaped automatically.
- Don't add `|escape` to template variables (it would double-escape). Don't escape values in PHP before assigning them to Smarty either.
- The only intentional exception is admin-defined rank HTML (`{$row.rendered nofilter}`). Use `nofilter` only for trusted, admin-authored markup.

### 2. CSRF Protection
- Every action that changes data is **POST-only** and must carry the session's CSRF token. GET requests may only view pages or open edit forms.
- The token is created once per session (so several tabs keep working) and replaced at login.
- Helpers in `includes/funcLib.php`:

```php
// Page with read-only GET views and POST changes (admin pages, events):
// rejects GETs for anything except the listed actions, checks the token on POST.
[$action, $input] = getActionRequest(["", "edit"]);

// Any other handler that changes data:
requireCSRF();   // 403 unless POST with a valid token
```

- Forms include `<input type="hidden" name="csrf_token" value="{$csrf_token}">`. `$csrf_token` is assigned to every template by `MySmarty::display()`.
- Action links (delete, reserve, approve, ...) are marked `data-method="post"`. `js/giftreg.js` submits them as POST forms carrying the token from `<meta name="csrf-token">`. Without JavaScript the link is refused rather than acted on.

### 3. Authorization
- Pages that change an item, event or account check that the record belongs to the current user (or that the user is an admin).
- Shopping (`shop.php`): the shopper must be approved by the list owner *before* any action runs, and the item must be on that owner's list.
- Shopping requests are only allowed for approved members of the user's own families.
- The home page only shows events that are system-wide, the user's own, from people they shop for, or from members of their families.

### 4. Authentication and Password Reset
- Passwords are hashed with bcrypt. The minimum length (`MIN_PASSWORD_LENGTH`) is enforced at setup, on profile change and on reset.
- Reset links contain a random 64-character token, expire after 24 hours and can be used once. The admin "reset password" action always e-mails the address on file.
- Passwords are never sent by e-mail. When an account becomes usable (approved, self sign-up without approval, or added by an admin), the e-mail contains the username and a single-use link to choose a password, valid for 7 days (`createPasswordLink()` in `includes/funcLib.php`).
- **Links in e-mails are built only from `BASE_URL`**, never from the request's `Host` / `X-Forwarded-Host` headers (which an attacker could use to send a victim's reset link to their own site). If `BASE_URL` is unset, password resets are refused.
- Google sign-in sends a random, single-use `state` value and the callback rejects a missing or wrong one (login CSRF). Accounts are linked or created by e-mail only if Google reports the address as verified.

### 5. Rate Limiting
- Login: 5 failed attempts per username per client IP in 15 minutes; a successful login resets the count.
- Forgot password: 3 reset e-mails per username per hour, and 10 requests per client IP per hour (so one client can't mail every user or probe for usernames at speed).
- Counts are stored as JSON files in the container's temp directory: per server, cleared when the container is recreated.
- Behind a reverse proxy, set `TRUSTED_PROXIES` (see below). Otherwise every visitor shares the proxy's IP: the login limit becomes per-username, and the forgot-password IP limit is shared by all visitors.

### 6. Sessions
- Session cookies are `HttpOnly` and `SameSite=Lax`, and `Secure` when the site is served over HTTPS.
- HTTPS is decided by `BASE_URL` when it is set (correct behind a proxy that terminates TLS). Otherwise the request's `HTTPS` / `X-Forwarded-Proto` is used.
- The session ID is regenerated at login, and `SESSION_TIMEOUT` (seconds since login) is enforced on the server.
- Session IDs and session contents are never written to logs.

### 7. File Uploads
- MIME type checked with `finfo`, image validity checked with `getimagesize`, 5 MB limit.
- Stored under a random filename with only a `jpg`/`jpeg`/`png`/`gif` extension.
- The Docker image refuses to run PHP from `item_images/` and turns off directory listings.

### 8. Security Logging
- `logSecurityEvent()` writes `[SECURITY]` lines (e.g. `LOGIN_FAILED`, `LOGIN_RATE_LIMITED`, `PASSWORD_RESET_RATE_LIMITED`) to the PHP error log, which is the container log in Docker. They never go to a file under the web root.
- Passwords are never logged.

## Security Headers

`includes/security.php` is loaded by `funcLib.php`, so every page sends:

```
X-Frame-Options: DENY
X-Content-Type-Options: nosniff
X-XSS-Protection: 0
Referrer-Policy: strict-origin-when-cross-origin
Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline' https://ajax.googleapis.com; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'
Strict-Transport-Security: max-age=31536000; includeSubDomains   (HTTPS only)
```

The CSP allows the third-party origins the templates actually use: jQuery from `ajax.googleapis.com` and the font that `bootstrap.css` imports. If you add another external script, stylesheet or font, add its origin here or it will be blocked.

## Web Server Hardening (Docker image)

The whole application is copied into the document root, so `src/docker/apache-giftreg.conf` refuses requests for anything that isn't meant to be served:
- `includes/`, `templates/`, `templates_c/`, `cache/`, `configs/`, `vendor/`, `docker/`
- `composer.json`, `composer.lock`, `Dockerfile`, `INSTALL`, `CREDITS`, `README.md` and dotfiles (`.env*`, `.gitignore`, ...)

It also turns off directory listings and blocks PHP execution in `item_images/`. Writable directories are owned by `www-data` (mode 755), not world-writable.

When not using the Docker image, apply equivalent rules in your web server's configuration.

### Real client IP behind a proxy (Cloudflare Tunnel)

Set `TRUSTED_PROXIES` to the address Apache sees for the proxy (e.g. the `cloudflared` host). `src/docker/start.sh` then enables `mod_remoteip` with `REMOTE_IP_HEADER` (default `CF-Connecting-IP`), and only honours that header on connections from the listed proxies. To verify, fail one login and check that the `LOGIN_FAILED ... IP:` log line shows a visitor's IP, not the proxy's.

## Deployment Checklist

### Before deployment
1. **Environment** (see `CONFIGURATION.md`)
   - [ ] Copy `src/.env.example` to `.env` and set real values
   - [ ] Set `BASE_URL` to the public `https://` URL (required for password resets)
   - [ ] Behind a proxy or Cloudflare Tunnel: set `TRUSTED_PROXIES`
   - [ ] Set a strong database password (the `docker-compose.yml` defaults are for local testing only)
   - [ ] Don't publish MySQL's port (3306) outside the host in production
2. **Build**
   - [ ] Rebuild the image (`docker compose up --build`) so it uses the committed `composer.lock`, the Apache config and the start script
3. **Application settings**
   - [ ] `PASSWORD_HASHER=BCRYPT`, suitable `MIN_PASSWORD_LENGTH` and `SESSION_TIMEOUT`
   - [ ] `NEWUSER_REQUIRES_APPROVAL=1` unless open signup is intended
   - [ ] SMTP settings for outgoing mail
4. **First run**
   - [ ] Run `setup.php` immediately to create the admin account (it works without login until the first user exists)

### After deployment
- [ ] Watch the container log for `[SECURITY]` lines (failed logins, rate limiting)
- [ ] Confirm `/includes/config.php` and `/templates/home.tpl` return 403
- [ ] Load a few pages with the browser's developer console open and check for CSP violations

## Remaining Considerations

- **Error messages:** several pages still show raw database errors (`die("sql exception: ...")`). Replace them with a generic message plus `error_log()`.
- **Username enumeration:** "forgot password" says whether a username exists (slowed, not prevented, by the per-IP limit).
- **Logout via GET:** a third-party page can log a user out (nuisance only).
- **Document root:** moving the entry pages into a `public/` directory would remove the need for the Apache deny rules.
- **CSP:** `'unsafe-inline'` is still required by inline scripts and `onClick` handlers in the templates. Moving those into `.js` files would allow a stricter policy.
- **Two-factor authentication** for admin accounts.

## Version History

See [CHANGELOG.md](CHANGELOG.md) for the full list of changes and upgrade notes for each release.

- **v2.3.0**: Security hardening
  - Smarty 5 via Composer with automatic output escaping (fixes stored XSS)
  - CSRF tokens and POST-only for every state-changing action
  - Authorization fixes for shopping, shopping requests and events
  - `BASE_URL` for e-mail links (fixes reset-link host header injection) and the Secure cookie flag
  - Server-side session timeout, Google OAuth `state` and verified-e-mail checks, reset password length enforced
  - Login and password-reset rate limiting
  - Security headers active on every page, with a CSP that matches the templates
  - PHPMailer 7.4 (advisories in all 6.x releases), committed `composer.lock`
  - Apache hardening in the Docker image; optional trusted-proxy client IP (`TRUSTED_PROXIES`)
- **v2.2.0**: Critical security vulnerabilities addressed
  - CSRF protection implemented
  - File upload security enhanced
  - Session security improved
  - Input/output sanitization added
  - Error handling secured
  - Database credentials externalized
