<?php
/**
 * Code de carte du client : saisie, vérification auprès de Quardy, mémoire de session et du compte.
 * Aucun accès direct à WordPress : tout passe par les fonctions de $store.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Card_Field {

    /** @var Quardy_Api */
    private $api;

    /** @var array */
    private $store;

    /**
     * @param Quardy_Api $api   Client de l'API.
     * @param array      $store Fonctions get(), set( ?array ), user_id(), user_code( int ), save_user_code( int, ?string ),
     *                          customer_ip(), cart_cents(), currency().
     */
    public function __construct( Quardy_Api $api, array $store ) {
        $this->api   = $api;
        $this->store = $store;
    }

    /**
     * Saisie du client : retourne l'état de l'encart.
     */
    public function apply( string $raw ): array {
        $uid = (int) $this->store['user_id']();
        if ( '' === trim( $raw ) ) {
            $this->store['set']( null );
            if ( $uid > 0 ) {
                $this->store['save_user_code']( $uid, null );
            }
            return self::build( null, 'empty' );
        }
        $code = Quardy_Card_Code::normalize( $raw );
        if ( null === $code ) {
            return self::build( null, 'invalid' );
        }
        $result = $this->api->check_card(
            $code,
            (int) $this->store['cart_cents'](),
            (string) $this->store['currency'](),
            (string) $this->store['customer_ip']()
        );
        $state  = $this->state_from_result( $code, $result );
        // Carte inconnue : rien de gardé, la commande ne part pas avec un code que Quardy ne connaît pas.
        $this->store['set']( 'unknown' === $state['status'] ? null : $state );
        // Sur le compte : code reconnu, ou non vérifié faute de Quardy ; jamais un code que Quardy ne connaît pas.
        if ( $uid > 0 && in_array( $state['status'], array( 'recognized', 'unavailable' ), true ) ) {
            $this->store['save_user_code']( $uid, $code );
        }
        return $state;
    }

    /**
     * État courant : session, sinon code enregistré sur le compte (sans appel à Quardy).
     */
    public function state(): array {
        $session = $this->store['get']();
        if ( is_array( $session ) && isset( $session['status'] ) ) {
            return $session;
        }
        $uid = (int) $this->store['user_id']();
        if ( $uid <= 0 ) {
            return self::build( null, 'empty' );
        }
        $saved = Quardy_Card_Code::format( $this->store['user_code']( $uid ) );
        if ( null === $saved ) {
            return self::build( null, 'empty' );
        }
        return self::build( $saved, 'saved' );
    }

    /**
     * Code canonique à copier sur la commande : celui de la session, sinon celui enregistré sur le compte du client connecté.
     */
    public function code_for_order(): ?string {
        $session = $this->store['get']();
        if ( is_array( $session ) ) {
            return Quardy_Card_Code::normalize( $session['code'] ?? null );
        }
        $uid = (int) $this->store['user_id']();
        if ( $uid <= 0 ) {
            return null;
        }
        return Quardy_Card_Code::normalize( $this->store['user_code']( $uid ) );
    }

    /**
     * Vide la session (panier vidé : commande passée) ; le code du compte reste.
     */
    public function forget_session(): void {
        $this->store['set']( null );
    }

    private function state_from_result( string $code, array $result ): array {
        $display = Quardy_Card_Code::format( $code );
        $body    = $result['body'] ?? null;
        if ( 200 !== (int) $result['http'] || ! is_array( $body ) ) {
            return self::build( $display, 'unavailable' );
        }
        if ( 'recognized' === ( $body['status'] ?? null ) ) {
            return self::build(
                $display,
                'recognized',
                isset( $body['gain'] ) && is_array( $body['gain'] ) ? $body['gain'] : null,
                ! empty( $body['cardFull'] )
            );
        }
        if ( 'unknown' === ( $body['status'] ?? null ) ) {
            return self::build( $display, 'unknown' );
        }
        return self::build( $display, 'unavailable' );
    }

    private static function build( ?string $code, string $status, ?array $gain = null, bool $card_full = false ): array {
        return array(
            'code'     => $code,
            'status'   => $status,
            'gain'     => $gain,
            'cardFull' => $card_full,
        );
    }
}
