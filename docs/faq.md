---
title: FAQ
menu_order: 95
---

# FAQ

## Setup

### Do I need a paid Apple Developer account?

Yes. Sign in with Apple is only available on active [Apple Developer Program](https://developer.apple.com/programs/) memberships — the free tier doesn't get it. See [Apple Developer Setup](installation/apple-developer-setup.md).

### Why is the return URL required to be HTTPS?

Apple refuses to register `http://` return URLs on the Services ID. In development, use Laravel Herd's per-site TLS, `valet secure`, or a similar tool to expose an HTTPS local URL.

The package also refuses to POST to a non-HTTPS token endpoint — sending a signed `client_secret` JWT over cleartext HTTP would leak it. If you override `apple-oauth.endpoints.token` for a test double, keep it HTTPS.

### Can I use this package without the CMS framework?

Yes. The CMS framework is only required if you set `APPLE_OAUTH_DRIVER=cms`. The default [`config` driver](drivers/config.md) and the [`database` driver](drivers/database.md) work without it. If you pick `cms` without the framework installed, the driver throws a `RuntimeException` at construction time with a message pointing at the fix — see [CMS Driver → Fail-fast](drivers/cms.md#fail-fast-when-the-framework-isnt-installed).

### Can I avoid setting up an Apple Developer account for every site?

Yes. Since 1.1.0 you can use [broker mode](broker-mode.md). Set `APPLE_OAUTH_MODE=broker` and point the site at an ArtisanPack UI OAuth broker. The broker holds the Services ID and `.p8` key, and each site holds only its broker URL, site ID, and site secret.

### Why does a broker-mode refresh throw `LicenseExpiredException`?

The broker refused the refresh because the site's license lapsed past its grace period. The Apple connection is still valid and stays connected. Send the user to `$e->getRenewUrl()`, and refreshes resume once the license is renewed. See [Exceptions → LicenseExpiredException](reference/exceptions.md#licenseexpiredexception).

## Credentials

### Where should I put my `.p8` private key?

Absolute filesystem path, mode `600`, owned by the web-server user. `APPLE_OAUTH_PRIVATE_KEY` accepts either a path or inline PEM — **prefer the path**. `php artisan config:cache` freezes `env()` reads into `bootstrap/cache/config.php`, so an inline PEM would sit in the cache file in cleartext.

Development machines: `~/.config/artisanpack/AuthKey_XXXXXXXXXX.p8` owned by your user. Production: somewhere the web-server user can read, or store the key material encrypted via the [`database`](drivers/database.md) / [`cms`](drivers/cms.md) driver.

### How do I rotate the `.p8` key?

1. Generate a new key in Apple Developer → Keys → **+**.
2. Update `APPLE_OAUTH_KEY_ID` and `APPLE_OAUTH_PRIVATE_KEY` (or `save()` new values via the [`database`](drivers/database.md) / [`cms`](drivers/cms.md) driver).
3. Discard the cached JWT: `AppleOAuth::clientSecret()->forget();`.
4. Revoke the old key in Apple Developer once you've confirmed the new one mints valid JWTs.

Details: [Client-Secret JWT → Rotating the .p8 key](client-secret.md#rotating-the-p8-key).

### Can I use a P-384 key?

No. ES256 is defined only over the P-256 curve. [`ClientSecretGenerator`](reference/client-secret-generator.md) enforces this at load time — a non-P-256 key throws:

```text
Apple OAuth private_key must be a P-256 (prime256v1) EC key; ES256 does not accept other curves.
```

Apple's Sign in with Apple keys are P-256 by default; you'd only hit this if you brought your own key or mistakenly re-used a P-384 key from another integration.

### What happens when I rotate `APP_KEY`?

Any encrypted values become unreadable until you re-encrypt them. Two places matter:

1. **`private_key` and `client_secret` in `apple_configurations` / CMS Settings** — the [`database`](drivers/database.md) and [`cms`](drivers/cms.md) drivers log a warning and treat the row as unconfigured. `isConfigured()` returns `false`; attempts to build an authorization URL throw `OAuthException("Apple OAuth credentials are not configured.")`.
2. **`access_token`, `refresh_token`, `id_token` in `apple_connections`** — Eloquent's `encrypted` cast throws `DecryptException` on read.

Plan a re-encryption pass alongside key rotations. If you can't, at minimum re-save the credentials via `app( ConfigurationRepository::class )->save()` — every connected user will need to reconnect (their token columns are dead) but the credential driver will start reporting configured again.

## OAuth flow

### Can I use the access token to sync iCloud Calendar, Contacts or Mail?

No. Sign in with Apple is an identity provider: its only scopes are `name` and `email`, and Apple has no OAuth API for iCloud. iCloud CalDAV, CardDAV and IMAP/SMTP only accept the user's Apple ID with an app-specific password over Basic auth, and they reject the access token with `401`. The token only works against Apple's own `/auth/*` endpoints, such as revocation. Calendar sync is planned for a separate `artisanpack-ui/apple` package, specced in [ArtisanPack-UI/bookings#44](https://github.com/ArtisanPack-UI/bookings/issues/44).

### Why is the user's name missing on later sign-ins?

Apple sends the one-shot `user` object, which carries the name, only on the **first** authorization for a given Services ID + user pair, and never again. Save the name in your callback the first time. See [OAuth → Callback](oauth/callback.md#the-one-shot-user-payload).

The email is different: it comes from the id_token's `email` claim, which Apple includes on later authorizations too. If a response ever arrives without it, [`TokenManager::store()`](tokens.md) keeps the email already stored.

### Does Apple issue a refresh token on refresh?

Not typically. Apple's `/auth/token` refresh response usually returns just an `access_token`. The OAuth2 spec permits refresh-token rotation, and [`TokenManager::refresh()`](tokens.md) persists a rotated one if Apple ever returns it — so a future change on Apple's side doesn't silently break refresh.

### Why doesn't the callback verify the id_token signature?

The id_token arrives over TLS from Apple's token endpoint on a connection your app initiated. The `sub` and `email` claims are used for identity **persistence only** — labeling the connection row so you can display "Connected as {email}" in your UI. They aren't used for authorization decisions, so JWKS signature validation would be pointless overhead.

If your use case actually authorizes off the id_token (e.g., logging the user into your app via Sign in with Apple), verify the signature externally with `firebase/php-jwt` against Apple's public keys before trusting the claims.

### Why don't disconnects revoke the token with Apple?

Local-only disconnect is faster, doesn't require a network round-trip, and avoids failure modes where Apple is unreachable. The refresh token stays valid on Apple's side until:

- The user manually revokes the Sign in with Apple grant at [appleid.apple.com](https://appleid.apple.com/) under "Sign in with Apple".
- Your app hits Apple's revoke endpoint.

If you need remote revocation, POST to `https://appleid.apple.com/auth/revoke` before calling `markDisconnected()`. See [OAuth → Disconnect](oauth/disconnect.md#local-only-revocation).

## Scopes

### How do I add a new scope?

Today you can't. Apple only exposes `name` and `email`, and Apple rejects any authorization request that includes an unrecognized scope — a registration like `Filter::add( 'ap.apple-oauth.scopes', fn ( array $s ) => [ ...$s, 'foo' ] )` will break sign-in as soon as `authorizationUrl()` is built. The `ap.apple-oauth.scopes` filter and `AppleOAuth::scopes()->register()` exist as a forward-compatible seam for the day Apple issues additional scopes. See [Scopes](scopes.md).

### Is there incremental consent like Google's?

No. Apple's scope surface is fixed at `name` + `email`, so there's nothing to incrementally consent to. The registry exposes `missing()` / `hasAllRequired()` for API parity; the `scopes` column on `apple_connections` is nullable and the OAuth flow doesn't populate it, so on a fresh row `grantedScopes()` returns `[]`, `missing()` returns `['name', 'email']`, and `hasAllRequired()` returns `false` until you set `$connection->scopes` yourself. Every real Sign in with Apple sign-in has both scopes granted — the helpers just don't know it unless you tell them.

## Runtime

Error messages and their fixes are in [Troubleshooting](troubleshooting.md).

### Can I attach connections to something other than a `User`?

Yes. Set `APPLE_OAUTH_USER_MODEL` (or `config('apple-oauth.user_model')`) to a different Eloquent model. The `BelongsTo` relation on [`AppleConnection::user()`](reference/connection-model.md#user-belongsto) resolves the model at call time.

The OAuth flow uses `$userId` as passed to [`OAuthManager::authorizationUrl()`](oauth/connect.md) — you can pass any `int|string`, so nothing forces `User` on you.

### Can I connect multiple Apple accounts per user?

Not out of the box. The `apple_connections.user_id` column has a `unique` index, and [`TokenManager::store()`](tokens.md) looks rows up by `user_id`, so connecting a second Apple ID updates the first row. Changing the schema alone isn't enough: you'd also need your own storage and lookup keyed by `apple_user_id` in place of `store()`. Sign in with Apple identifies one person, so most apps link one Apple ID per user.
