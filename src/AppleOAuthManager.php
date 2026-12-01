<?php

/**
 * Apple OAuth consumer manager.
 *
 * @package    ArtisanPack_UI
 * @subpackage AppleOAuth
 *
 * @since      1.0.0
 */

declare( strict_types=1 );

namespace ArtisanPackUI\AppleOAuth;

use ArtisanPackUI\AppleOAuth\Contracts\TokenProvider;
use ArtisanPackUI\AppleOAuth\Models\AppleConnection;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\PendingRequest;

/**
 * Hands out a connection's current Apple access token.
 *
 * Asks a {@see TokenProvider} for a currently-valid access token,
 * refreshing it first when it has expired, and can put it on a Laravel
 * {@see PendingRequest}. Sign in with Apple is an identity provider: the
 * token only works against Apple's own `/auth/*` endpoints, such as
 * `/auth/revoke`, and cannot authorize iCloud CalDAV, CardDAV or Mail,
 * which only accept an Apple ID with an app-specific password.
 *
 * @since 1.0.0
 */
class AppleOAuthManager
{
    public function __construct(
        protected TokenProvider $tokens,
        protected HttpFactory $http,
    ) {
    }

    /**
     * Build a Laravel HTTP client pre-authorized with the connection's
     * current access token.
     *
     * The token is sent as an `Authorization: Bearer` header. Apple's own
     * endpoints don't accept bearer tokens (revocation takes the token in
     * the form body, see {@see tokens()}), so this is only useful for an
     * endpoint of your own, such as an OAuth broker, that does.
     *
     * The token is resolved through {@see TokenProvider::accessTokenFor()},
     * which refreshes transparently when the stored token has expired, so
     * the returned request always carries a token that is safe to use
     * immediately. Any refresh-failure exception propagates out of this
     * method rather than the eventual HTTP call, giving callers a single
     * point to catch a dead OAuth grant.
     *
     * @since 1.0.0
     *
     * @throws Exceptions\TokenRefreshException
     *         When the connection cannot yield a usable access token.
     */
    public function request( AppleConnection $connection ): PendingRequest
    {
        $token = $this->tokens->accessTokenFor( $connection );

        return $this->http->withToken( $token );
    }

    /**
     * Access the underlying token provider.
     *
     * Handed out for consumers that need only the token string, such as a
     * call to Apple's `/auth/revoke` endpoint.
     *
     * @since 1.0.0
     */
    public function tokens(): TokenProvider
    {
        return $this->tokens;
    }
}
