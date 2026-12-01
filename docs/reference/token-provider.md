---
title: TokenProvider
menu_order: 90
redirect_from: api-reference/token-provider
---

# TokenProvider

`ArtisanPackUI\AppleOAuth\Contracts\TokenProvider` hands out a connection's current access token. Resolve it from the container in code that needs the access token itself.

> **Note:** A Sign in with Apple access token only works against Apple's own `/auth/*` endpoints, such as revocation. It can't call iCloud Calendar, Contacts or Mail. See [What this package can't do](../home.md#what-this-package-cant-do).

Binding the contract — rather than referencing [`AppleOAuth`](apple-oauth.md) or [`TokenManager`](token-manager.md) directly — lets consumers depend on a small surface here, and lets tests swap in a fake provider without booting the OAuth machinery.

## Interface

```php
interface TokenProvider
{
    public function accessTokenFor( AppleConnection $connection ): string;
}
```

That's the whole surface. One method, one return value.

## `accessTokenFor()`

Return a currently-valid OAuth access token for the connection.

The implementation must refresh transparently when the stored access token has expired; a returned token is safe to send to Apple's `/auth/revoke` endpoint immediately.

Throws `ArtisanPackUI\AppleOAuth\Exceptions\TokenRefreshException` when the connection is disconnected or the grant cannot be refreshed.

## Default binding

The service provider binds `TokenProvider::class` to `OAuthTokenProvider` as a singleton:

```php
$this->app->singleton( TokenProvider::class, function ( $app ) {
    return new OAuthTokenProvider( $app->make( TokenManager::class ) );
} );
```

`OAuthTokenProvider` is a two-line class:

```php
class OAuthTokenProvider implements TokenProvider
{
    public function __construct( protected TokenManager $tokens ) {}

    public function accessTokenFor( AppleConnection $connection ): string
    {
        return $this->tokens->getValidAccessToken( $connection );
    }
}
```

## Using it in your code

Type-hint the contract:

```php
use ArtisanPackUI\AppleOAuth\Contracts\ConfigurationRepository;
use ArtisanPackUI\AppleOAuth\Contracts\TokenProvider;
use ArtisanPackUI\AppleOAuth\Facades\AppleOAuth;
use ArtisanPackUI\AppleOAuth\Models\AppleConnection;
use Illuminate\Support\Facades\Http;

class RevokeAppleAccessToken
{
    public function __construct(
        protected TokenProvider $apple,
        protected ConfigurationRepository $credentials,
    ) {}

    public function __invoke( AppleConnection $connection ): void
    {
        Http::asForm()->post( 'https://appleid.apple.com/auth/revoke', [
            'client_id'       => $this->credentials->getClientId(),
            'client_secret'   => $this->credentials->getClientSecret() ?: AppleOAuth::clientSecret()->generate(),
            'token'           => $this->apple->accessTokenFor( $connection ),
            'token_type_hint' => 'access_token',
        ] )->throw();
    }
}
```

`throw()` raises a `RequestException` when Apple rejects the request. The example works in direct mode only: in [broker mode](../broker-mode.md) the site holds no Apple client ID or signing key. To disconnect a user at Apple, see [OAuth → Disconnect](../oauth/disconnect.md#local-only-revocation), which revokes the refresh token.

## Rebinding for tests

```php
$this->app->instance( TokenProvider::class, new class implements TokenProvider {
    public function accessTokenFor( AppleConnection $connection ): string
    {
        return 'test-access-token';
    }
} );
```

The fake never touches HTTP, the credential driver, or the client-secret generator, so tests can focus on your own code. More testing patterns: [Testing](../advanced/testing.md).

## When to use `TokenProvider` vs. `AppleOAuthManager`

- **`TokenProvider`** — when you only need the token string. Cleanest for testing.
- **[`AppleOAuthManager`](apple-oauth-manager.md)** — when you want a Laravel `PendingRequest` with the token pre-applied as a bearer header. Apple's own endpoints don't take bearer tokens, so this only helps with endpoints of your own; both dependencies (`TokenProvider` + `HttpFactory`) are swappable at the container level.
