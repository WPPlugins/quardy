<?php
/**
 * Règle du code de carte : portage de normalizeCardCode (functions/src/shared/cardCode.ts).
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Card_Code {

    const CHARSET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    const LENGTH  = 8;

    /**
     * Saisie libre vers code canonique, ou null (longueur, caractère hors alphabet, contrôle faux).
     *
     * @param mixed $raw Saisie.
     */
    public static function normalize( $raw ): ?string {
        if ( ! is_string( $raw ) ) {
            return null;
        }
        $stripped = preg_replace( '/[\s\x{00A0}-]/u', '', $raw );
        if ( null === $stripped ) {
            return null;
        }
        $code = strtoupper( $stripped );
        if ( strlen( $code ) !== self::LENGTH ) {
            return null;
        }
        $base = strlen( self::CHARSET );
        $sum  = 0;
        for ( $i = self::LENGTH - 1, $factor = 1; $i >= 0; $i--, $factor = 3 - $factor ) {
            $index = strpos( self::CHARSET, $code[ $i ] );
            if ( false === $index ) {
                return null;
            }
            $addend = $factor * $index;
            $sum   += intdiv( $addend, $base ) + ( $addend % $base );
        }
        return 0 === $sum % $base ? $code : null;
    }

    /**
     * Code canonique vers affichage XXXX-XXXX, ou null si le code est faux.
     *
     * @param mixed $raw Saisie.
     */
    public static function format( $raw ): ?string {
        $code = self::normalize( $raw );
        if ( null === $code ) {
            return null;
        }
        $half = self::LENGTH / 2;
        return substr( $code, 0, $half ) . '-' . substr( $code, $half );
    }
}
