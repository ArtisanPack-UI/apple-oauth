# ArtisanPack UI Apple OAuth Changelog

## [Unreleased]

## [1.3.0] - 2026-11-30

### Added
- User-facing messages are translatable ([#31](https://github.com/ArtisanPack-UI/apple-oauth/issues/31)). The package ships every string in `lang/en.json`, loads it as a JSON catalogue, and publishes the catalogues to `lang/vendor/apple-oauth/` with `php artisan vendor:publish --tag=apple-oauth-lang`, where an app can override individual strings. The read-only `config` driver and missing-`cms-framework` messages now go through `__()` like the rest.
- Translations: Spanish (`es`), French (`fr`), German (`de`), Brazilian Portuguese (`pt_BR`), Japanese (`ja`), Simplified Chinese (`zh_CN`), Italian (`it`), and Arabic (`ar`) catalogues ([#32](https://github.com/ArtisanPack-UI/apple-oauth/issues/32)–[#39](https://github.com/ArtisanPack-UI/apple-oauth/issues/39)). They are machine-translated and waiting for native-speaker review. Technical identifiers (`private_key`, `id_token`, `client_secret`, config keys, driver names) stay in English.
- CI checks that `lang/en.json` holds exactly the keys used in `src/`, and that every other `lang/{locale}.json` translates each key without dropping a placeholder or plural form.

### Security
- Broker mode signs `/authorize` links with `hash_hmac( 'sha256', 'jmwd-workshop:oauth-authorize', $secretPart )` instead of the SHA-256 of the site secret's plain part, which is the hash the broker stores ([#28](https://github.com/ArtisanPack-UI/apple-oauth/issues/28)). Brokers that dropped the old key refused every link with a `403`. `BrokerCredentials::SIGNING_KEY_LABEL` holds the label. Sites registered before the broker switched keys need a new site secret from the broker admin (or must register again).

### Fixed
- `TokenManager::refresh()` serializes refreshes of one connection with a cache lock and re-reads the connection after taking it, so two requests racing on an expired token make one refresh ([#28](https://github.com/ArtisanPack-UI/apple-oauth/issues/28)). When a refresh still fails because another request rotated the token first (the broker's non-terminal `409 refresh_superseded`, or `invalid_grant` after the winner saved), the winner's saved tokens are used and the connection is never disconnected. A change to either the stored access token or the stored refresh token counts as the winner's save. A request that waits more than 10 seconds for the lock throws `TokenRefreshException` with `refresh_in_progress`.
- Apple and broker refresh requests time out after 20 seconds (`AppleClient::REFRESH_TIMEOUT_SECONDS`, `BrokerClient::REFRESH_TIMEOUT_SECONDS`), shorter than the 30-second refresh lock, so a slow refresh can't outlive its lock. A refresh that times out or can't connect throws `TokenRefreshException` with `connection_failed` instead of `ConnectionException`, uses tokens another request saved meanwhile, and never disconnects.
- A revoked grant (`invalid_grant`) only disconnects the connection while its stored tokens are unchanged, checked in the same `UPDATE`. Without a refresh lock, a request that saved rotated tokens in between can no longer be overwritten with a disconnect.
- The `BrokerClient::refresh()` docblock and API reference no longer claim the broker sends no refresh token back.
- The docs, README and the `AppleOAuthManager` and `TokenProvider` docblocks no longer present Sign in with Apple tokens as authorizing iCloud CalDAV or Mail calls ([#30](https://github.com/ArtisanPack-UI/apple-oauth/issues/30)). The package is described as Sign in with Apple identity and account linking, the `caldav.icloud.com` examples are replaced with Apple's `/auth/revoke` endpoint, and a "What this package can't do" section explains that iCloud Calendar and Mail need an app-specific password.

### Documentation
- `docs/` follows the [org documentation standard](https://github.com/ArtisanPack-UI/.github/blob/main/DOCS_STANDARD.md) ([#40](https://github.com/ArtisanPack-UI/apple-oauth/issues/40)). `api-reference/` is now `reference/` and the testing guide is `advanced/testing.md`, each with `redirect_from` for the old slugs. New Usage, Advanced and Troubleshooting pages; the home page follows the home template; contributor notes moved from `docs/contributing.md` into `CONTRIBUTING.md`. A docs-lint workflow checks `docs/` on every pull request.
- The session-cookie guidance said `SESSION_SAME_SITE=lax` works for the direct-mode callback. Browsers drop `lax` cookies on Apple's cross-site `form_post`, so direct mode needs `SESSION_SAME_SITE=none` with `SESSION_SECURE_COOKIE=true`. Broker mode's `GET` callback works with `lax`. The FAQ also no longer claims Apple sends the `email` claim only on the first authorization; only the `user` object (the name) is one-shot.

## [1.2.0] - 2026-10-03

### Security
- `BrokerClient::isTrustedRenewUrl()` (and `OAuthManager::isTrustedRenewUrl()`, which wraps it) now rejects license `renew_url` values that PHP's `parse_url()` and browsers parse differently ([#25](https://github.com/ArtisanPack-UI/apple-oauth/issues/25)). URLs containing backslashes, whitespace or control characters, URLs `parse_url()` can't parse, and URLs with userinfo are refused before the scheme and broker-host checks. Previously, for an HTTPS broker at `workshop.test`, a forged `https://evil.test\@workshop.test/renew` was trusted because PHP read its host as `workshop.test`, while a browser sends it to `evil.test`. Only affects broker mode.

### Documentation
- The [`BrokerClient`](docs/reference/broker-client.md) and [`OAuthManager`](docs/reference/oauth-manager.md) API references and [Broker Mode](docs/broker-mode.md) list the full set of `renew_url` trust rules.

## [1.1.0] - 2026-10-02

### Added
- **Stateless relay primitives** for OAuth brokers ([#22](https://github.com/ArtisanPack-UI/apple-oauth/issues/22)). `AppleOAuth::client( ?AppleCredentials )` returns an `AppleClient` built from runtime credentials (Services ID, Team ID, Key ID, inline `.p8` PEM, redirect URI) or the configured driver, and never touches the session or database. `authorizationUrl()` takes the caller's `state`, optional `nonce`, scopes and extra parameters, and keeps `response_mode=form_post`. `exchangeCode()` takes the expected nonce (or none) and the raw `user` form field, validates the id_token claims, and returns a `TokenResponse`. `refresh()` takes a raw refresh-token string and hands the same token back, with no `AppleConnection` required. `AppleClient::verifyState()` checks the caller's state.
- `ClientSecretGenerator::generateFor()` / `forgetFor()` mint and cache the ES256 `client_secret` for runtime `AppleCredentials`.
- `TokenResponse` gains `expiresIn`, `scopes`, `withUserId()`, `fromApple()`, `fromBroker()` and `toArray()` (the broker's wire shape). `AppleUserProfile` gains `displayName` and `fullName()`.
- **Broker client mode** (`APPLE_OAUTH_MODE=broker`). Connect, callback and refresh run through an OAuth broker using only `apple-oauth.broker.url`, `site_id`, `site_secret` and `return_url`, so the site holds no Apple client secret or `.p8` key. Signed `/authorize` links, one-time code exchange at `/token` (the id_token `sub` becomes the stable user ID), and refreshes at `/refresh`. Broker credentials can come from the `ap.apple-oauth.broker.credentials` filter. `AppleOAuth::broker()` and `AppleOAuth::usesBroker()` expose the client and mode. The broker URL must be HTTPS (plain HTTP only for `localhost`, `*.localhost`, `*.test` and loopback hosts).
- `LicenseExpiredException` (extends `TokenRefreshException`) for the broker's `402 license_expired` refresh response, carrying `getRenewUrl()`. The connection stays connected, unlike a revoked grant. `OAuthManager::isTrustedRenewUrl()` checks a `renew_url` from the broker's return before it is shown.
- `OAuthException` and `TokenRefreshException` expose the OAuth error code via `getError()`.

### Changed
- `OAuthManager::handleCallback()` and `TokenManager::refresh()` are now thin wrappers over the stateless primitives. Behavior in the default `direct` mode is unchanged.
- `TokenResponse::$userId` and `TokenResponse::$profile` are now nullable, for stateless responses and for refreshes without an id_token. Session-flow callbacks always set both. `TokenManager::store()` throws when `userId` is null.
- The `client_secret` cache key now includes a SHA-256 fingerprint of the private key, so a corrected or rotated key under the same Key ID never reuses a JWT signed with the old key. Existing cached JWTs are re-minted once after upgrading.
- `TokenManager::store()` and `TokenManager::refresh()` now persist granted `scopes` when the response reports them (broker responses do; Apple's token endpoint does not).

### Documentation
- New pages: [Broker Mode](docs/broker-mode.md), [Stateless Client](docs/stateless-client.md), and API references for [`AppleClient`](docs/reference/apple-client.md) and [`BrokerClient`](docs/reference/broker-client.md).
- Updated the configuration, environment-variable, OAuth, callback, token, exception, client-secret, connection-model, testing, and FAQ docs plus the README for broker mode, the stateless primitives, `getError()` / `LicenseExpiredException`, and the new `TokenResponse` / `AppleUserProfile` members.

## [1.0.0] - 2026-09-18

### Added
- Sign in with Apple OAuth2 authorization-code flow, including `id_token` claim validation and enforced HTTPS on the token endpoint.
- Apple `client_secret` minted as an ES256 JWT with rotation support and cached generation.
- Encrypted token storage with automatic refresh when access tokens expire.
- Scope registry with the `ap.apple-oauth.scopes` filter hook so packages can contribute and reorder requested scopes.
- Configuration repository with config-file and database drivers for storing Services ID, Team ID, Key ID, and `.p8` private key material; database driver writes are atomic to close concurrent-write races.
- Optional CMS Settings bridge that lets the database driver read/write credentials through the `artisanpack-ui/cms-framework` settings surface.
- `TokenProvider` seam and `AppleOAuthManager::request()` consumer API for making authenticated calls to Apple services on behalf of a stored connection.
- `AppleOAuth` facade and helper functions covering the public surface.
- Comprehensive Pest test suite covering the OAuth callback, token refresh, and client-secret cache paths.

### Documentation
- README rewrite covering the OAuth flow, credential drivers, client-secret JWT, scope registry, and consumer API.
- Full `docs/` tree: getting started, installation, OAuth, drivers, tokens, scopes, client secret, connection model, API reference, testing, contributing, and FAQ.
- Apple Developer setup walkthrough (Services ID, `.p8` key, Team ID, Key ID, return URLs).
