---
title: AppleOAuthManager
menu_order: 20
redirect_from: api-reference/apple-oauth-manager
---

# AppleOAuthManager

`ArtisanPackUI\AppleOAuth\AppleOAuthManager` hands out a connection's current access token, refreshing it first when it has expired. It asks a [`TokenProvider`](token-provider.md) for the token and can put it on a Laravel `PendingRequest` for you.

> **Note:** A Sign in with Apple access token only works against Apple's own `/auth/*` endpoints, such as revocation. It can't call iCloud Calendar, Contacts or Mail, which only accept an Apple ID with an app-specific password. See [What this package can't do](../home.md#what-this-package-cant-do).

## Constructor

```php
public function __construct(
    protected TokenProvider $tokens,
    protected HttpFactory $http,
)
```

Bound as a singleton by the service provider. The `TokenProvider` binding defaults to `OAuthTokenProvider` (which delegates to [`TokenManager::getValidAccessToken()`](token-manager.md)).

## Methods

### `request( AppleConnection $connection ): PendingRequest`

Build a Laravel HTTP client pre-authorized with the connection's current access token.

```php
use ArtisanPackUI\AppleOAuth\Facades\AppleOAuth;

$request = AppleOAuth::manager()->request( $connection );
```

The request carries the token as an `Authorization: Bearer` header. Apple's public endpoints don't take bearer tokens, so this is mainly useful for an endpoint of your own, such as an OAuth broker, that accepts the token that way. Revocation takes the token in the form body instead. See the [example](#example-revoke-a-grant-with-apple) below.

The token is resolved through `TokenProvider::accessTokenFor()`, which refreshes transparently when the stored token has expired, so the returned request always carries a token safe to use immediately.

**Throws** `ArtisanPackUI\AppleOAuth\Exceptions\TokenRefreshException` when the connection cannot yield a usable access token (disconnected, missing refresh token, refresh failure). The exception propagates out of `request()` rather than the eventual HTTP call, giving callers a single point to catch a dead OAuth grant.

### `tokens(): TokenProvider`

Access the underlying token provider directly — handed out for consumers that need only the token string:

```php
$token = AppleOAuth::manager()->tokens()->accessTokenFor( $connection );
```

Use it when you need the access token itself, for example to revoke only the access token at Apple with `token_type_hint=access_token`.

## When to type-hint what

Type-hint | Use for
--- | ---
[`TokenProvider`](token-provider.md) (contract) | Code that needs a current access token. Tests can rebind it to a fake without booting the OAuth machinery.
[`AppleOAuthManager`](apple-oauth-manager.md) (concrete) | When you want the token and a pre-configured `PendingRequest` together. Slightly less test-friendly, since you also swap the HTTP factory.
[`TokenManager`](token-manager.md) (concrete) | Code that persists callbacks (`store()`) or forces refreshes (`refresh()`).

## Example: revoke a grant with Apple

Apple's `/auth/revoke` endpoint takes the token in the form body, together with your client ID and a client secret. Revoke the refresh token to end the whole grant. This works in direct mode only:

```php
use ArtisanPackUI\AppleOAuth\Contracts\ConfigurationRepository;
use ArtisanPackUI\AppleOAuth\Facades\AppleOAuth;
use Illuminate\Support\Facades\Http;

$credentials = app( ConfigurationRepository::class );

Http::asForm()->post( 'https://appleid.apple.com/auth/revoke', [
    'client_id'       => $credentials->getClientId(),
    'client_secret'   => $credentials->getClientSecret() ?: AppleOAuth::clientSecret()->generate(),
    'token'           => $connection->refresh_token,
    'token_type_hint' => 'refresh_token',
] )->throw();

$connection->markDisconnected( 'Revoked at Apple.' );
```

`throw()` raises a `RequestException` when Apple rejects the request, so the connection stays connected and you can retry. In broker mode the site holds no Apple client ID or signing key, so it can't call `/auth/revoke`; the user removes your app from their Apple ID settings instead. See [OAuth → Disconnect](../oauth/disconnect.md#local-only-revocation).
