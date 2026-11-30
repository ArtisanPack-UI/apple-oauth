<?php

declare( strict_types=1 );

/*
| Keeps the JSON translation catalogues in step with the code. `en.json` must
| hold exactly the keys passed to `__()` / `trans_choice()` in src/, and every
| other `lang/{locale}.json` must translate each of those keys (and nothing
| else) without dropping a `:placeholder` or plural form. CI runs this file as
| its own "Translation catalogues" step.
*/

const APPLE_OAUTH_LANG_DIR = __DIR__ . '/../../lang';

const APPLE_OAUTH_SRC_DIR = __DIR__ . '/../../src';

/**
 * A locale's catalogue.
 *
 * @param  string  $locale  Locale.
 *
 * @return array<string, string>
 */
function appleOAuthCatalogue( string $locale ): array
{
    return json_decode( (string) file_get_contents( APPLE_OAUTH_LANG_DIR . '/' . $locale . '.json' ), true, 512, JSON_THROW_ON_ERROR );
}

/**
 * Every shipped locale other than English.
 *
 * @return array<int, string>
 */
function appleOAuthTranslatedLocales(): array
{
    $locales = array_map(
        static fn ( string $path ): string => basename( $path, '.json' ),
        glob( APPLE_OAUTH_LANG_DIR . '/*.json' ) ?: [],
    );

    return array_values( array_diff( $locales, [ 'en' ] ) );
}

/**
 * The sorted, unique keys passed as a string literal to `__()` or
 * `trans_choice()` anywhere in src/.
 *
 * @return array<int, string>
 */
function appleOAuthSourceKeys(): array
{
    $keys  = [];
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( APPLE_OAUTH_SRC_DIR, FilesystemIterator::SKIP_DOTS ) );

    foreach ( $files as $file ) {
        if ( 'php' !== $file->getExtension() ) {
            continue;
        }

        $tokens = array_values( array_filter(
            token_get_all( (string) file_get_contents( $file->getPathname() ) ),
            static fn ( mixed $token ): bool => ! is_array( $token ) || ! in_array( $token[0], [ T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ], true ),
        ) );

        foreach ( $tokens as $index => $token ) {
            if ( ! is_array( $token ) || T_STRING !== $token[0] || ! in_array( $token[1], [ '__', 'trans_choice' ], true ) ) {
                continue;
            }

            if ( '(' !== ( $tokens[ $index + 1 ] ?? null ) ) {
                continue;
            }

            $argument = $tokens[ $index + 2 ] ?? null;
            $location = $file->getPathname() . ':' . $token[2];

            if ( ! is_array( $argument ) || T_CONSTANT_ENCAPSED_STRING !== $argument[0] || "'" !== $argument[1][0] ) {
                throw new RuntimeException( 'Translation keys must be single-quoted string literals: ' . $location );
            }

            $keys[] = str_replace( [ "\\'", '\\\\' ], [ "'", '\\' ], substr( $argument[1], 1, -1 ) );
        }
    }

    $keys = array_values( array_unique( $keys ) );
    sort( $keys );

    return $keys;
}

/**
 * The sorted, unique `:placeholders` in `$string`.
 *
 * @param  string  $string  String.
 *
 * @return array<int, string>
 */
function appleOAuthPlaceholders( string $string ): array
{
    preg_match_all( '/:[A-Za-z_]+/', $string, $matches );

    $placeholders = array_values( array_unique( $matches[0] ) );
    sort( $placeholders );

    return $placeholders;
}

it( 'maps every English key to itself', function (): void {
    $english = appleOAuthCatalogue( 'en' );

    expect( $english )->not->toBeEmpty();

    foreach ( $english as $key => $value ) {
        expect( $value )->toBe( $key, 'en.json must map each key to itself' );
    }
} );

it( 'ships every required locale', function (): void {
    $locales = appleOAuthTranslatedLocales();
    sort( $locales );

    expect( $locales )->toBe( [ 'ar', 'de', 'es', 'fr', 'it', 'ja', 'pt_BR', 'zh_CN' ] );
} );

it( 'leaves no string untranslated in any locale', function (): void {
    $untranslated = [];

    foreach ( appleOAuthTranslatedLocales() as $locale ) {
        foreach ( appleOAuthCatalogue( $locale ) as $key => $value ) {
            if ( $key === $value ) {
                $untranslated[] = $locale . ': "' . $key . '"';
            }
        }
    }

    expect( $untranslated )->toBe( [] );
} );

it( 'holds exactly the keys used in src', function (): void {
    $source  = appleOAuthSourceKeys();
    $english = array_keys( appleOAuthCatalogue( 'en' ) );

    expect( array_values( array_diff( $source, $english ) ) )->toBe( [], 'en.json is missing keys used in src/' )
        ->and( array_values( array_diff( $english, $source ) ) )->toBe( [], 'en.json has keys no longer used in src/' );
} );

it( 'translates every English key, and nothing else, in each locale', function (): void {
    $english  = appleOAuthCatalogue( 'en' );
    $problems = [];

    foreach ( appleOAuthTranslatedLocales() as $locale ) {
        $translated = appleOAuthCatalogue( $locale );

        foreach ( array_diff_key( $english, $translated ) as $key => $unused ) {
            $problems[] = $locale . ': missing "' . $key . '"';
        }

        foreach ( array_diff_key( $translated, $english ) as $key => $unused ) {
            $problems[] = $locale . ': unknown key "' . $key . '"';
        }

        foreach ( array_intersect_key( $translated, $english ) as $key => $value ) {
            if ( '' === trim( (string) $value ) ) {
                $problems[] = $locale . ': blank translation for "' . $key . '"';
            } elseif ( appleOAuthPlaceholders( (string) $value ) !== appleOAuthPlaceholders( $key ) ) {
                $problems[] = $locale . ': placeholders differ for "' . $key . '"';
            } elseif ( substr_count( (string) $value, '|' ) !== substr_count( $key, '|' ) ) {
                $problems[] = $locale . ': plural forms differ for "' . $key . '"';
            }
        }
    }

    expect( $problems )->toBe( [] );
} );
