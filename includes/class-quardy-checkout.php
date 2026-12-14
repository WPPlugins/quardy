<?php
/**
 * Branchements WooCommerce du code de carte : session, compte client, commande (classique et blocs), admin.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Checkout {

    const SESSION_KEY = 'quardy_card';
    const USER_META   = 'quardy_card_code';
    const ORDER_CODE  = '_quardy_code';
    const ORDER_STATE = '_quardy_state';

    /** @var Quardy_Card_Field|null */
    private $field;

    public function __construct( ?Quardy_Card_Field $field = null ) {
        $this->field = $field;
    }

    public function register(): void {
        add_action( 'woocommerce_checkout_create_order', array( $this, 'copy_to_order' ) );
        add_action( 'woocommerce_store_api_checkout_update_order_meta', array( $this, 'copy_to_order' ) );
        add_action( 'woocommerce_cart_emptied', array( $this, 'clear_session' ) );
        add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin_order' ) );
    }

    /**
     * Le code n'est actif que pour un site connecté (clé présente), à l'adresse de la connexion, dont le dernier état connu
     * ouvre l'accès à la boutique en ligne.
     */
    public static function is_active(): bool {
        if ( '' === Quardy_Settings::shop_key() || null !== Quardy_Settings::other_site() ) {
            return false;
        }
        $connection = Quardy_Settings::connection();
        return is_array( $connection ) && ! empty( $connection['access'] );
    }

    /**
     * Champ de code lié à la session WooCommerce (créé à la demande).
     */
    public function field(): Quardy_Card_Field {
        if ( null === $this->field ) {
            $this->field = new Quardy_Card_Field( new Quardy_Api(), $this->store() );
        }
        return $this->field;
    }

    /**
     * Copie le code de la session sur la commande en cours de création ou de mise à jour. La session reste : ce crochet
     * part aussi pour la commande brouillon des blocs et pour une commande reprise après un paiement refusé ; elle se
     * vide quand le panier est vidé (commande passée). Code retiré depuis : méta d'une commande encore pending effacées.
     *
     * @param WC_Order $order Commande.
     */
    public function copy_to_order( $order ): void {
        if ( ! self::is_active() ) {
            return;
        }
        $code = $this->field()->code_for_order();
        if ( null !== $code ) {
            $order->update_meta_data( self::ORDER_CODE, $code );
            $order->update_meta_data( self::ORDER_STATE, 'pending' );
            return;
        }
        if ( 'pending' !== $order->get_meta( self::ORDER_STATE ) ) {
            return;
        }
        $order->delete_meta_data( self::ORDER_CODE );
        $order->delete_meta_data( self::ORDER_STATE );
    }

    /**
     * Panier vidé (commande passée, ou vidé par le client) : le code de la session est oublié ; celui du compte reste.
     */
    public function clear_session(): void {
        $this->field()->forget_session();
    }

    /**
     * « Code de carte Quardy : XXXX-XXXX · libellé de l'état » dans la commande, en admin.
     *
     * @param WC_Order $order Commande.
     */
    public function render_admin_order( $order ): void {
        $code = Quardy_Card_Code::format( $order->get_meta( self::ORDER_CODE ) );
        if ( null === $code ) {
            return;
        }
        $state = Quardy_Outcomes::label( (string) $order->get_meta( self::ORDER_STATE ) );
        echo '<p><strong>' . esc_html__( 'Quardy card code:', 'quardy' ) . '</strong> '
            . esc_html( $code . ( '' === $state ? '' : ' · ' . $state ) ) . '</p>';
    }

    /**
     * Accès réel à WooCommerce pour Quardy_Card_Field.
     */
    private function store(): array {
        return array(
            'get'            => function () {
                $state = WC()->session ? WC()->session->get( self::SESSION_KEY ) : null;
                return is_array( $state ) ? $state : null;
            },
            'set'            => function ( $state ) {
                if ( ! WC()->session ) {
                    return;
                }
                WC()->session->set( self::SESSION_KEY, $state );
            },
            'user_id'        => function () {
                return (int) get_current_user_id();
            },
            'user_code'      => function ( $uid ) {
                $code = get_user_meta( $uid, self::USER_META, true );
                return is_string( $code ) && '' !== $code ? $code : null;
            },
            'save_user_code' => function ( $uid, $code ) {
                if ( null === $code ) {
                    delete_user_meta( $uid, self::USER_META );
                    return;
                }
                update_user_meta( $uid, self::USER_META, $code );
            },
            'customer_ip'    => function () {
                return (string) WC_Geolocation::get_ip_address();
            },
            'cart_cents'     => function () {
                $lines = array();
                foreach ( WC()->cart ? WC()->cart->get_cart() : array() as $item ) {
                    $lines[] = array( $item['line_total'] ?? 0, $item['line_tax'] ?? 0 );
                }
                return Quardy_Amounts::order_cents( $lines );
            },
            'currency'       => function () {
                return (string) get_woocommerce_currency();
            },
        );
    }
}
