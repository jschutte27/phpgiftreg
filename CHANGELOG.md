# Changelog

All notable changes to PHP Gift Registry are listed here.

## [2.3.0] - 2026-12-06

A security release. It fixes stored cross-site scripting (XSS), cross-site request forgery (CSRF) on every action that changes data, missing permission checks, and password-reset link hijacking. It also moves the app to PHP 8.6 and Smarty 5, and stops sending passwords by e-mail.

**Upgrading from 2.2.0:** there are no database changes, but there are new settings and a new PHP version. Read [Upgrade notes](#upgrade-notes) before deploying.

### Security

- **Automatic output escaping.** Smarty 5 now escapes every template variable. This fixes stored XSS in:
  - user full names on the admin Users page (settable by anyone through public sign-up);
  - the shopping-list page title;
  - item URLs;
  - item sources on the shopping list.

  Only rank HTML written by an admin is output unescaped.
- **CSRF protection everywhere.** Every action that changes data is now POST-only and needs a per-session token. That includes:
  - the admin pages: users, families, categories and ranks;
  - events;
  - home-page actions;
  - deleting items, shopping actions and marking items received;
  - messages and profile updates.

  Previously, a link on another site could trigger these. One example was a one-click link that took over an admin account. Action links now submit as POST requests through `js/giftreg.js`, and without JavaScript they're refused.
- **Permission checks:**
  - Shopping actions check the shopper is approved *before* acting, and only work on items on that person's list. Items could previously be reserved or copied by ID.
  - Shopping requests can only be sent to approved members of your own families.
  - The home page only shows events that are system-wide, your own, or from your families and the people you shop for.
  - The admin "reset password" action always mails the address on file and ignores any address in the request.
- **Password-reset link hijacking fixed.** Links in e-mails are built only from the new `BASE_URL` setting, never from the request's `Host` or `X-Forwarded-Host` headers. Without `BASE_URL`, password resets are refused.
- **Passwords are no longer sent by e-mail.** E-mails for approved, signed-up and admin-created accounts now contain the username and a single-use link to choose a password, valid for 7 days. Approving an account no longer replaces its password.
- **Rate limiting:**
  - Login: 5 failed attempts per username per IP address in 15 minutes.
  - Forgot password: 3 requests per username and 10 per IP address per hour.
- **Sessions:**
  - `SESSION_TIMEOUT` is now enforced on the server.
  - The cookie is marked `Secure` whenever the site is served over HTTPS, including behind a proxy that handles HTTPS.
  - Session IDs and contents are no longer written to logs.
- **Google sign-in:**
  - Protected against login CSRF with a single-use `state` value.
  - Accounts are linked or created only for e-mail addresses Google reports as verified.
- **Password resets** now enforce `MIN_PASSWORD_LENGTH`. The check previously never ran.
- **Security headers** are now sent on every page:
  - a Content Security Policy that matches the templates;
  - `X-Frame-Options`, `nosniff` and `Referrer-Policy`;
  - HSTS when the site is served over HTTPS.
- **Error display:** PHP errors are logged, not shown to visitors, and the PHP version is no longer advertised.
- **Docker image hardening:**
  - Requests for internal files are refused: `includes/`, `templates/`, `vendor/`, Composer and Docker files, and `.env`.
  - Directory listings are off.
  - PHP can't run from `item_images/`.
  - Writable directories are owned by the web server user instead of being world-writable.

### Added

- `BASE_URL` setting: the site's public address, used for links in e-mails and for HTTPS detection. **Required for password resets.**
- `TRUSTED_PROXIES` and `REMOTE_IP_HEADER` settings (default header `CF-Connecting-IP`). They pass the real visitor IP through a reverse proxy such as Cloudflare Tunnel, without letting direct visitors fake it.
- Every e-mail ends with a link back to the site, when `BASE_URL` is set.
- Shopping requests on the home page:
  - a confirmation after requesting or cancelling;
  - a "Waiting for approval" label;
  - a clearly titled cancel button that asks before cancelling.

  Previously the only visible change was the icon turning into an unlabeled cancel icon, so a second click silently cancelled the request.
- The Messages page explains why the recipient list is empty: you can only message people you're shopping for.
- A favicon.
- `CHANGELOG.md`.

### Changed

- **PHP 8.6** is now required. The Docker image uses `php:8.6-apache` with PHP's production settings.
- **Smarty 5.9**, installed with Composer. The copy of Smarty 4.5.6 kept in the repository has been removed.
- **PHPMailer 7.4.** Composer refuses to install any 6.x release because of the security advisories published on 2026-12-04.
- `composer.lock` is now committed, so builds are repeatable.
- Accounts created through sign-up or Google sign-in get e-mail copies of messages by default ("Copy on msg" on), so they see shop requests. Admin-created accounts already did.
- The application version is defined once, in `includes/config.php` (`GIFTREG_VERSION`), and shown on the login page.
- The upload limit is raised to 5 MB in the Docker image, to match the app's own limit. PHP's 2 MB default used to reject larger images first.
- `SECURITY.md` and `CONFIGURATION.md` have been rewritten to match the current code.

### Fixed

- Failed logins now show the actual reason, such as rate limiting, instead of always "Bad login."
- A failed e-mail no longer breaks the page redirect after approving or resetting a user.

## Upgrade notes

1. **Set `BASE_URL`** in `.env` to the site's public address, e.g. `https://gifts.example.com`. Without it, password resets are refused and new-account e-mails send people to the "Forgot your password?" page instead of including a link.
2. **Behind a reverse proxy or Cloudflare Tunnel,** set `TRUSTED_PROXIES` to the address Apache sees for the proxy. Otherwise every visitor appears to come from the proxy's IP, and they all share the rate limits. To check it, fail one login and confirm the `LOGIN_FAILED ... IP:` line in the container log shows a visitor's IP. See `CONFIGURATION.md`.
3. **Rebuild the image:** `docker compose up --build`. A rebuild is needed to pick up PHP 8.6, Smarty 5, the committed `composer.lock` and the Apache configuration.
4. **There are no database migrations** for this release.
5. **Custom templates:** remove any `|escape` modifiers, because escaping is now automatic and they would double-escape. Use `nofilter` only for trusted HTML.
6. **Custom forms or links that change data** must use POST and include `<input type="hidden" name="csrf_token" value="{$csrf_token}">`, or add `data-method="post"` to links.
7. **Without the Docker image:**
   - Run PHP 8.6.
   - Apply rules equivalent to `src/docker/apache-giftreg.conf` to your web server, to deny `includes/`, `templates/`, `vendor/` and dotfiles.
   - Clear `templates_c/`.
8. Existing accounts keep their "Copy on msg" setting. Users who signed up under 2.2.0 have it off until they turn it on in their profile.
