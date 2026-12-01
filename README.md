# ArtisanPack UI — Apple OAuth

Sign in with Apple for Laravel. The package links a user's Apple ID to their account in your app and stores Apple's verified identity for them: a stable Apple user ID and their email (or private relay address). On the first authorization Apple also sends the name the user chose to share. It isn't a verified claim and the package doesn't store it, so your app saves it.

Sign in with Apple is an identity provider. Its only scopes are `name` and `email`, and its access token can't call iCloud services. See [What this package can't do](#what-this-package-cant-do).

- [What this package does](#what-this-package-does)
- [Installation](#installation)
- [Apple Developer setup](#apple-developer-setup)
- [Credential storage: config vs. database vs. CMS](#credential-storage)
- [Connecting a user](#connecting-a-user)
- [Handling the callback](#handling-the-callback)
- [Broker mode](#broker-mode)
- [Stateless client (for brokers)](#stateless-client-for-brokers)
- [Registering future scopes](#registering-future-scopes)
- [Using the access token](#using-the-access-token)
- [What this package can't do](#what-this-package-cant-do)
- [Client-secret JWT](#client-secret-jwt)
- [Configuration reference](#configuration-reference)
- [Contributing](#contributing)

## What this package does

`artisanpack-ui/apple-oauth` owns:

- The **OAuth2 authorization-code flow** — building the consent URL, verifying the returned `state` / `nonce` / `id_token` claims, exchanging the authorization code for tokens, and capturing the one-shot `user` payload Apple only releases on first authorization.
- **ES256 `client_secret` JWT signing.** Apple requires the OAuth `client_secret` to be a short-lived JWT signed with the developer's P-256 `.p8` key. The package mints, caches, and rotates one on demand.
- **Encrypted token storage** on a per-user `apple_connections` model, with transparent refresh against `/auth/token` and automatic disconnection on `invalid_grant`.
- **Broker mode** (since 1.1.0): connect, callback, and refresh can run through an ArtisanPack UI OAuth broker, so a site holds no Apple client secret or `.p8` key.
- **Stateless relay primitives** (since 1.1.0): an `AppleClient` that runs the Apple leg from runtime credentials without touching the session or database, for building brokers.
- **Credential storage drivers** (config, database, or CMS Settings) so credentials can live wherever a project already keeps its secrets.

Full documentation lives in [`docs/`](docs/home.md).

## Installation

Install via Composer:

```bash
composer require artisanpack-ui/apple-oauth
```

The service provider and `AppleOAuth` facade are auto-discovered.

Run migrations to create the `apple_connections` and `apple_configurations` tables:

```bash
php artisan migrate
```

The migrations register automatically; publish only when you need to edit them:

```bash
php artisan vendor:publish --tag=apple-oauth-migrations
```

Optionally publish the config file to override credential storage, endpoints, or the user model:

```bash
php artisan vendor:publish --tag=apple-oauth-config
```

User-facing messages are translatable, and the package ships Spanish, French, German, Brazilian Portuguese, Japanese, Simplified Chinese, Italian, and Arabic translations. Publish the JSON catalogues to `lang/vendor/apple-oauth/` to override them:

```bash
php artisan vendor:publish --tag=apple-oauth-lang
```

### Optional peer packages

| Package | What it enables |
|---|---|
| [`artisanpack-ui/cms-framework`](https://github.com/ArtisanPack-UI/cms-framework) | The `cms` credential driver — stores credentials via the CMS Settings module. |

The base package boots and works without it.

## Apple Developer setup

Sign in with Apple requires a few Apple Developer artifacts before the OAuth flow can run. You need an active membership in the [Apple Developer Program](https://developer.apple.com/programs/) — Sign in with Apple is not available to free accounts.

You will finish this walkthrough with four values that go into your credential store: a **Services ID** (the OAuth `client_id`), a **Team ID**, a **Key ID**, and the contents of a `.p8` **private key** file.

### 1. Find your Team ID

Open [Apple Developer → Membership](https://developer.apple.com/account/#!/membership). Copy the 10-character **Team ID** shown near the top — this becomes `APPLE_OAUTH_TEAM_ID`.

### 2. Enable Sign in with Apple on an App ID

Sign in with Apple keys are always scoped to an App ID first, and the Services ID you'll create in the next step will be associated with the same App ID.

1. Open [Certificates, Identifiers & Profiles → Identifiers](https://developer.apple.com/account/resources/identifiers/list).
2. Either select an existing **App ID** (type: App IDs) or click **+** to register a new one.
3. In the App ID's capabilities list, tick **Sign in with Apple** and save.

### 3. Create the Services ID (this becomes your `client_id`)

1. Still in **Identifiers**, filter the list to **Services IDs** and click **+**.
2. Choose **Services IDs**, click **Continue**, and give it:
    - **Description**: a human-readable name (e.g. "Acme App — Web Sign in").
    - **Identifier**: a reverse-DNS identifier (e.g. `com.acme.app.web`). This string is your `APPLE_OAUTH_CLIENT_ID`.
3. Continue and register.
4. Open the newly-created Services ID and:
    - Tick **Sign in with Apple** to enable the capability.
    - Click **Configure** next to it.
    - Under **Primary App ID**, select the App ID from step 2.
    - Under **Domains and Subdomains**, add the public HTTPS domain that will host the redirect URI (e.g. `acme.example.com`). Apple verifies each domain by fetching `https://{domain}/.well-known/apple-developer-domain-association.txt`, so the hostname must be publicly reachable and TLS-terminated — `localhost` and unreachable `.test` hostnames will fail verification.
    - Under **Return URLs**, add the absolute HTTPS callback URL your app will handle, e.g. `https://acme.example.com/apple/callback`. This is your `APPLE_OAUTH_REDIRECT_URI`.
    - Save.

> Apple will not accept an `http://` return URL — the redirect must be HTTPS. For local development, expose your site through an HTTPS tunnel (ngrok, Expose, cloudflared) and register the tunnel's hostname, or register a real dev subdomain that resolves publicly and TLS-terminates.

### 4. Create the Sign in with Apple key (`.p8`)

1. Open [Keys](https://developer.apple.com/account/resources/authkeys/list) and click **+**.
2. Give the key a name, tick **Sign in with Apple**, and click **Configure** next to it.
3. Under **Primary App ID**, choose the App ID from step 2.
4. Continue → Register → Download.
5. Apple emits an **AuthKey_XXXXXXXXXX.p8** file. Copy the **Key ID** (the `XXXXXXXXXX` portion) — this is `APPLE_OAUTH_KEY_ID`.

> **Apple only lets you download the `.p8` once.** Store it somewhere backed up. If you lose it you must revoke the key and generate a new one.

Move the `.p8` file somewhere your application can read but is otherwise protected:

```bash
mkdir -p ~/.config/artisanpack
mv ~/Downloads/AuthKey_XXXXXXXXXX.p8 ~/.config/artisanpack/AuthKey_XXXXXXXXXX.p8
chmod 600 ~/.config/artisanpack/AuthKey_XXXXXXXXXX.p8
```

> The path above assumes a development machine where PHP runs as your user. In production, place the `.p8` at a path readable by the web-server user (e.g. `/etc/artisanpack/AuthKey_XXXXXXXXXX.p8` owned by `www-data` / `_www`, mode 600) — or use the `database` / `cms` credential driver so the key material is stored encrypted in your app's data store instead.

### 5. Wire the four values into your app

Point the package at the values you just collected. The default `config` driver reads them from environment variables:

```env
APPLE_OAUTH_CLIENT_ID=com.acme.app.web
APPLE_OAUTH_TEAM_ID=ABCDE12345
APPLE_OAUTH_KEY_ID=XXXXXXXXXX
APPLE_OAUTH_PRIVATE_KEY=/Users/you/.config/artisanpack/AuthKey_XXXXXXXXXX.p8
APPLE_OAUTH_REDIRECT_URI=https://acme.example.com/apple/callback
```

`APPLE_OAUTH_PRIVATE_KEY` accepts either an absolute filesystem path to a `.p8` file (recommended) or an inline PEM string. Prefer the path form: `php artisan config:cache` freezes `env()` reads into `bootstrap/cache/config.php`, so an inline PEM would be persisted in cleartext inside the cache file. A path stores only the string; the key bytes stay wherever you point at.

## Credential storage

`artisanpack-ui/apple-oauth` supports three credential storage drivers. Choose one by setting `APPLE_OAUTH_DRIVER` (or `config('apple-oauth.driver')`). OAuth tokens are never stored here — they live on the `apple_connections` table keyed by user.

### `config` (default)

Reads credentials from `config/apple-oauth.php` / `.env`. Best for single-tenant apps where credentials belong in the deploy pipeline. The config driver is read-only; calling `save()` on it throws.

### `database`

Stores credentials in the `apple_configurations` table. `private_key` and `client_secret` are encrypted with Laravel's `Encrypter` (using `APP_KEY`) before they are written. The table is constrained to a single row via a `singleton` sentinel column, so `save()` performs an atomic upsert without a read-then-write race under concurrent writers.

```env
APPLE_OAUTH_DRIVER=database
```

```php
use ArtisanPackUI\AppleOAuth\Contracts\ConfigurationRepository;

app( ConfigurationRepository::class )->save( [
    'client_id'    => 'com.acme.app.web',
    'team_id'      => 'ABCDE12345',
    'key_id'       => 'XXXXXXXXXX',
    'private_key'  => file_get_contents( '/path/to/AuthKey_XXXXXXXXXX.p8' ),
    'redirect_uri' => 'https://acme.example.com/apple/callback',
] );
```

If you rotate `APP_KEY` without re-encrypting the stored key material, the driver treats the row as unconfigured.

### `cms` (optional, requires `artisanpack-ui/cms-framework`)

Delegates get/set to the CMS framework's Settings module so credentials live alongside every other site-level setting:

```env
APPLE_OAUTH_DRIVER=cms
```

The private key and client secret are encrypted at rest — the service provider registers sanitize callbacks with the CMS framework so both this driver's writes and any save through the Settings UI persist the same encrypted ciphertext. The `cms` driver **requires** `artisanpack-ui/cms-framework`: setting `APPLE_OAUTH_DRIVER=cms` without the framework installed raises a clear `RuntimeException` at first resolve directing you to install the framework or fall back to `config` / `database`.

### Local-testing override: a pre-minted `client_secret`

For local testing you can bypass the ES256 signer entirely by setting a pre-minted `client_secret` JWT string:

```env
APPLE_OAUTH_CLIENT_SECRET=eyJhbGciOi...
```

When set, `team_id`, `key_id`, and `private_key` are no longer required for the code exchange — the package sends the string you provided as the `client_secret` form field verbatim.

## Connecting a user

`artisanpack-ui/apple-oauth` does not ship the two web routes the flow needs — you own the connect and callback routes so you can attach them to whatever auth middleware and layout your app already uses. The package hands you the URL to redirect to and the class that redeems the code Apple returns.

Send the authenticated user to the authorization URL:

```php
use ArtisanPackUI\AppleOAuth\Facades\AppleOAuth;
use Illuminate\Http\Request;

Route::get( '/apple/connect', function ( Request $request ) {
    $url = AppleOAuth::oauth()->authorizationUrl( $request->user()->id );

    return redirect( $url );
} )->middleware( 'auth' )->name( 'apple.connect' );
```

`authorizationUrl()` stashes the anti-forgery `state`, the id_token `nonce`, and the app-side user id in the session, then returns Apple's consent URL with `response_mode=form_post` — Apple gates the one-shot `user` payload on that response mode, so it is not configurable.

## Handling the callback

Apple `form_post`s the response back to your `redirect_uri`. Because that is a real form submission from Apple's origin — not a request from your own site — you have to exempt the callback path from Laravel's CSRF middleware; the anti-forgery guarantee comes from the `state` parameter the package verifies against the session, not from Laravel's CSRF token.

**Laravel 11+** exempts paths in `bootstrap/app.php`:

```php
->withMiddleware( function ( Middleware $middleware ) {
    $middleware->validateCsrfTokens( except: [
        'apple/callback',
    ] );
} )
```

**Laravel 10** exempts paths on `App\Http\Middleware\VerifyCsrfToken` via its `$except` array.

The route itself:

```php
use ArtisanPackUI\AppleOAuth\Exceptions\OAuthException;
use ArtisanPackUI\AppleOAuth\Facades\AppleOAuth;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

Route::post( '/apple/callback', function ( Request $request ) {
    try {
        $response = AppleOAuth::oauth()->handleCallback(
            code:          $request->input( 'code', '' ),
            returnedState: $request->input( 'state', '' ),
            userPayload:   $request->input( 'user' ),
        );
    } catch ( OAuthException $e ) {
        // Log the specific reason for operators; do NOT surface $e->getMessage()
        // to the end user — messages carry interpolated diagnostics (Apple's
        // error codes, an unexpected id_token issuer, a filesystem path to the
        // .p8 file). Render a fixed, translated message instead.
        Log::warning( 'Apple OAuth callback failed', [ 'exception' => $e ] );

        return redirect( '/' )->withErrors( [
            'apple' => __( 'We could not complete the Sign in with Apple flow. Please try again.' ),
        ] );
    }

    $connection = AppleOAuth::tokens()->store( $response );

    return redirect( '/account' )->with( 'status', 'apple.connected' );
} )->name( 'apple.callback' );
```

`handleCallback()` verifies the returned `state` against the session, exchanges the code with Apple's token endpoint, validates the `id_token`'s `iss` / `aud` / `exp` / `nonce` / `sub` claims, and returns a `TokenResponse` value object carrying:

- `accessToken`, `refreshToken`, `idToken`, `tokenType`, `expiresAt`
- `profile` — an `AppleUserProfile` with `sub`, `email`, and, only on the first authorization, `firstName` / `lastName`

`AppleOAuth::tokens()->store( $response )` persists the credential portion of the `TokenResponse` (the `sub`, `email`, tokens, expiry, and status) as an encrypted `apple_connections` row and returns the `AppleConnection` model. **The one-shot display name — `$response->profile->firstName` and `$response->profile->lastName` — is NOT stored by the package** (the `apple_connections` schema has no name columns). Copy it into your own `users` table (or wherever your app keeps display names) inside the callback:

```php
$connection = AppleOAuth::tokens()->store( $response );

if ( $response->profile->hasName() ) {
    $user = $request->user();
    $user->first_name ??= $response->profile->firstName;
    $user->last_name  ??= $response->profile->lastName;
    $user->save();
}
```

> Apple only releases the display name in the one-shot `user` form field, and only on the initial authorization for a given Services ID. Persist it on the first callback — subsequent authorizations never re-emit it, and there is no way to fetch it back from Apple later.

## Broker mode

*Since 1.1.0.* Instead of giving every site its own Services ID and `.p8` key, you can route connect, callback, and refresh through an ArtisanPack UI OAuth broker. The site holds only the broker's URL, its site ID, and its site secret:

```env
APPLE_OAUTH_MODE=broker
APPLE_OAUTH_BROKER_URL=https://broker.example.com
APPLE_OAUTH_BROKER_SITE_ID=site-123
APPLE_OAUTH_BROKER_SITE_SECRET="1|plain-secret-from-the-broker"
APPLE_OAUTH_BROKER_RETURN_URL=https://acme.example.com/apple/callback
```

Your connect route doesn't change, because `authorizationUrl()` returns a signed broker link. The broker sends the browser back to `return_url` with a **`GET`** carrying `code` and `state`. Pass those to `AppleOAuth::oauth()->handleCallback()` as usual, then call `tokens()->store()`. That route needs no CSRF exemption.

The broker URL must be HTTPS (plain HTTP is allowed only for `localhost`, `*.localhost`, `*.test`, and loopback hosts). Hosts can supply the URL, site ID, and secret at runtime through the `ap.apple-oauth.broker.credentials` filter.

If the site's license lapses, refreshes throw `LicenseExpiredException` (a `TokenRefreshException`) with `getRenewUrl()`. The connection stays connected, unlike a revoked grant. Check any `renew_url` that arrives on a query string with `AppleOAuth::oauth()->isTrustedRenewUrl()` before showing it.

Full guide: [docs/broker-mode.md](docs/broker-mode.md).

## Stateless client (for brokers)

*Since 1.1.0.* `AppleOAuth::client( ?AppleCredentials )` returns an `AppleClient` that never touches the session or database. It's what a broker relays through:

```php
use ArtisanPackUI\AppleOAuth\OAuth\AppleClient;
use ArtisanPackUI\AppleOAuth\OAuth\AppleCredentials;

$client = AppleOAuth::client( new AppleCredentials(
    clientId: 'com.acme.app.web', teamId: 'ABCDE12345', keyId: 'XXXXXXXXXX',
    privateKey: $pem, redirectUri: 'https://broker.example.com/oauth/apple/callback',
) );

$url = $client->authorizationUrl( $state, [ 'name', 'email' ], $nonce );

AppleClient::verifyState( $expectedState, $request->input( 'state', '' ) );
$tokens = $client->exchangeCode( $request->input( 'code' ), $expectedNonce, $request->input( 'user' ) );

$refreshed = $client->refresh( $refreshToken );

return response()->json( $tokens->toArray() ); // the broker's wire shape
```

Full guide: [docs/stateless-client.md](docs/stateless-client.md).

## Registering future scopes

Sign in with Apple exposes only two scopes today — `name` and `email` — and the package always requests both, because Apple gates the one-shot `user` payload on requesting them. **Apple rejects any authorization request that includes a scope it does not recognize**, so today the filter hook is intentionally not something you should use to add extra scopes; it exists as a forward-compatible seam for the day Apple issues additional scopes (or for an OAuth broker that swaps the authorization endpoint entirely).

For that future case, scopes are contributed via the `ap.apple-oauth.scopes` filter hook from [`artisanpack-ui/hooks`](https://github.com/ArtisanPack-UI/hooks):

```php
use ArtisanPackUI\Hooks\Facades\Filter;

// Reserved for when Apple issues new scopes. Do NOT register a made-up scope
// against production Apple today — Apple will reject the whole authorization.
Filter::add( 'ap.apple-oauth.scopes', function ( array $scopes ): array {
    // $scopes[] = '<future-apple-scope>';
    return $scopes;
} );
```

Applications that need to add a scope imperatively can call `AppleOAuth::scopes()->register( $scope )` at runtime — subject to the same "must be an Apple-recognized scope" constraint.

## Using the access token

Sign in with Apple tokens are only useful against Apple's own `/auth/*` endpoints. The main one is revocation, which takes the token in the form body. Revoke the refresh token to end the whole grant. This works in direct mode only: a broker-mode site holds no Apple client ID or signing key, so the user removes your app from their Apple ID settings instead.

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

`throw()` raises a `RequestException` when Apple rejects the request, so the connection is only marked disconnected after Apple accepts it. Catch it to retry later.

When you need the current access token, `AppleOAuth::manager()->tokens()->accessTokenFor( $connection )` refreshes it first if it has expired. Type-hint the `TokenProvider` contract in your own classes so tests can rebind it to a fake:

```php
use ArtisanPackUI\AppleOAuth\Contracts\TokenProvider;

public function __construct( protected TokenProvider $apple ) {}
```

A forced refresh also tells you whether the user still has your app linked to their Apple ID. When Apple rejects a refresh with `invalid_grant`, the connection is marked disconnected with a stored reason and a `TokenRefreshException` is thrown. Connections in the `disconnected` state throw immediately from `accessTokenFor()` without calling Apple. See [docs/usage.md](docs/usage.md).

## What this package can't do

- **It can't reach iCloud Calendar, Contacts or Mail.** Apple has no OAuth API for them. iCloud CalDAV, CardDAV and IMAP/SMTP only accept the user's Apple ID with an app-specific password over Basic auth, and they reject a Sign in with Apple bearer token with `401`. Calendar sync is planned for a separate `artisanpack-ui/apple` package (a credential vault plus CalDAV principal discovery), specced in [ArtisanPack-UI/bookings#44](https://github.com/ArtisanPack-UI/bookings/issues/44).
- **It doesn't ship routes or UI.** You own the connect and callback routes.
- **It doesn't revoke the grant on disconnect.** `markDisconnected()` only changes your database. Use the revocation call above to end the grant with Apple too.

## Client-secret JWT

Apple requires the OAuth `client_secret` to be a JWT signed with your `.p8` private key (P-256 / ES256). `ClientSecretGenerator` handles this transparently:

- It mints a fresh JWT on demand from `team_id`, `key_id`, `client_id`, and `private_key`.
- It caches the JWT inside its own validity window (minus `client_secret_leeway` seconds) so a cache-warmed JWT is never handed out on the edge of expiry.
- It silently rotates the JWT when the cache expires.

Apple caps `client_secret` JWTs at six months (`15_777_000` seconds); the generator clamps `client_secret_ttl` to that ceiling. Only P-256 keys (`prime256v1` / `secp256r1`) are accepted — a P-384 key would produce a truncated (invalid) signature and is rejected up front.

To discard the cached JWT (e.g. after rotating the `.p8` key):

```php
AppleOAuth::clientSecret()->forget();
```

## Configuration reference

Key options in `config/apple-oauth.php`:

| Key | Default | Meaning |
|---|---|---|
| `driver` | `config` | Credential driver: `config`, `database`, or `cms`. |
| `mode` | `direct` | `direct` or `broker`. See [Broker mode](#broker-mode). |
| `broker.url` / `broker.site_id` / `broker.site_secret` / `broker.return_url` | `env('APPLE_OAUTH_BROKER_*')` | Broker connection settings, used only in broker mode. |
| `client_id` | `env('APPLE_OAUTH_CLIENT_ID')` | The Services ID from Apple Developer. |
| `team_id` | `env('APPLE_OAUTH_TEAM_ID')` | The 10-character Apple Developer team ID. |
| `key_id` | `env('APPLE_OAUTH_KEY_ID')` | The 10-character Key ID of the `.p8` used to sign the client secret. |
| `private_key` | `env('APPLE_OAUTH_PRIVATE_KEY')` | Absolute path to the `.p8` file, or inline PEM. |
| `client_secret` | `env('APPLE_OAUTH_CLIENT_SECRET')` | Pre-minted JWT string; bypasses the ES256 signer when set. |
| `redirect_uri` | `env('APPLE_OAUTH_REDIRECT_URI')` | Absolute HTTPS URL registered with the Services ID's Return URLs. |
| `client_secret_ttl` | `3600` | Lifetime of minted `client_secret` JWTs, in seconds. Clamped to Apple's six-month max. |
| `client_secret_leeway` | `30` | Seconds subtracted from `client_secret_ttl` when caching, so a warmed JWT is never handed out on the edge of expiry. |
| `endpoints.authorize` | `https://appleid.apple.com/auth/authorize` | Authorization endpoint; overridable for testing. |
| `endpoints.token` | `https://appleid.apple.com/auth/token` | Token endpoint; overridable for testing. Must be HTTPS. |
| `user_model` | `App\Models\User` | The user model an `apple_connections` row belongs to. |

## Contributing

Please [read through the contributing guidelines](CONTRIBUTING.md) to learn more about how you can contribute to this project.
