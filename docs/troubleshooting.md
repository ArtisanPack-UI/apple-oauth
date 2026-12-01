---
title: Troubleshooting
menu_order: 99
---

# Troubleshooting

Symptoms, their usual causes and how to fix them. Exception messages are listed in full in [Exceptions](reference/exceptions.md).

## iCloud returns `401` for the Apple access token

**Cause:** iCloud Calendar (CalDAV), Contacts (CardDAV) and Mail (IMAP/SMTP) don't accept OAuth tokens. Sign in with Apple only issues tokens for identity, and they only work against Apple's `/auth/*` endpoints.

**Fix:** Use the user's Apple ID and an app-specific password over Basic auth for iCloud services. This package can't help with that. See [What this package can't do](home.md#what-this-package-cant-do).

## The callback returns `419 Page Expired`

**Cause:** Apple posts the callback as a form from its own origin, so it carries no Laravel CSRF token and the CSRF middleware rejects it.

**Fix:** Exempt the callback path from CSRF verification:

- **Laravel 11 and newer:** `$middleware->validateCsrfTokens( except: [ 'apple/callback' ] );` in `bootstrap/app.php`.
- **Laravel 10:** add `'apple/callback'` to `$except` in `App\Http\Middleware\VerifyCsrfToken`.

The `state` parameter that `handleCallback()` checks against the session protects the callback instead. See [OAuth → Callback](oauth/callback.md).

## The connect route throws "Apple OAuth credentials are not configured."

**Cause:** The active credential driver has no `client_id` or `redirect_uri`.

**Fix:** Check that:

- `config( 'apple-oauth.driver' )` is the driver you expect.
- With the `config` driver, `APPLE_OAUTH_CLIENT_ID` and `APPLE_OAUTH_REDIRECT_URI` are set, plus either `APPLE_OAUTH_CLIENT_SECRET` or all of `APPLE_OAUTH_TEAM_ID`, `APPLE_OAUTH_KEY_ID` and `APPLE_OAUTH_PRIVATE_KEY`. Run `php artisan config:clear` if you cache config.
- With the `database` or `cms` driver, credentials were saved with `save()` and are still readable. A rotated `APP_KEY` makes encrypted credentials unreadable, and the driver then reports itself unconfigured. See [What happens when I rotate `APP_KEY`?](faq.md#what-happens-when-i-rotate-app_key)
- In broker mode, the broker URL, site ID, site secret and `broker.return_url` are set. See [Broker Mode](broker-mode.md).

## The callback throws "OAuth state mismatch; possible CSRF attempt."

**Cause:** The session lost the `apple-oauth.state` value between the connect route and the callback, almost always because the session cookie didn't come back with Apple's form post. "Apple id_token nonce mismatch." has the same causes.

**Fix:** Check that:

- `SESSION_DRIVER` isn't `array` or `null`.
- `SESSION_SAME_SITE` is `lax` (the default) or `none`. `strict` drops the cookie on Apple's cross-site post, and `none` only works with `SESSION_SECURE_COOKIE=true`.
- `SESSION_SECURE_COOKIE` matches the scheme. Apple's return URL is HTTPS, so production needs `true`.
- The connect route and the return URL are on the same host, or the session cookie's domain covers both.

## The callback throws "OAuth session missing user context."

**Cause:** The callback ran without a prior call to `authorizationUrl()` in the same session, for example when someone opens the return URL directly or the session expired during consent.

**Fix:** Start the flow from your connect route. If it happens to real users, check the session lifetime and the cookie settings from the previous entry.

## The code exchange fails with `invalid_client`

**Cause:** Apple couldn't match the client secret to your Services ID. The Services ID, team ID, key ID and `.p8` key must all belong to the same Apple Developer team, and a pre-minted `APPLE_OAUTH_CLIENT_SECRET` stops working after it expires (six months at most).

**Fix:** Check each value against Apple Developer, then discard the cached client secret with `AppleOAuth::clientSecret()->forget()`. If you set `APPLE_OAUTH_CLIENT_SECRET`, remove it so the package signs its own. See [Client-Secret JWT](client-secret.md).

## The code exchange fails with `invalid_grant`

**Cause:** The authorization code was already used or has expired (Apple's codes last five minutes), or the `redirect_uri` sent with the exchange doesn't match the one used to start the flow.

**Fix:** Don't retry the callback with the same code. Send the user through the connect route again, and make sure `APPLE_OAUTH_REDIRECT_URI` exactly matches a Return URL on the Services ID.

## The callback throws "Apple id_token audience mismatch."

**Cause:** The id_token was issued for a different client ID than the one configured, usually because `APPLE_OAUTH_CLIENT_ID` holds the App ID's bundle ID instead of the Services ID.

**Fix:** Set `APPLE_OAUTH_CLIENT_ID` to the Services ID identifier. See [Apple Developer Setup](installation/apple-developer-setup.md).

## The callback throws "Apple id_token is expired."

**Cause:** The server clock is behind or ahead of Apple's.

**Fix:** Sync the server clock with NTP.

## A refresh disconnects the connection with `invalid_grant`

**Cause:** Apple no longer honors the refresh token. The user removed your app from their Apple ID's Sign in with Apple settings, the token aged out, or Apple invalidated it after an account change.

**Fix:** None is needed on the package side. It marks the connection disconnected with the reason `Refresh token revoked or expired.` and throws `TokenRefreshException`. Ask the user to connect again. See [Tokens](tokens.md).

## Loading the private key fails

**Cause:** `APPLE_OAUTH_PRIVATE_KEY` points at a file the web server can't read, holds a truncated PEM, or holds a key on a curve other than P-256.

**Fix:** Use an absolute path to the `.p8` file Apple issued, readable by the web-server user, or paste the full PEM including the `BEGIN` and `END` lines. Only P-256 keys work with ES256. See [Client-Secret JWT](client-secret.md).

## Other questions

The [FAQ](faq.md) covers missing names and emails on later sign-ins, `LicenseExpiredException` in broker mode and rotating `APP_KEY`.
