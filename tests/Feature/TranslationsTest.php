<?php

declare( strict_types=1 );

use ArtisanPackUI\AppleOAuth\AppleOAuthServiceProvider;
use ArtisanPackUI\AppleOAuth\Contracts\ConfigurationRepository;
use Illuminate\Support\Facades\File;
use Illuminate\Support\ServiceProvider;

const APPLE_OAUTH_READ_ONLY_MESSAGE = 'The config driver is read-only. Switch to the database driver to persist credentials.';

afterEach( function (): void {
    File::deleteDirectory( lang_path( 'vendor/apple-oauth' ) );
} );

it( 'loads the package catalogues and the published overrides', function (): void {
    $paths = app( 'translator' )->getLoader()->jsonPaths();

    expect( $paths )
        ->toContain( AppleOAuthServiceProvider::langPath() )
        ->toContain( lang_path( 'vendor/apple-oauth' ) );
} );

it( 'publishes the catalogues under the apple-oauth-lang tag', function (): void {
    $paths = ServiceProvider::pathsToPublish( AppleOAuthServiceProvider::class, 'apple-oauth-lang' );

    expect( $paths )->toBe( [
        AppleOAuthServiceProvider::langPath() => lang_path( 'vendor/apple-oauth' ),
    ] );
} );

it( 'ships an English catalogue that resolves the package strings', function (): void {
    expect( __( APPLE_OAUTH_READ_ONLY_MESSAGE ) )->toBe( APPLE_OAUTH_READ_ONLY_MESSAGE );
} );

it( 'translates exception messages from a published catalogue', function (): void {
    File::ensureDirectoryExists( lang_path( 'vendor/apple-oauth' ) );
    File::put(
        lang_path( 'vendor/apple-oauth/xx.json' ),
        (string) json_encode( [ APPLE_OAUTH_READ_ONLY_MESSAGE => 'Le pilote de configuration est en lecture seule.' ] ),
    );

    app()->setLocale( 'xx' );

    expect( fn () => app( ConfigurationRepository::class )->save( [ 'client_id' => 'x' ] ) )
        ->toThrow( RuntimeException::class, 'Le pilote de configuration est en lecture seule.' );
} );

it( 'lets a published catalogue override the package catalogue for the same locale', function (): void {
    File::ensureDirectoryExists( lang_path( 'vendor/apple-oauth' ) );
    File::put(
        lang_path( 'vendor/apple-oauth/en.json' ),
        (string) json_encode( [ APPLE_OAUTH_READ_ONLY_MESSAGE => 'Credentials are managed in config/apple-oauth.php.' ] ),
    );

    expect( __( APPLE_OAUTH_READ_ONLY_MESSAGE ) )->toBe( 'Credentials are managed in config/apple-oauth.php.' )
        ->and( __( 'Missing refresh token.' ) )->toBe( 'Missing refresh token.' );
} );

it( 'fills placeholders in translated messages', function (): void {
    expect( __( 'Apple token refresh failed: :error', [ 'error' => 'invalid_grant' ] ) )
        ->toBe( 'Apple token refresh failed: invalid_grant' );
} );

it( 'resolves the package strings in each shipped locale', function ( string $locale ): void {
    $catalogue = json_decode( (string) file_get_contents( AppleOAuthServiceProvider::langPath() . '/' . $locale . '.json' ), true, 512, JSON_THROW_ON_ERROR );

    app()->setLocale( $locale );

    expect( __( APPLE_OAUTH_READ_ONLY_MESSAGE ) )
        ->toBe( $catalogue[ APPLE_OAUTH_READ_ONLY_MESSAGE ] )
        ->not->toBe( APPLE_OAUTH_READ_ONLY_MESSAGE )
        ->and( __( 'Apple token refresh failed: :error', [ 'error' => 'invalid_grant' ] ) )
        ->toContain( 'invalid_grant' )
        ->not->toContain( ':error' );
} )->with( [ 'ar', 'de', 'es', 'fr', 'it', 'ja', 'pt_BR', 'zh_CN' ] );
