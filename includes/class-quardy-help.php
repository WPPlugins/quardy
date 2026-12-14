<?php
/**
 * Adresse de la page « Où trouver mon code ? » dans la langue du site.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Help {

    const LANGUAGES = array( 'en', 'es', 'it', 'pt', 'de' );

    public static function url( string $help_url, string $locale ): string {
        $language = strtolower( substr( $locale, 0, 2 ) );
        if ( 'fr' === $language ) {
            return $help_url;
        }
        if ( ! in_array( $language, self::LANGUAGES, true ) ) {
            $language = 'en';
        }
        $slash = strrpos( $help_url, '/' );
        if ( false === $slash ) {
            return $help_url;
        }
        return substr( $help_url, 0, $slash ) . '/' . $language . substr( $help_url, $slash );
    }
}
