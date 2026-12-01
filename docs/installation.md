---
title: Installation
menu_order: 20
---

# Installation

## Install via Composer

```bash
composer require artisanpack-ui/apple-oauth
```

The package auto-registers via Laravel's package discovery:

- **Service provider**: `ArtisanPackUI\AppleOAuth\AppleOAuthServiceProvider`
- **Facade alias**: `AppleOAuth` (`ArtisanPackUI\AppleOAuth\Facades\AppleOAuth`)

No manual changes to `config/app.php` are required in a standard Laravel app.

## Run migrations

The service provider loads its migrations automatically via `$this->loadMigrationsFrom()`, so a plain `php artisan migrate` picks them up:

```bash
php artisan migrate
```

This creates two tables:

- `apple_connections` — the per-user connection row (encrypted access + refresh + id tokens, `apple_user_id`, email, granted scopes, expiry, status). Used by every driver — tokens always live in the database.
- `apple_configurations` — used only by the [`database` credential driver](drivers/database.md) to store OAuth client credentials. Unused by the `config` and `cms` drivers.

See [Connection Model](connection-model.md) for a full column reference.

Publish the migrations only if you need to edit them:

```bash
php artisan vendor:publish --tag=apple-oauth-migrations
```

## Publish the config (optional)

```bash
php artisan vendor:publish --tag=apple-oauth-config
```

Publishes `config/apple-oauth.php`. Override the credential driver, endpoints, client-secret JWT lifetime, or the user model here. Full reference: [Configuration](installation/configuration.md).

## Translations (optional)

Every message the package shows (mostly exception and error messages) goes through Laravel's `__()` helper, and the package ships its strings in `lang/en.json` plus translations in Spanish (`es`), French (`fr`), German (`de`), Brazilian Portuguese (`pt_BR`), Japanese (`ja`), Simplified Chinese (`zh_CN`), Italian (`it`), and Arabic (`ar`). To change a string, add it to your app's `lang/{locale}.json`, or publish the package catalogues and edit them:

```bash
php artisan vendor:publish --tag=apple-oauth-lang
```

Publishes the catalogues to `lang/vendor/apple-oauth/`, where they override the package's own. Strings in your app's `lang/{locale}.json` take priority over both.

## Apple Developer setup

Before a user can connect, you need four values from Apple Developer: a **Services ID** (the OAuth `client_id`), a **Team ID**, a **Key ID**, and a `.p8` **private key** file.

The full walkthrough lives on its own page: [Apple Developer Setup](installation/apple-developer-setup.md).

## Store your credentials

Choose a driver by setting `APPLE_OAUTH_DRIVER` (default `config`):

```env
APPLE_OAUTH_DRIVER=config
APPLE_OAUTH_CLIENT_ID=com.acme.app.web
APPLE_OAUTH_TEAM_ID=ABCDE12345
APPLE_OAUTH_KEY_ID=XXXXXXXXXX
APPLE_OAUTH_PRIVATE_KEY=/Users/you/.config/artisanpack/AuthKey_XXXXXXXXXX.p8
APPLE_OAUTH_REDIRECT_URI=https://acme.example.com/apple/callback
```

Or switch to a writable driver — see [Credential Drivers](drivers.md).

## Mount your OAuth routes

The package does **not** ship web routes. Apple gates the one-shot `user` payload on `response_mode=form_post`, which means the callback is a `POST` — your app owns it so you can attach auth middleware, layouts, and post-connect redirects however you like. See [Getting Started → Mount a connect route](getting-started.md#5-mount-a-connect-route) and [OAuth → Callback](oauth/callback.md) for the wiring.

## Verify the install

```bash
php artisan tinker
```

```php
app( 'apple-oauth' )->oauth()->authorizationUrl( 1 );
// URL string starting with https://appleid.apple.com/auth/authorize?...
```

A returned URL means every binding is wired and the credential driver reports `isConfigured() === true`. If credentials are missing, `authorizationUrl()` throws `OAuthException("Apple OAuth credentials are not configured.")` — see [`isConfigured()`](reference/configuration-repository.md#isconfigured-bool) for exactly what each driver considers "configured".

## Deeper topics

- [Requirements](installation/requirements.md) — PHP, Laravel, and peer-package versions in full detail.
- [Apple Developer Setup](installation/apple-developer-setup.md) — Team ID, App ID, Services ID, `.p8` key, return URLs, env wiring.
- [Environment Variables](installation/environment-variables.md) — every env var the package reads.
- [Configuration](installation/configuration.md) — full `config/apple-oauth.php` reference.

---
Continue to [Credential Drivers](drivers.md) →
