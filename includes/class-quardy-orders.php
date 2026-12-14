<?php
/**
 * Crédit de la carte à la commande payée, retrait au remboursement ou à l'annulation, en tâche de fond (Action Scheduler).
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Orders {

    const GROUP           = 'quardy';
    const CREDIT_HOOK     = 'quardy_credit_order';
    const REFUND_HOOK     = 'quardy_refund_order';
    const REFUND_WAIT     = 300;
    const AMOUNT          = '_quardy_amount_cents';
    const ATTEMPTS        = '_quardy_attempts';
    const REFUNDED        = '_quardy_refunded_cents';
    const REFUND_FULL     = '_quardy_refund_full';
    const REFUND_ATTEMPTS = '_quardy_refund_attempts';
    const SWEEP_LIMIT     = 50;
    const SWEEP_DAYS      = 30;

    /** @var Quardy_Api */
    private $api;

    /**
     * has_scheduled( hook, args, group ), enqueue( hook, args, group ), schedule( timestamp, hook, args, group ),
     * order( id ), price( amount, currency ), now(), find( wc_get_orders args ), paid_statuses().
     *
     * @var array
     */
    private $adapter;

    /**
     * @param Quardy_Api|null $api     Client de l'API.
     * @param array|null      $adapter Action Scheduler, commandes, prix et horloge ; par défaut ceux de WooCommerce.
     */
    public function __construct( ?Quardy_Api $api = null, ?array $adapter = null ) {
        $this->api     = $api ?? new Quardy_Api();
        $this->adapter = $adapter ?? array(
            'has_scheduled' => 'as_has_scheduled_action',
            'enqueue'       => 'as_enqueue_async_action',
            'schedule'      => 'as_schedule_single_action',
            'order'         => 'wc_get_order',
            'price'         => function ( float $amount, string $currency ): string {
                return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
            },
            'now'           => 'time',
            'find'          => 'wc_get_orders',
            'paid_statuses' => 'wc_get_is_paid_statuses',
        );
    }

    public function register(): void {
        add_action( 'woocommerce_payment_complete', array( $this, 'maybe_schedule_credit' ) );
        add_action( 'woocommerce_order_status_processing', array( $this, 'maybe_schedule_credit' ) );
        add_action( 'woocommerce_order_status_completed', array( $this, 'maybe_schedule_credit' ) );
        add_action( 'woocommerce_order_refunded', array( $this, 'maybe_schedule_refund' ) );
        add_action( 'woocommerce_order_status_cancelled', array( $this, 'maybe_schedule_refund' ) );
        add_action( 'woocommerce_order_status_refunded', array( $this, 'maybe_schedule_refund' ) );
        add_action( self::CREDIT_HOOK, array( $this, 'run_credit' ) );
        add_action( self::REFUND_HOOK, array( $this, 'run_refund' ) );
        // Une fois par heure au plus, après l'actualisation de la connexion (tâche dédupliquée du groupe quardy).
        add_action( Quardy_Connection::HOOK, array( $this, 'sweep' ), 20 );
    }

    /**
     * Rattrapage : commandes payées des 30 derniers jours restées pending sans crédit en file (tâche perdue, file vidée),
     * 50 au plus par passage ; Quardy répond « already » si le crédit était passé. meta_key / meta_value : lus par les
     * deux stockages des commandes (HPOS et articles), contrairement à meta_query.
     */
    public function sweep(): void {
        if ( ! Quardy_Checkout::is_active() ) {
            return;
        }
        $ids = $this->call(
            'find',
            array(
                'limit'        => self::SWEEP_LIMIT,
                'status'       => $this->call( 'paid_statuses' ),
                'date_created' => '>' . ( (int) $this->call( 'now' ) - self::SWEEP_DAYS * DAY_IN_SECONDS ),
                'meta_key'     => Quardy_Checkout::ORDER_STATE, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
                'meta_value'   => 'pending', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
                'orderby'      => 'date',
                'order'        => 'ASC',
                'return'       => 'ids',
            )
        );
        foreach ( is_array( $ids ) ? $ids : array() as $order_id ) {
            $this->maybe_schedule_credit( $order_id );
        }
    }

    /**
     * Commande avec un code en attente : une seule tâche de crédit en file à la fois. Commande laissée de côté (impayée à
     * l'heure du crédit) puis payée : de nouveau en attente.
     *
     * @param int $order_id Commande.
     */
    public function maybe_schedule_credit( $order_id ): void {
        $order = $this->order( $order_id );
        if ( null === $order || null !== Quardy_Settings::other_site() || '' === (string) $order->get_meta( Quardy_Checkout::ORDER_CODE ) ) {
            return;
        }
        if ( 'skipped' === $order->get_meta( Quardy_Checkout::ORDER_STATE ) && $order->is_paid() ) {
            $order->update_meta_data( Quardy_Checkout::ORDER_STATE, 'pending' );
            $order->save();
        }
        if ( 'pending' !== $order->get_meta( Quardy_Checkout::ORDER_STATE ) || $this->scheduled( self::CREDIT_HOOK, $order_id ) ) {
            return;
        }
        $this->call( 'enqueue', self::CREDIT_HOOK, $this->args( $order_id ), self::GROUP );
    }

    /**
     * Commande créditée : retrait tout de suite ; crédit encore en attente : retrait dans 5 minutes ; sinon rien.
     *
     * @param int $order_id Commande.
     */
    public function maybe_schedule_refund( $order_id ): void {
        $order = $this->order( $order_id );
        if ( null === $order || null !== Quardy_Settings::other_site() || $this->scheduled( self::REFUND_HOOK, $order_id ) ) {
            return;
        }
        $state = $order->get_meta( Quardy_Checkout::ORDER_STATE );
        if ( 'pending' === $state ) {
            $this->schedule( self::REFUND_WAIT, self::REFUND_HOOK, $order_id );
            return;
        }
        if ( ! in_array( $state, array( 'credited', 'already' ), true ) ) {
            return;
        }
        $this->call( 'enqueue', self::REFUND_HOOK, $this->args( $order_id ), self::GROUP );
    }

    /**
     * Tâche de crédit : rien pour une commande plus payée, sinon POST /orders et suite de la réponse. Rien depuis une
     * autre adresse que celle du site connecté (copie) : la commande reste pending.
     *
     * @param int $order_id Commande.
     */
    public function run_credit( $order_id ): void {
        $order = $this->order( $order_id );
        if ( null === $order || null !== Quardy_Settings::other_site() || 'pending' !== $order->get_meta( Quardy_Checkout::ORDER_STATE ) ) {
            return;
        }
        $code = Quardy_Card_Code::normalize( $order->get_meta( Quardy_Checkout::ORDER_CODE ) );
        if ( null === $code ) {
            return;
        }
        if ( ! $order->is_paid() ) {
            $order->update_meta_data( Quardy_Checkout::ORDER_STATE, 'skipped' );
            $order->save();
            return;
        }
        $lines = array();
        foreach ( $order->get_items( 'line_item' ) as $item ) {
            $lines[] = array( $item->get_total(), $item->get_total_tax() );
        }
        $amount = Quardy_Amounts::order_cents( $lines );
        $order->update_meta_data( self::AMOUNT, $amount );
        $paid     = $order->get_date_paid();
        $currency = (string) $order->get_currency();
        $response = $this->api->credit_order(
            array(
                'orderId'     => (string) $order->get_id(),
                'orderNumber' => (string) $order->get_order_number(),
                'code'        => $code,
                'amountCents' => $amount,
                'currency'    => $currency,
                'paidAt'      => $paid ? $paid->format( DATE_ATOM ) : gmdate( DATE_ATOM, (int) $this->call( 'now' ) ),
            )
        );
        $price   = function ( float $value ) use ( $currency ): string {
            return (string) $this->call( 'price', $value, $currency );
        };
        $outcome = Quardy_Outcomes::credit( $response['http'], $response['body'], (string) Quardy_Card_Code::format( $code ), $price );
        if ( 'retry' === $outcome['next'] ) {
            $this->retry( $order, self::ATTEMPTS, self::CREDIT_HOOK, array( 'Quardy_Outcomes', 'abandoned_credit' ), 'failed' );
            return;
        }
        $this->finish( $order, $outcome );
        $order->update_meta_data( Quardy_Checkout::ORDER_STATE, $outcome['state'] );
        $order->save();
    }

    /**
     * Tâche de retrait : cumul remboursé envoyé s'il a avancé ; après une réponse, la commande est relue et la tâche
     * replanifiée si un remboursement ou une annulation est arrivé pendant l'appel (déclencheur ignoré : tâche en cours).
     *
     * @param int $order_id Commande.
     */
    public function run_refund( $order_id ): void {
        $order = $this->order( $order_id );
        if ( null === $order || null !== Quardy_Settings::other_site() ) {
            return;
        }
        $state = $order->get_meta( Quardy_Checkout::ORDER_STATE );
        if ( 'pending' === $state ) {
            $this->wait_for_credit( $order );
            return;
        }
        if ( ! in_array( $state, array( 'credited', 'already' ), true ) ) {
            return;
        }
        $due = $this->refund_due( $order );
        if ( null === $due ) {
            return;
        }
        list( $refunded, $full ) = $due;
        $response = $this->api->refund_order( (string) $order->get_id(), $refunded, $full );
        $outcome  = Quardy_Outcomes::refund( $response['http'], $response['body'] );
        if ( 'retry' === $outcome['next'] ) {
            $this->retry( $order, self::REFUND_ATTEMPTS, self::REFUND_HOOK, array( 'Quardy_Outcomes', 'abandoned_refund' ), null );
            return;
        }
        $this->finish( $order, $outcome );
        $order->delete_meta_data( self::REFUND_ATTEMPTS );
        if ( 'done' !== $outcome['next'] ) {
            $order->save();
            return;
        }
        $was_full = '1' === (string) $order->get_meta( self::REFUND_FULL );
        $order->update_meta_data( self::REFUNDED, $refunded );
        $order->update_meta_data( self::REFUND_FULL, $full || $was_full ? '1' : '0' );
        $order->save();
        $fresh = $this->order( $order_id );
        if ( null === $fresh || null === $this->refund_due( $fresh ) ) {
            return;
        }
        $this->call( 'enqueue', self::REFUND_HOOK, $this->args( $order_id ), self::GROUP );
    }

    /**
     * [ cumul, full ] à envoyer : tout le crédit à l'annulation ou au remboursement total, sinon les remboursements ;
     * null si le cumul n'a pas grandi depuis le dernier envoi accepté et que le total n'est pas nouveau.
     *
     * @param WC_Order $order Commande.
     */
    private function refund_due( $order ): ?array {
        $credited = (int) $order->get_meta( self::AMOUNT );
        $full     = in_array( $order->get_status(), array( 'cancelled', 'refunded' ), true );
        $refunded = $full ? $credited : Quardy_Amounts::refunded_cents( $this->refunds( $order ), $credited, (float) $order->get_total() );
        $was_full = '1' === (string) $order->get_meta( self::REFUND_FULL );
        if ( $refunded <= (int) $order->get_meta( self::REFUNDED ) && ( ! $full || $was_full ) ) {
            return null;
        }
        return array( $refunded, $full );
    }

    /**
     * Crédit pas encore réglé : le retrait attend 5 minutes de plus. Commande payée sans crédit en file (tâche de crédit
     * interrompue avant d'enregistrer la réponse) : le crédit repart (Quardy répond « already » s'il était passé).
     * Ni payée ni en file : rien ne sera crédité, rien à retirer.
     *
     * @param WC_Order $order Commande.
     */
    private function wait_for_credit( $order ): void {
        $order_id = $order->get_id();
        if ( $order->is_paid() ) {
            $this->maybe_schedule_credit( $order_id );
        }
        if ( ! $this->scheduled( self::CREDIT_HOOK, $order_id ) ) {
            return;
        }
        $this->schedule( self::REFUND_WAIT, self::REFUND_HOOK, $order_id );
    }

    /**
     * Remboursements de la commande pour Quardy_Amounts::refunded_cents (valeurs absolues).
     *
     * @param WC_Order $order Commande.
     */
    private function refunds( $order ): array {
        $refunds = array();
        foreach ( $order->get_refunds() as $refund ) {
            $lines = array();
            foreach ( $refund->get_items( 'line_item' ) as $item ) {
                $lines[] = array( abs( (float) $item->get_total() ), abs( (float) $item->get_total_tax() ) );
            }
            $refunds[] = array(
                'has_items'     => count( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) ) > 0,
                'product_lines' => $lines,
                'amount'        => abs( (float) $refund->get_amount() ),
            );
        }
        return $refunds;
    }

    /**
     * Tentative suivante au délai de Quardy_Retry, ou abandon avec une note (et l'état $failed s'il est donné).
     *
     * @param WC_Order    $order  Commande.
     * @param string      $meta   Méta du compteur de tentatives.
     * @param string      $hook   Tâche à replanifier.
     * @param callable    $note   Note d'abandon, selon le nombre de tentatives.
     * @param string|null $failed État posé à l'abandon.
     */
    private function retry( $order, string $meta, string $hook, callable $note, ?string $failed ): void {
        $attempts = (int) $order->get_meta( $meta ) + 1;
        $delay    = Quardy_Retry::delay( $attempts );
        if ( null !== $delay ) {
            $order->update_meta_data( $meta, $attempts );
            $order->save();
            $this->schedule( $delay, $hook, $order->get_id() );
            return;
        }
        $order->add_order_note( $note( $attempts ), 0 );
        $order->delete_meta_data( $meta );
        if ( null !== $failed ) {
            $order->update_meta_data( Quardy_Checkout::ORDER_STATE, $failed );
        }
        $order->save();
    }

    /**
     * Note privée du résultat final ; sans accès, l'encart du panier se ferme aussi.
     *
     * @param WC_Order $order   Commande.
     * @param array    $outcome Résultat de Quardy_Outcomes.
     */
    private function finish( $order, array $outcome ): void {
        $order->add_order_note( $outcome['note'], 0 );
        if ( 'no_access' !== $outcome['state'] ) {
            return;
        }
        Quardy_Settings::cache_connection(
            array(
                'access' => false,
                'error'  => 'ESHOP_ACCESS_REQUIRED',
            )
        );
    }

    /**
     * @param int $order_id Commande.
     * @return WC_Order|null
     */
    private function order( $order_id ) {
        $order = $this->call( 'order', (int) $order_id );
        return $order ? $order : null;
    }

    private function scheduled( string $hook, $order_id ): bool {
        return (bool) $this->call( 'has_scheduled', $hook, $this->args( $order_id ), self::GROUP );
    }

    private function schedule( int $delay, string $hook, $order_id ): void {
        $this->call( 'schedule', (int) $this->call( 'now' ) + $delay, $hook, $this->args( $order_id ), self::GROUP );
    }

    private function args( $order_id ): array {
        return array( 'order_id' => (int) $order_id );
    }

    /**
     * @param string $name    Entrée de l'adaptateur.
     * @param mixed  ...$args Arguments.
     * @return mixed
     */
    private function call( string $name, ...$args ) {
        return call_user_func_array( $this->adapter[ $name ], $args );
    }
}
