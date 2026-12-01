---
title: Disconnect
menu_order: 30
---

# Disconnect

Disconnect a user's Apple connection so later requests for its access token fail loudly instead of silently succeeding.

## No built-in route

There's no `POST /apple/disconnect` route in the package. Sign in with Apple doesn't need one — the flow is simpler than Google's (no incremental consent, no per-service scope UX), so how you surface "disconnect from Apple" is app-specific UX.

Wire your own:

```php
use ArtisanPackUI\AppleOAuth\Models\AppleConnection;
use Illuminate\Http\Request;

Route::post( '/apple/disconnect', function ( Request $request ) {
    $connection = AppleConnection::firstWhere( 'user_id', $request->user()->id );

    if ( $connection ) {
        $connection->markDisconnected( 'Disconnected by user.' );
    }

    return redirect( '/account' )->with( 'status', 'apple.disconnected' );
} )->middleware( 'auth' )->name( 'apple.disconnect' );
```

## `markDisconnected()` behavior

`AppleConnection::markDisconnected( ?string $reason = null )`:

- Sets `status = 'disconnected'` (`AppleConnection::STATUS_DISCONNECTED`).
- Sets `disconnect_reason = $reason` (or `null`).
- Saves the model.

The tokens are **left on the row**. This is deliberate — an admin can inspect the last-known state after a disconnect, and reconnecting doesn't need to re-fetch identity from Apple if the id_token's `sub` is unchanged.

## Effect on token requests

Once disconnected, [`AppleOAuthManager::request()`](../reference/apple-oauth-manager.md) throws `TokenRefreshException("Apple connection is disconnected.")` immediately, without hitting Apple. Same for [`TokenManager::getValidAccessToken()`](../tokens.md) and any code that resolves through [`TokenProvider::accessTokenFor()`](../reference/token-provider.md).

Code that asks for the token should catch this and prompt the user to reconnect:

```php
use ArtisanPackUI\AppleOAuth\Exceptions\TokenRefreshException;

try {
    $token = $apple->accessTokenFor( $connection );
} catch ( TokenRefreshException $e ) {
    return redirect()->route( 'settings.integrations' )
        ->with( 'error', __( 'Please reconnect Apple.' ) );
}
```

## Reconnect flow

Point the user back at your `/apple/connect` route. When they authorize again:

- [`OAuthManager::handleCallback()`](callback.md) returns a fresh `TokenResponse`.
- [`TokenManager::store()`](../tokens.md) uses `AppleConnection::firstOrNew( [ 'user_id' => ... ] )`, so the existing row is updated in place — same `id`, same relationships.
- `status` flips back to `'connected'`, `disconnect_reason` is cleared, and fresh tokens are stored.

The one-shot `user` payload will not be included on the reconnect (Apple only ever emits it on the first authorization for a Services ID + user pair). `TokenManager::store()` preserves the existing `email` and `apple_user_id` when the incoming profile is partial.

## Automatic disconnection on `invalid_grant`

The package auto-disconnects when Apple rejects a refresh with `error=invalid_grant`. [`TokenManager::refresh()`](../tokens.md) calls `markDisconnected( 'Refresh token revoked or expired.' )` on that specific error before throwing `TokenRefreshException`. Details: [Tokens](../tokens.md).

## Local-only revocation

Neither `markDisconnected()` nor the auto-disconnect path calls Apple's revoke endpoint. The refresh token stays valid on Apple's side until:

- The user manually revokes the Sign in with Apple grant at [appleid.apple.com](https://appleid.apple.com/) under "Sign in with Apple".
- Your app hits Apple's revoke endpoint.

If you need remote revocation, POST to `https://appleid.apple.com/auth/revoke` before calling `markDisconnected()`. This only works in direct mode: in [broker mode](../broker-mode.md) the site holds no Apple client ID or signing key, so the user removes your app from their Apple ID's Sign in with Apple settings instead.

Resolve `client_id` through the **same active credential driver** the signer uses — reading it from `config( 'apple-oauth.client_id' )` alone will send Apple an empty or stale value when `apple-oauth.driver` is `database` or `cms`, and Apple will reject the pair as `invalid_client` because the JWT's `sub` claim won't match:

```php
use ArtisanPackUI\AppleOAuth\Contracts\ConfigurationRepository;
use ArtisanPackUI\AppleOAuth\Facades\AppleOAuth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

$credentials  = app( ConfigurationRepository::class );
$clientId     = $credentials->getClientId();
$clientSecret = $credentials->getClientSecret() ?: AppleOAuth::clientSecret()->generate();

$response = Http::asForm()->post( 'https://appleid.apple.com/auth/revoke', [
    'client_id'       => $clientId,
    'client_secret'   => $clientSecret,
    'token'           => $connection->refresh_token,
    'token_type_hint' => 'refresh_token',
] );

if ( $response->failed() ) {
    Log::warning( 'Apple token revocation failed.', [ 'status' => $response->status() ] );
}

$connection->markDisconnected(
    $response->successful() ? 'Revoked at Apple.' : 'Disconnected locally; Apple revocation failed.',
);
```

The user asked to disconnect, so the local connection is marked disconnected either way, and the reason records whether Apple accepted the revocation. Retry a failed revocation later, or point the user at their Apple ID settings. Apple can also return 200 for a token it didn't match.
