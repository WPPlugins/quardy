<?php
/**
 * Client de l'API Quardy /shop/v1.
 *
 * Chaque méthode rend [ 'http' => int, 'body' => ?array ] ; http vaut 0 sur erreur réseau.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Api {

    const ORDER_FIELDS = array( 'orderId', 'orderNumber', 'code', 'amountCents', 'currency', 'paidAt' );

    /**
     * Fonction( string $method, string $url, array $args ): array{ http: int, body: ?array }.
     *
     * @var callable
     */
    private $transport;

    /**
     * @param callable|null $transport Transport de test ; par défaut Quardy_Api::wp_transport.
     */
    public function __construct( ?callable $transport = null ) {
        $this->transport = $transport ?? array( self::class, 'wp_transport' );
    }

    /**
     * Transport par défaut (wp_remote_request), réutilisable hors /shop/v1 : n'ajoute aucun en-tête.
     *
     * @param string $method GET, POST, DELETE.
     * @param string $url    Adresse complète.
     * @param array  $args   headers, body (texte), timeout (secondes).
     */
    public static function wp_transport( string $method, string $url, array $args ): array {
        $response = wp_remote_request( $url, array_merge( $args, array( 'method' => $method ) ) );
        if ( is_wp_error( $response ) ) {
            return array(
                'http' => 0,
                'body' => null,
            );
        }
        $body = json_decode( (string) wp_remote_retrieve_body( $response ), true );
        return array(
            'http' => (int) wp_remote_retrieve_response_code( $response ),
            'body' => is_array( $body ) ? $body : null,
        );
    }

    public function connection(): array {
        return $this->request( 'GET', '/connection', null, 5 );
    }

    public function check_card( string $code, int $amount_cents, string $currency, string $customer_ip ): array {
        return $this->request(
            'POST',
            '/cards/check',
            array(
                'code'        => $code,
                'amountCents' => $amount_cents,
                'currency'    => $currency,
                'customerIp'  => $customer_ip,
            ),
            3
        );
    }

    /**
     * @param array $payload orderId, orderNumber, code, amountCents, currency, paidAt (le reste est retiré).
     */
    public function credit_order( array $payload ): array {
        $body = array_intersect_key( $payload, array_flip( self::ORDER_FIELDS ) );
        return $this->request( 'POST', '/orders', $body, 10 );
    }

    /**
     * @param string $order_id       Identifiant de la commande.
     * @param int    $refunded_cents Cumul remboursé, en centièmes.
     * @param bool   $full           Annulation ou remboursement total.
     */
    public function refund_order( string $order_id, int $refunded_cents, bool $full ): array {
        return $this->request(
            'POST',
            '/orders/' . rawurlencode( $order_id ) . '/refund',
            array(
                'refundedCents' => $refunded_cents,
                'full'          => $full,
            ),
            10
        );
    }

    public function disconnect(): array {
        return $this->request( 'DELETE', '/connection', null, 5 );
    }

    /**
     * @param string     $method  Verbe HTTP.
     * @param string     $path    Chemin sous /shop/v1.
     * @param array|null $body    Corps JSON, null sans corps.
     * @param int        $timeout Délai en secondes.
     */
    private function request( string $method, string $path, ?array $body, int $timeout ): array {
        $key = Quardy_Settings::shop_key();
        if ( '' === $key ) {
            return array(
                'http' => 401,
                'body' => array( 'error' => 'INVALID_KEY' ),
            );
        }
        $args = array(
            'headers' => array(
                'Authorization' => 'Bearer ' . $key,
                'Content-Type'  => 'application/json',
                'User-Agent'    => 'Quardy-WooCommerce/' . QUARDY_VERSION,
            ),
            'timeout' => $timeout,
        );
        if ( null !== $body ) {
            $args['body'] = wp_json_encode( $body );
        }
        return call_user_func( $this->transport, $method, Quardy_Settings::api_base() . '/shop/v1' . $path, $args );
    }
}
