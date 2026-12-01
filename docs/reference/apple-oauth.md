---
title: AppleOAuth
menu_order: 10
redirect_from: api-reference/apple-oauth
---

# AppleOAuth

`ArtisanPackUI\AppleOAuth\AppleOAuth` is the aggregator class the facade points at. It holds references to the manager singletons and exposes them via accessor methods.

## Constructor

```php
public function __construct(
    protected OAuthManager $oauth,
    protected ClientSecretGenerator $clientSecret,
    protected TokenManager $tokens,
    protected ScopeRegistry $scopes,
    protected AppleOAuthManager $manager,
    protected ?HttpFactory $http = null,
)
```

Instantiated once by the service provider; you don't build these directly.

## Methods

### `oauth(): OAuthManager`

The OAuth authorization-code flow manager. See [`OAuthManager`](oauth-manager.md).

```php
$url = AppleOAuth::oauth()->authorizationUrl( $userId );

$response = AppleOAuth::oauth()->handleCallback( $code, $state, $userPayload );
```

### `manager(): AppleOAuthManager`

Hands out a connection's current access token, refreshing it first when needed. See [`AppleOAuthManager`](apple-oauth-manager.md).

```php
$token = AppleOAuth::manager()->tokens()->accessTokenFor( $connection );
```

### `clientSecret(): ClientSecretGenerator`

The ES256 `client_secret` JWT signer. See [`ClientSecretGenerator`](client-secret-generator.md).

```php
$jwt = AppleOAuth::clientSecret()->generate();
AppleOAuth::clientSecret()->forget();
```

### `tokens(): TokenManager`

The token persistence + refresh manager. See [`TokenManager`](token-manager.md).

```php
$connection = AppleOAuth::tokens()->store( $response );
$token      = AppleOAuth::tokens()->getValidAccessToken( $connection );
```

### `scopes(): ScopeRegistry`

The scope registry. See [`ScopeRegistry`](scope-registry.md).

```php
// Apple only exposes `name` + `email` today. `register()` is a
// forward-compatible seam — registering a scope Apple doesn't recognize
// will break the authorization request. See the Scopes page for details.
// AppleOAuth::scopes()->register( '<future-apple-scope>' );
AppleOAuth::scopes()->all();
```

### `client( ?AppleCredentials $credentials = null ): AppleClient`

*Since 1.1.0.* Returns a stateless Sign in with Apple client. With no arguments, it uses the configured credential driver. Pass [`AppleCredentials`](apple-client.md#applecredentials) to relay for another app, as an OAuth broker does. The client never touches the session or the database. See [`AppleClient`](apple-client.md) and [Stateless Client](../stateless-client.md).

```php
$url    = AppleOAuth::client()->authorizationUrl( $state, [ 'name', 'email' ], $nonce );
$tokens = AppleOAuth::client( $credentials )->refresh( $refreshToken );
```

### `broker( ?BrokerCredentials $credentials = null ): BrokerClient`

*Since 1.1.0.* Returns a client for the OAuth broker. Pass [`BrokerCredentials`](broker-client.md#brokercredentials) explicitly, or omit them to build from `apple-oauth.broker.*` and the `ap.apple-oauth.broker.credentials` filter. Throws `OAuthException` when no credentials are passed and none are configured. See [`BrokerClient`](broker-client.md) and [Broker Mode](../broker-mode.md).

### `usesBroker(): bool`

*Since 1.1.0.* Returns whether `apple-oauth.mode` is `broker`.

```php
if ( AppleOAuth::usesBroker() ) {
    // The callback arrives as a GET from the broker, not a form_post from Apple.
}
```

## The facade

`ArtisanPackUI\AppleOAuth\Facades\AppleOAuth` extends `Illuminate\Support\Facades\Facade` and returns `'apple-oauth'` from `getFacadeAccessor()`. That resolves to a singleton binding of `AppleOAuth`. Every facade call goes through this instance.

The service provider registers a class alias so you can use the short form:

```php
use AppleOAuth;

AppleOAuth::oauth()->authorizationUrl( $userId );
```

Or the fully-qualified `\ArtisanPackUI\AppleOAuth\Facades\AppleOAuth`.

## The helper

```php
function apple_oauth(): AppleOAuth
{
    return app( 'apple-oauth' );
}
```

Same singleton as the facade. Use whichever style your codebase prefers.

## No `config()` accessor

Unlike the sibling Google package, there is no `AppleOAuth::config()` facade accessor. Resolve the credential driver directly:

```php
use ArtisanPackUI\AppleOAuth\Contracts\ConfigurationRepository;

$driver = app( ConfigurationRepository::class );
$driver->save( [ /* ... */ ] );
```

See [Credential Drivers](../drivers.md) and [`ConfigurationRepository`](configuration-repository.md).
