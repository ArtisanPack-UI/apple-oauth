<?php

/**
 * OAuth2 token manager.
 *
 * @package    ArtisanPack_UI
 * @subpackage AppleOAuth
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\AppleOAuth\Tokens;

use ArtisanPackUI\AppleOAuth\Broker\BrokerClient;
use ArtisanPackUI\AppleOAuth\Contracts\ConfigurationRepository;
use ArtisanPackUI\AppleOAuth\Exceptions\LicenseExpiredException;
use ArtisanPackUI\AppleOAuth\Exceptions\OAuthException;
use ArtisanPackUI\AppleOAuth\Exceptions\TokenRefreshException;
use ArtisanPackUI\AppleOAuth\Models\AppleConnection;
use ArtisanPackUI\AppleOAuth\OAuth\AppleClient;
use ArtisanPackUI\AppleOAuth\OAuth\ClientSecretGenerator;
use ArtisanPackUI\AppleOAuth\OAuth\TokenResponse;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Carbon;

/**
 * Handles persistence and refresh of Apple OAuth tokens.
 *
 * Consumers should:
 *
 *   1. Call `store()` with the {@see TokenResponse} returned by
 *      `OAuthManager::handleCallback()` to persist an encrypted connection
 *      row for the user.
 *   2. Whenever the current access token is needed, call
 *      `getValidAccessToken()` — the manager checks expiry and refreshes
 *      transparently via Apple's `/auth/token` endpoint with
 *      `grant_type=refresh_token`.
 *
 * On refresh failure the connection is marked disconnected when Apple
 * returns `invalid_grant` (revoked grant) or when no refresh token was ever
 * stored, and a {@see TokenRefreshException} is thrown. Refreshes go to
 * Apple through the stateless {@see AppleClient}, or through the OAuth
 * broker when `apple-oauth.mode` is `broker`.
 *
 * Refreshes of one connection are serialized with a cache lock (when a
 * cache repository is passed in and its store supports locks), so two requests racing on an expired token
 * make one refresh between them. A broker that rotates refresh tokens
 * would otherwise refuse the losing request's (now superseded) token.
 *
 * @since 1.0.0
 */
class TokenManager
{
    /**
     * The broker's error for a refresh token another request rotated
     * moments ago. Not terminal: the winning request holds the new tokens.
     *
     * @since 1.3.0
     */
    public const REFRESH_SUPERSEDED = 'refresh_superseded';

    /**
     * How long a refresh lock is held at most, in seconds.
     *
     * @since 1.3.0
     */
    public const REFRESH_LOCK_SECONDS = 30;

    /**
     * How long to wait for another request's refresh, in seconds.
     *
     * @since 1.3.0
     */
    public const REFRESH_LOCK_WAIT_SECONDS = 10;

    /**
     * The error reported when a refresh request never got an answer
     * (a timeout or a connection failure). Not terminal.
     *
     * @since 1.3.0
     */
    public const REFRESH_CONNECTION_FAILED = 'connection_failed';

    /**
     * @since 1.0.0
     * @since 1.3.0 Accepts the cache that holds refresh locks.
     *
     * @param  CacheRepository|null  $cache  Cache whose store holds refresh locks; refreshes aren't serialized without one.
     */
    public function __construct(
        protected ConfigRepository $config,
        protected HttpFactory $http,
        protected ClientSecretGenerator $clientSecret,
        protected ConfigurationRepository $credentials,
        protected ?CacheRepository $cache = null,
    ) {
    }

    /**
     * Persist a {@see TokenResponse} as an encrypted {@see AppleConnection}
     * row for the response's user.
     *
     * If a connection already exists for the user it is updated in place so
     * subsequent authorizations refresh identity and tokens rather than
     * creating orphaned rows.
     *
     * Apple only releases the one-shot display name on first authorization;
     * subsequent authorizations for the same user do not re-emit it, so the
     * stored `apple_user_id`/`email` are preserved when the incoming
     * response omits them.
     *
     * @since 1.0.0
     *
     * @throws OAuthException When the response is not attributed to a user (a stateless response).
     */
    public function store( TokenResponse $response ): AppleConnection
    {
        if ( null === $response->userId ) {
            throw new OAuthException( __( 'Cannot store an Apple token response without a user; call withUserId() first.' ) );
        }

        $connection = AppleConnection::firstOrNew( [ 'user_id' => $response->userId ] );

        // `sub` is validated non-empty before a code-exchange TokenResponse
        // ever reaches us. `email` is nullable — Apple omits it on
        // re-authorizations after the first — so `??` preserves the
        // previously-stored address.
        $connection->apple_user_id     = $response->profile?->sub ?? $connection->apple_user_id;
        $connection->email             = $response->profile?->email ?? $connection->email;
        $connection->access_token      = $response->accessToken;
        $connection->id_token          = $response->idToken;
        $connection->token_type        = $response->tokenType;
        $connection->expires_at        = $response->expiresAt;
        $connection->status            = AppleConnection::STATUS_CONNECTED;
        $connection->disconnect_reason = null;

        if ( [] !== $response->scopes ) {
            $connection->scopes = $response->scopes;
        }

        // Apple only issues a refresh_token on the initial authorization for
        // a given grant; re-authorizations without a new consent do not
        // re-emit it. Preserve whatever we already have on file rather than
        // nulling it out and silently disabling refresh for the user.
        if ( null !== $response->refreshToken && '' !== $response->refreshToken ) {
            $connection->refresh_token = $response->refreshToken;
        }

        $connection->save();

        return $connection;
    }

    /**
     * Return a valid access token, refreshing if the current one is expired.
     *
     * @since 1.0.0
     *
     * @throws TokenRefreshException When the connection cannot be refreshed.
     */
    public function getValidAccessToken( AppleConnection $connection ): string
    {
        if ( ! $connection->isConnected() ) {
            throw new TokenRefreshException( __( 'Apple connection is disconnected.' ) );
        }

        if ( ! $connection->isExpired() && ! empty( $connection->access_token ) ) {
            return (string) $connection->access_token;
        }

        return $this->refresh( $connection );
    }

    /**
     * Force a refresh regardless of expiry.
     *
     * If another request refreshed the connection while this one waited
     * for the refresh lock, its tokens are used instead of refreshing again.
     *
     * @since 1.0.0
     * @since 1.3.0 Serialized per connection; a superseded refresh token never disconnects.
     *
     * @throws LicenseExpiredException When the broker reports the site license has lapsed. The connection stays connected.
     * @throws TokenRefreshException   For any other failure. A revoked grant also marks the connection disconnected.
     */
    public function refresh( AppleConnection $connection ): string
    {
        $seenAccessToken  = (string) $connection->access_token;
        $seenRefreshToken = (string) $connection->refresh_token;
        $lock             = $this->refreshLock( $connection );

        if ( null === $lock ) {
            return $this->refreshNow( $connection, $seenAccessToken, $seenRefreshToken );
        }

        try {
            $lock->block( self::REFRESH_LOCK_WAIT_SECONDS );
        } catch ( LockTimeoutException $e ) {
            throw new TokenRefreshException(
                __( 'Another request is still refreshing this Apple connection.' ),
                'refresh_in_progress',
                null,
                $e,
            );
        }

        try {
            return $this->refreshNow( $connection, $seenAccessToken, $seenRefreshToken );
        } finally {
            $lock->release();
        }
    }

    /**
     * Refresh the connection, unless another request already did.
     *
     * @since 1.3.0
     *
     * @param  string  $seenAccessToken   The access token the caller saw before waiting for the lock.
     * @param  string  $seenRefreshToken  The refresh token the caller saw before waiting for the lock.
     *
     * @throws LicenseExpiredException
     * @throws TokenRefreshException
     */
    protected function refreshNow( AppleConnection $connection, string $seenAccessToken, string $seenRefreshToken ): string
    {
        if ( null !== ( $accessToken = $this->refreshedElsewhere( $connection, $seenAccessToken, $seenRefreshToken ) ) ) {
            return $accessToken;
        }

        if ( empty( $connection->refresh_token ) ) {
            $connection->markDisconnected( __( 'Missing refresh token.' ) );

            throw new TokenRefreshException( __( 'No refresh token stored for this connection.' ) );
        }

        $refreshToken = (string) $connection->refresh_token;
        $tokenType    = (string) ( $connection->token_type ?: 'Bearer' );

        try {
            $tokens = $this->requestRefresh( $refreshToken, $tokenType );
        } catch ( TokenRefreshException $e ) {
            // Another request (another server, or one without the lock)
            // may have rotated the token first and saved its tokens. If it
            // disconnected the connection instead, report the original error.
            try {
                $current = $this->storedConnection( $connection );
            } catch ( TokenRefreshException ) {
                throw $e;
            }

            if ( null !== ( $accessToken = $this->useRefreshedTokens( $connection, $current, $seenAccessToken, $seenRefreshToken ) ) ) {
                return $accessToken;
            }

            // Only a revoked grant disconnects. A lapsed broker license
            // (LicenseExpiredException), a superseded refresh token or a
            // connection failure leaves the connection intact.
            if ( 'invalid_grant' === $e->getError() ) {
                $this->disconnectIfUnchanged( $connection, $current, __( 'Refresh token revoked or expired.' ) );
            }

            throw $e;
        }

        $connection->access_token = $tokens->accessToken;
        $connection->token_type   = $tokens->tokenType;

        // Apple always documents an `expires_in` on a successful refresh, but
        // fall back to the documented default (3600s / one hour) rather than
        // leaving `expires_at` in the past — otherwise every subsequent call
        // to `getValidAccessToken()` would treat the token as expired and
        // hammer `/auth/token` on a loop.
        $connection->expires_at = $tokens->expiresAt ?? Carbon::now()->addSeconds( 3600 );

        // Apple typically does NOT rotate refresh tokens, but the OAuth2 spec
        // permits it. The response carries a rotated one when returned, and
        // the current one otherwise.
        if ( null !== $tokens->refreshToken ) {
            $connection->refresh_token = $tokens->refreshToken;
        }

        if ( [] !== $tokens->scopes ) {
            $connection->scopes = $tokens->scopes;
        }

        $connection->save();

        return (string) $connection->access_token;
    }

    /**
     * Get the access token another request saved for the connection since
     * the caller saw it, loading its tokens onto the model, or null when
     * the stored tokens haven't changed.
     *
     * Either token changing counts: a broker that rotates refresh tokens
     * may hand back the same access token with a new refresh token, and
     * the caller's refresh token is then already superseded.
     *
     * @since 1.3.0
     *
     * @param  string  $seenAccessToken   The access token the caller saw before waiting for the lock.
     * @param  string  $seenRefreshToken  The refresh token the caller saw before waiting for the lock.
     *
     * @throws TokenRefreshException When the stored connection was deleted or disconnected meanwhile.
     */
    protected function refreshedElsewhere( AppleConnection $connection, string $seenAccessToken, string $seenRefreshToken ): ?string
    {
        return $this->useRefreshedTokens(
            $connection,
            $this->storedConnection( $connection ),
            $seenAccessToken,
            $seenRefreshToken,
        );
    }

    /**
     * Ask Apple, or the broker in broker mode, for new tokens.
     *
     * A request that never got an answer (a timeout or a connection
     * failure) is reported as a non-terminal `connection_failed` error, so
     * the caller can still pick up tokens another request saved meanwhile.
     *
     * @since 1.3.0
     *
     * @throws LicenseExpiredException
     * @throws TokenRefreshException
     */
    protected function requestRefresh( string $refreshToken, string $tokenType ): TokenResponse
    {
        try {
            return BrokerClient::isEnabled( $this->config )
                ? $this->brokerClient()->refresh( $refreshToken, $tokenType )
                : AppleClient::make( $this->credentials, $this->http, $this->clientSecret, $this->config )
                    ->refresh( $refreshToken, $tokenType );
        } catch ( ConnectionException $e ) {
            throw new TokenRefreshException(
                __( 'Apple token refresh failed: :error', [ 'error' => self::REFRESH_CONNECTION_FAILED ] ),
                self::REFRESH_CONNECTION_FAILED,
                null,
                $e,
            );
        }
    }

    /**
     * Re-read the stored connection, or null when the model was never saved.
     *
     * @since 1.3.0
     *
     * @throws TokenRefreshException When the stored connection was deleted or disconnected meanwhile.
     */
    protected function storedConnection( AppleConnection $connection ): ?AppleConnection
    {
        if ( ! $connection->exists ) {
            return null;
        }

        $current = $connection->newQuery()->whereKey( $connection->getKey() )->first();

        if ( null === $current || ! $current->isConnected() ) {
            throw new TokenRefreshException( __( 'Apple connection is disconnected.' ) );
        }

        return $current;
    }

    /**
     * Load the stored tokens onto the model and return the access token
     * when they changed since the caller saw them and the access token is
     * still valid, or null otherwise.
     *
     * @since 1.3.0
     *
     * @param  AppleConnection|null  $current           The stored connection, as re-read by {@see storedConnection()}.
     * @param  string                $seenAccessToken   The access token the caller saw before waiting for the lock.
     * @param  string                $seenRefreshToken  The refresh token the caller saw before waiting for the lock.
     */
    protected function useRefreshedTokens( AppleConnection $connection, ?AppleConnection $current, string $seenAccessToken, string $seenRefreshToken ): ?string
    {
        if ( null === $current || empty( $current->access_token ) || $current->isExpired() ) {
            return null;
        }

        $unchanged = (string) $current->access_token === $seenAccessToken
            && (string) $current->refresh_token === $seenRefreshToken;

        if ( $unchanged ) {
            return null;
        }

        $connection->setRawAttributes( $current->getAttributes(), true );

        return (string) $connection->access_token;
    }

    /**
     * Mark the connection disconnected, unless another request saved new
     * tokens since `$current` was read.
     *
     * The check and the write are one `UPDATE`, so a request that saves
     * rotated tokens in between can't be overwritten with a disconnect.
     * The tokens are encrypted with a fresh IV on every save, so comparing
     * the stored ciphertext detects any save, even of identical tokens.
     *
     * @since 1.3.0
     *
     * @param  AppleConnection|null  $current  The stored connection, as re-read by {@see storedConnection()}.
     */
    protected function disconnectIfUnchanged( AppleConnection $connection, ?AppleConnection $current, string $reason ): void
    {
        if ( null === $current ) {
            $connection->markDisconnected( $reason );

            return;
        }

        $query = $connection->newQuery()->whereKey( $connection->getKey() );

        foreach ( [ 'access_token', 'refresh_token' ] as $column ) {
            $stored = $current->getRawOriginal( $column );

            null === $stored ? $query->whereNull( $column ) : $query->where( $column, $stored );
        }

        $updated = $query->update( [
            'status'            => AppleConnection::STATUS_DISCONNECTED,
            'disconnect_reason' => $reason,
        ] );

        if ( $updated > 0 ) {
            $connection->forceFill( [
                'status'            => AppleConnection::STATUS_DISCONNECTED,
                'disconnect_reason' => $reason,
            ] );
            $connection->syncOriginalAttributes( [ 'status', 'disconnect_reason' ] );
        }
    }

    /**
     * The lock that serializes refreshes of the connection, or null when
     * there's no cache, or its store can't lock.
     *
     * @since 1.3.0
     */
    protected function refreshLock( AppleConnection $connection ): ?Lock
    {
        if ( null === $this->cache || ! $connection->exists || ! $this->cache->getStore() instanceof LockProvider ) {
            return null;
        }

        return $this->cache->getStore()->lock(
            'apple-oauth:refresh:' . $connection->getKey(),
            self::REFRESH_LOCK_SECONDS,
        );
    }

    /**
     * Broker client built from the configured broker credentials.
     *
     * @since 1.1.0
     *
     * @throws TokenRefreshException When the broker is not configured.
     */
    protected function brokerClient(): BrokerClient
    {
        try {
            return BrokerClient::fromConfig( $this->config, $this->http );
        } catch ( OAuthException $e ) {
            throw new TokenRefreshException( $e->getMessage(), 'broker_not_configured', null, $e );
        }
    }
}
