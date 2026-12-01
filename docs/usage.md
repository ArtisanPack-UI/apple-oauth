---
title: Usage
menu_order: 30
---

# Usage

Everyday tasks once the [connect and callback routes](getting-started.md) are in place. Each section links to the page with the full details.

## Link an Apple ID to a signed-in user

Send an authenticated user to your connect route. The package builds Apple's consent URL and remembers which user started the flow:

```php
use ArtisanPackUI\AppleOAuth\Facades\AppleOAuth;
use Illuminate\Http\Request;

Route::get( '/apple/connect', function ( Request $request ) {
    return redirect( AppleOAuth::oauth()->authorizationUrl( $request->user()->id ) );
} )->middleware( 'auth' )->name( 'apple.connect' );
```

Your callback route verifies Apple's response and stores the connection:

```php
$response   = AppleOAuth::oauth()->handleCallback(
    code:          (string) $request->input( 'code' ),
    returnedState: (string) $request->input( 'state' ),
    userPayload:   $request->input( 'user' ),
);
$connection = AppleOAuth::tokens()->store( $response );
```

Running the flow again for the same user updates their existing row. Details: [OAuth Flow](oauth.md).

## Read the verified identity

The stored [`AppleConnection`](connection-model.md) holds what Apple verified about the user:

```php
use ArtisanPackUI\AppleOAuth\Models\AppleConnection;

$connection = AppleConnection::firstWhere( 'user_id', $user->id );

$connection->apple_user_id; // Apple's stable ID for this user under your Services ID
$connection->email;         // Their email, or a private relay address
```

`apple_user_id` (the id_token's `sub` claim) never changes for a user under one Services ID, so use it rather than `email` to recognize a returning user. The user can hide their real address behind an `@privaterelay.appleid.com` relay address, which still delivers mail to them.

Apple sends the user's name only once, on the first authorization, and the `apple_connections` table has no name columns. It's what the user chose to share, not a verified claim, and they can edit it on Apple's consent screen. Save it in your callback, on the user who started the flow, because Apple never sends it again:

```php
use App\Models\User;

if ( $response->profile->hasName() ) {
    User::findOrFail( $response->userId )
        ->forceFill( [ 'name' => $response->profile->fullName() ] )
        ->save();
}
```

Details: [OAuth → Callback](oauth/callback.md#the-one-shot-user-payload).

> **Note:** The callback checks the id_token's issuer, audience, expiry, nonce and `sub`, but not its signature, because the token comes straight from Apple's token endpoint over TLS. See the [FAQ](faq.md#why-doesnt-the-callback-verify-the-id_token-signature) before you build a login on top of it.

## Check that the Apple link is still active

A user can stop using Sign in with Apple with your app at any time from their Apple ID settings. Apple then refuses to refresh the grant, so a forced refresh tells you whether the link is still active:

```php
use ArtisanPackUI\AppleOAuth\Exceptions\LicenseExpiredException;
use ArtisanPackUI\AppleOAuth\Exceptions\TokenRefreshException;
use ArtisanPackUI\AppleOAuth\Facades\AppleOAuth;

try {
    AppleOAuth::tokens()->refresh( $connection );
} catch ( LicenseExpiredException $e ) {
    // Broker mode only: the broker refused because the site license lapsed.
    // The link's state is unknown; the connection stays connected.
} catch ( TokenRefreshException $e ) {
    if ( ! $connection->fresh()->isConnected() ) {
        // Apple rejected the grant, so the connection is now disconnected.
    } else {
        // A transient or configuration failure: the link's state is unknown.
        // Log it and try again on the next run.
    }
}
```

When Apple answers `invalid_grant`, the package marks the connection disconnected with the reason `Refresh token revoked or expired.` Apple allows validating a refresh token at most once a day, so run this from a daily scheduled job rather than on every request. Details: [Tokens](tokens.md).

## Disconnect a user

There's no built-in disconnect route. Mark the connection disconnected from your own route:

```php
$connection->markDisconnected( 'Disconnected by user.' );
```

This only changes your database. In direct mode you can end the grant on Apple's side too by posting the refresh token to Apple's `/auth/revoke` endpoint first. Broker-mode sites hold no Apple credentials, so the user removes your app from their Apple ID settings instead. Details and a full example: [OAuth → Disconnect](oauth/disconnect.md).

## Run without your own Apple Developer account

Set `APPLE_OAUTH_MODE=broker` and the same connect, callback and refresh calls go through an ArtisanPack UI OAuth broker that holds the Apple credentials. See [Broker Mode](broker-mode.md).
