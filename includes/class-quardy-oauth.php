<?php
/**
 * Règles pures de la connexion du site par OAuth (PKCE S256) : adresses, défi, contrôle du retour.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_OAuth {

    const PROD_BASE = 'https://mcp.quardy.app';
    const LOOPBACK  = array( 'localhost', '127.0.0.1' );

    /**
     * Adresse de retour acceptée par Quardy : HTTPS, ou boucle locale en HTTP hors prod.
     */
    public static function redirect_uri_allowed( string $uri, string $base ): bool {
        $scheme = strtolower( (string) wp_parse_url( $uri, PHP_URL_SCHEME ) );
        $host   = strtolower( (string) wp_parse_url( $uri, PHP_URL_HOST ) );
        if ( '' === $host ) {
            return false;
        }
        if ( 'https' === $scheme ) {
            return true;
        }
        if ( 'http' !== $scheme || self::PROD_BASE === rtrim( $base, '/' ) ) {
            return false;
        }
        return in_array( $host, self::LOOPBACK, true );
    }

    /**
     * Vérificateur de 64 caractères base64url aléatoires et son défi S256.
     *
     * @return array{ verifier: string, challenge: string }
     */
    public static function pkce_pair(): array {
        $verifier = self::base64url( random_bytes( 48 ) );
        return array(
            'verifier'  => $verifier,
            'challenge' => self::challenge( $verifier ),
        );
    }

    /**
     * Défi S256 : base64url sans « = » du SHA-256 du vérificateur (RFC 7636 §4.2).
     */
    public static function challenge( string $verifier ): string {
        return self::base64url( hash( 'sha256', $verifier, true ) );
    }

    /**
     * Valeur aléatoire de 43 caractères base64url (state).
     */
    public static function random_state(): string {
        return self::base64url( random_bytes( 32 ) );
    }

    public static function authorize_url( string $base, string $client_id, string $redirect_uri, string $challenge, string $state ): string {
        $params = array(
            'response_type'         => 'code',
            'client_id'             => $client_id,
            'redirect_uri'          => $redirect_uri,
            'code_challenge'        => $challenge,
            'code_challenge_method' => 'S256',
            'state'                 => $state,
            'resource'              => $base . '/shop/v1',
            'scope'                 => 'orders',
        );
        return $base . '/authorize?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
    }

    /**
     * Contrôle du retour sur admin.php?page=quardy, dans l'ordre : state connu, émetteur (RFC 9207), refus, code.
     *
     * @param array      $query   Paramètres du retour.
     * @param array|null $pending Demande gardée pour ce state, null si inconnue.
     * @param string     $base    Adresse de l'API (Quardy rend iss = base suivie de « / »).
     * @return string|null null si le retour est bon ; sinon state, issuer, denied ou missing_code.
     */
    public static function callback_error( array $query, ?array $pending, string $base ): ?string {
        if ( null === $pending ) {
            return 'state';
        }
        $iss = $query['iss'] ?? null;
        if ( ! is_string( $iss ) || rtrim( $iss, '/' ) !== rtrim( $base, '/' ) ) {
            return 'issuer';
        }
        if ( 'access_denied' === ( $query['error'] ?? null ) ) {
            return 'denied';
        }
        $code = $query['code'] ?? null;
        if ( ! is_string( $code ) || '' === $code ) {
            return 'missing_code';
        }
        return null;
    }

    private static function base64url( string $bytes ): string {
        return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' );
    }
}
