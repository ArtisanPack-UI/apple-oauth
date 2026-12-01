---
title: Overview
menu_order: 0
---

# Overview

**ArtisanPack UI Apple OAuth** adds Sign in with Apple to a Laravel app. It links a user's Apple ID to their account in your app and gives you Apple's verified identity for that user: a stable Apple user ID and their email address (or private relay address). On the first authorization Apple also sends the name the user chose to share, which your app stores itself.

Sign in with Apple is an identity provider. Its only scopes are `name` and `email`, and the access token it issues can't call iCloud services. See [What this package can't do](#what-this-package-cant-do).

## Features

- **The authorization-code flow.** Builds the consent URL, verifies the returned `state`, `nonce` and `id_token` claims, exchanges the code for tokens and captures the one-shot `user` payload Apple only sends on the first authorization. See [OAuth Flow](oauth.md).
- **ES256 client-secret signing.** Apple requires the OAuth `client_secret` to be a short-lived JWT signed with your P-256 `.p8` key. The package mints, caches and rotates it. See [Client-Secret JWT](client-secret.md).
- **Encrypted connection storage** on a per-user `apple_connections` row, with transparent refresh and automatic disconnection when Apple reports the grant revoked. See [Tokens](tokens.md).
- **Broker mode** (since 1.1.0). Connect, callback and refresh can run through an ArtisanPack UI OAuth broker, so a site holds no Apple client secret or `.p8` key. See [Broker Mode](broker-mode.md).
- **Stateless relay primitives** (since 1.1.0). [`AppleClient`](stateless-client.md) runs the Apple leg from runtime credentials without the session or database, which is what an OAuth broker is built on.
- **Credential drivers** ([config, database or CMS](drivers.md)), so credentials live wherever a project already stores its secrets.

## What this package can't do

- **It can't reach iCloud Calendar, Contacts or Mail.** Apple has no OAuth API for them. iCloud CalDAV, CardDAV and IMAP/SMTP only accept the user's Apple ID with an app-specific password over Basic auth, and they reject a Sign in with Apple bearer token with `401`. Calendar sync is planned for a separate `artisanpack-ui/apple` package (a credential vault plus CalDAV principal discovery), specced in [ArtisanPack-UI/bookings#44](https://github.com/ArtisanPack-UI/bookings/issues/44).
- **The access token only works against Apple's own `/auth/*` endpoints**, such as [revoking the grant](oauth/disconnect.md#local-only-revocation). Refreshing it also tells you whether the user still has your app linked to their Apple ID. See [Usage](usage.md#check-that-the-apple-link-is-still-active).
- **It doesn't ship routes or UI.** Apple requires `response_mode=form_post` to release the one-shot `user` payload, so the callback is a `POST` route your app owns. See [OAuth → Callback](oauth/callback.md).
- **It doesn't revoke the grant on disconnect.** Disconnecting marks the local connection disconnected. See [OAuth → Disconnect](oauth/disconnect.md) to revoke with Apple as well.

## Requirements

- PHP 8.2 or newer with the `openssl` extension
- Laravel 10, 11, 12 or 13
- A paid Apple Developer Program membership with a Services ID and a Sign in with Apple key, unless you use [broker mode](broker-mode.md)
- An HTTPS return URL

Full details: [Requirements](installation/requirements.md).

## Quick install

```bash
composer require artisanpack-ui/apple-oauth
php artisan migrate
```

## Next steps

- [Getting started](getting-started.md): link an Apple ID to a user in a few minutes.
- [Usage](usage.md): read the verified identity, check the link and disconnect.
- [Installation](installation.md): Apple Developer setup, configuration and environment variables.
- [Reference](reference.md): every public class, configuration key and hook.
