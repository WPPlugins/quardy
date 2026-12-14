<?php
/**
 * Réglages du plugin : adresse de l'API, clé de la boutique, état de la connexion en cache.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Settings {

    const DEFAULT_API_BASE   = 'https://mcp.quardy.app';
    const KEY_OPTION         = 'quardy_shop_key';
    const CONNECTION_OPTION  = 'quardy_connection';
    const CONNECTION_MAX_AGE = 3600;
    const CLIENT_OPTION      = 'quardy_oauth_client';
    const SIGNUP_OPTION      = 'quardy_allow_signup';

    /**
     * Adresse de l'API : constante QUARDY_API_BASE, puis filtre quardy_api_base, sans « / » final.
     */
    public static function api_base(): string {
        $base = defined( 'QUARDY_API_BASE' ) ? (string) QUARDY_API_BASE : self::DEFAULT_API_BASE;
        return rtrim( (string) apply_filters( 'quardy_api_base', $base ), '/' );
    }

    /**
     * Clé de la boutique (qsk_…), « » tant que le site n'est pas connecté.
     */
    public static function shop_key(): string {
        $key = get_option( self::KEY_OPTION, '' );
        return is_string( $key ) ? $key : '';
    }

    public static function save_shop_key( string $key ): void {
        update_option( self::KEY_OPTION, $key, false );
    }

    /**
     * Lien « Créer ma carte » sous l'encart : désactivé tant que le commerçant ne l'a pas coché.
     */
    public static function allow_signup(): bool {
        return (bool) get_option( self::SIGNUP_OPTION, false );
    }

    public static function save_allow_signup( bool $allow ): void {
        update_option( self::SIGNUP_OPTION, $allow ? 1 : 0, false );
    }

    /**
     * Page où un client crée sa carte (joinUrl de GET /connection), seulement en https ; null sinon.
     */
    public static function join_url(): ?string {
        $connection = self::connection();
        $url        = is_array( $connection ) ? ( $connection['joinUrl'] ?? null ) : null;
        if ( ! is_string( $url ) || 0 !== strpos( $url, 'https://' ) ) {
            return null;
        }
        return $url;
    }

    /**
     * Oublie la clé, l'état en cache et le client OAuth : « Déconnecter » puis « Connecter » repart toujours de zéro.
     */
    public static function forget_connection(): void {
        delete_option( self::KEY_OPTION );
        delete_option( self::CLIENT_OPTION );
        delete_option( self::CONNECTION_OPTION );
    }

    /**
     * Dernier état connu de la connexion (réponse de GET /connection, ou état sans accès), null s'il n'y en a pas. Toujours
     * servi, même ancien : seule l'actualisation en tâche de fond (Quardy_Connection) le remplace.
     */
    public static function connection(): ?array {
        $stored = self::stored_connection();
        return null === $stored ? null : $stored['connection'];
    }

    /**
     * Garde l'état et son heure, dans une option non chargée automatiquement ; null l'oublie.
     *
     * @param array|null $state Réponse de GET /connection, ou [ 'access' => false, 'error' => … ].
     * @param int|null   $now   Heure de la lecture (time() par défaut).
     */
    public static function cache_connection( ?array $state, ?int $now = null ): void {
        if ( null === $state ) {
            delete_option( self::CONNECTION_OPTION );
            return;
        }
        update_option(
            self::CONNECTION_OPTION,
            array(
                'connection' => $state,
                'fetchedAt'  => null === $now ? time() : $now,
            ),
            false
        );
    }

    /**
     * Domaine d'une adresse tel que Quardy le garde pour la connexion : hôte en minuscules, suivi du port s'il n'est pas
     * celui du protocole ; « » pour une adresse illisible.
     *
     * @param string $url Adresse, en pratique admin_url().
     */
    public static function site_domain( string $url ): string {
        $host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
        if ( '' === $host ) {
            return '';
        }
        $port     = wp_parse_url( $url, PHP_URL_PORT );
        $defaults = array(
            'http'  => 80,
            'https' => 443,
        );
        $scheme   = strtolower( (string) wp_parse_url( $url, PHP_URL_SCHEME ) );
        if ( null === $port || ( $defaults[ $scheme ] ?? null ) === $port ) {
            return $host;
        }
        return $host . ':' . $port;
    }

    /**
     * Domaine du site connecté quand ce site a une autre adresse (copie, préproduction, adresse changée) ; null sinon.
     * Quardy reconnaît une commande à son domaine et à son numéro : une copie ne doit ni créditer ni retirer.
     */
    public static function other_site(): ?string {
        if ( '' === self::shop_key() ) {
            return null;
        }
        $connection = self::connection();
        $domain     = is_array( $connection ) && is_string( $connection['domain'] ?? null ) ? strtolower( $connection['domain'] ) : '';
        if ( '' === $domain || self::site_domain( admin_url() ) === $domain ) {
            return null;
        }
        return $domain;
    }

    /**
     * Site connecté dont l'état est absent ou lu il y a une heure ou plus : à actualiser.
     */
    public static function connection_stale( int $now ): bool {
        if ( '' === self::shop_key() ) {
            return false;
        }
        $stored = self::stored_connection();
        return null === $stored || $now - $stored['fetchedAt'] >= self::CONNECTION_MAX_AGE;
    }

    /**
     * @return array{connection: array, fetchedAt: int}|null
     */
    private static function stored_connection(): ?array {
        $stored = get_option( self::CONNECTION_OPTION );
        if ( ! is_array( $stored ) || ! is_array( $stored['connection'] ?? null ) || ! is_int( $stored['fetchedAt'] ?? null ) ) {
            return null;
        }
        return $stored;
    }
}
