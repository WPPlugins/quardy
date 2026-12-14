<?php
/**
 * Connexion du site à Quardy : enregistrement du client, demande d'autorisation, échange du code contre la clé.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Connector {

    const PENDING_PREFIX = 'quardy_oauth_';
    const PENDING_TTL    = 600;
    const STATE_FORMAT   = '/^[A-Za-z0-9_-]{43}$/';

    /**
     * @var string
     */
    private $redirect_uri;

    /**
     * Même signature que Quardy_Api::wp_transport.
     *
     * @var callable
     */
    private $transport;

    /**
     * @param string        $redirect_uri Adresse de retour : admin_url( 'admin.php?page=quardy' ).
     * @param callable|null $transport    Transport de test ; par défaut Quardy_Api::wp_transport.
     */
    public function __construct( string $redirect_uri, ?callable $transport = null ) {
        $this->redirect_uri = $redirect_uri;
        $this->transport    = $transport ?? array( Quardy_Api::class, 'wp_transport' );
    }

    /**
     * Adresse /authorize où envoyer le commerçant, ou WP_Error https / register.
     *
     * @param int $user_id Utilisateur qui lance la connexion (seul à pouvoir la terminer).
     * @return string|WP_Error
     */
    public function start_connect( int $user_id ) {
        $base = Quardy_Settings::api_base();
        if ( ! Quardy_OAuth::redirect_uri_allowed( $this->redirect_uri, $base ) ) {
            return new WP_Error( 'https' );
        }
        $client_id = $this->client_id( $base );
        if ( '' === $client_id ) {
            return new WP_Error( 'register' );
        }
        $pair  = Quardy_OAuth::pkce_pair();
        $state = Quardy_OAuth::random_state();
        set_transient(
            self::PENDING_PREFIX . $state,
            array(
                'verifier' => $pair['verifier'],
                'user'     => $user_id,
            ),
            self::PENDING_TTL
        );
        return Quardy_OAuth::authorize_url( $base, $client_id, $this->redirect_uri, $pair['challenge'], $state );
    }

    /**
     * Termine la connexion au retour de Quardy : contrôle, échange du code, clé gardée, connexion en cache.
     *
     * @param array $query   Paramètres du retour (code, state, iss, error).
     * @param int   $user_id Utilisateur courant.
     * @return string|null null si le site est connecté ; sinon state, issuer, denied, missing_code ou token.
     */
    public function finish_connect( array $query, int $user_id ): ?string {
        $base    = Quardy_Settings::api_base();
        $pending = $this->take_pending( $query['state'] ?? null, $user_id );
        $error   = Quardy_OAuth::callback_error( $query, $pending, $base );
        if ( null !== $error ) {
            return $error;
        }
        $client = $this->stored_client( $base );
        if ( null === $client ) {
            return 'state';
        }
        $form = array(
            'grant_type'    => 'authorization_code',
            'code'          => $query['code'],
            'code_verifier' => $pending['verifier'],
            'client_id'     => $client['client_id'],
            'redirect_uri'  => $this->redirect_uri,
            'resource'      => $base . '/shop/v1',
            'platform'      => 'woocommerce',
        );
        $res = call_user_func(
            $this->transport,
            'POST',
            $base . '/token',
            array(
                'headers' => array( 'Content-Type' => 'application/x-www-form-urlencoded' ),
                'body'    => http_build_query( $form, '', '&' ),
                'timeout' => 10,
            )
        );
        $key = $res['body']['access_token'] ?? null;
        if ( 200 !== $res['http'] || ! is_string( $key ) || 0 !== strpos( $key, 'qsk_' ) ) {
            return 'token';
        }
        Quardy_Settings::save_shop_key( $key );
        $connection = ( new Quardy_Api( $this->transport ) )->connection();
        if ( 200 === $connection['http'] && is_array( $connection['body'] ) ) {
            Quardy_Settings::cache_connection( $connection['body'] );
        }
        return null;
    }

    /**
     * Client gardé pour cette base et cette adresse de retour, null sinon : un client_id est scellé par le serveur
     * qui l'a émis (dev ou prod, clé de signature), il ne vaut rien ailleurs.
     */
    private function stored_client( string $base ): ?array {
        $client = get_option( Quardy_Settings::CLIENT_OPTION );
        if ( ! is_array( $client ) || ( $client['base'] ?? '' ) !== $base || ( $client['redirect_uri'] ?? '' ) !== $this->redirect_uri ) {
            return null;
        }
        if ( ! is_string( $client['client_id'] ?? null ) || '' === $client['client_id'] ) {
            return null;
        }
        return $client;
    }

    /**
     * client_id enregistré pour cette base et cette adresse de retour ; l'enregistre (POST /register) si besoin.
     * « » en cas d'échec.
     */
    private function client_id( string $base ): string {
        $client = $this->stored_client( $base );
        if ( null !== $client ) {
            return $client['client_id'];
        }
        $res       = call_user_func(
            $this->transport,
            'POST',
            $base . '/register',
            array(
                'headers' => array( 'Content-Type' => 'application/json' ),
                'body'    => wp_json_encode(
                    array(
                        'client_name'                => 'Quardy for WooCommerce',
                        'redirect_uris'              => array( $this->redirect_uri ),
                        'token_endpoint_auth_method' => 'none',
                        'grant_types'                => array( 'authorization_code' ),
                        'response_types'             => array( 'code' ),
                    )
                ),
                'timeout' => 10,
            )
        );
        $client_id = $res['body']['client_id'] ?? null;
        if ( 201 !== $res['http'] || ! is_string( $client_id ) || '' === $client_id ) {
            return '';
        }
        update_option(
            Quardy_Settings::CLIENT_OPTION,
            array(
                'base'         => $base,
                'redirect_uri' => $this->redirect_uri,
                'client_id'    => $client_id,
            ),
            false
        );
        return $client_id;
    }

    /**
     * Demande gardée pour ce state et cet utilisateur, effacée dès qu'elle est lue (usage unique) ; null sinon.
     *
     * @param mixed $state   state du retour.
     * @param int   $user_id Utilisateur courant.
     */
    private function take_pending( $state, int $user_id ): ?array {
        if ( ! is_string( $state ) || 1 !== preg_match( self::STATE_FORMAT, $state ) ) {
            return null;
        }
        $pending = get_transient( self::PENDING_PREFIX . $state );
        if ( ! is_array( $pending ) || ( $pending['user'] ?? null ) !== $user_id ) {
            return null;
        }
        delete_transient( self::PENDING_PREFIX . $state );
        return $pending;
    }
}
