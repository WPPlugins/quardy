<?php
/**
 * Réponse de l'API au crédit ou au remboursement d'une commande → suite, état et note privée.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Outcomes {

    const CREDIT_STATUSES = array( 'credited', 'already', 'unknown_card', 'card_full', 'currency_mismatch', 'refused' );
    const REFUND_STATUSES = array( 'adjusted', 'nothing', 'unknown_order' );

    /**
     * Suite d'un POST /orders : done (réponse définitive), retry (réseau, 429, 5xx, réponse illisible) ou stop (erreur définitive).
     *
     * @param int        $http  Code HTTP, 0 sur erreur réseau.
     * @param array|null $body  Corps de la réponse.
     * @param string     $code  Code de carte affiché (XXXX-XXXX).
     * @param callable   $price Formate un montant de la devise de la commande.
     * @return array{next: string, state: string, note: string}
     */
    public static function credit( int $http, ?array $body, string $code, callable $price ): array {
        $status = self::status( $http, $body, self::CREDIT_STATUSES );
        if ( null === $status ) {
            return self::error( $http, __( 'Quardy: order rejected as invalid; nothing credited', 'quardy' ) );
        }
        return self::outcome( 'done', $status, self::credit_note( $status, $body, $code, $price ) );
    }

    /**
     * Suite d'un POST /orders/{orderId}/refund, mêmes règles d'erreur que le crédit.
     *
     * @param int        $http Code HTTP, 0 sur erreur réseau.
     * @param array|null $body Corps de la réponse.
     * @return array{next: string, state: string, note: string}
     */
    public static function refund( int $http, ?array $body ): array {
        $status = self::status( $http, $body, self::REFUND_STATUSES );
        if ( null === $status ) {
            return self::error( $http, __( 'Quardy: refund rejected as invalid; nothing removed from the card', 'quardy' ) );
        }
        $notes = array(
            'adjusted'      => __( 'Quardy: refund applied to the card', 'quardy' ),
            'nothing'       => __( 'Quardy: refund, nothing left to remove from the card', 'quardy' ),
            'unknown_order' => __( 'Quardy: order unknown to Quardy, nothing removed', 'quardy' ),
        );
        return self::outcome( 'done', $status, $notes[ $status ] );
    }

    public static function abandoned_credit( int $attempts ): string {
        /* translators: %d: number of attempts. */
        return sprintf( __( 'Quardy: unreachable, credit abandoned after %d attempts', 'quardy' ), $attempts );
    }

    public static function abandoned_refund( int $attempts ): string {
        /* translators: %d: number of attempts. */
        return sprintf( __( 'Quardy: unreachable, refund abandoned after %d attempts', 'quardy' ), $attempts );
    }

    /**
     * Libellé court d'un état _quardy_state, affiché dans la commande en admin ; « » pour un état inconnu.
     */
    public static function label( string $state ): string {
        $labels = array(
            'pending'           => __( 'waiting to be credited', 'quardy' ),
            'credited'          => __( 'credited', 'quardy' ),
            'already'           => __( 'already credited', 'quardy' ),
            'unknown_card'      => __( 'card not recognized', 'quardy' ),
            'card_full'         => __( 'card full, nothing credited', 'quardy' ),
            'currency_mismatch' => __( 'other currency, nothing credited', 'quardy' ),
            'refused'           => __( 'refused, nothing credited', 'quardy' ),
            'disconnected'      => __( 'site disconnected, nothing credited', 'quardy' ),
            'no_access'         => __( 'online shop not enabled, nothing credited', 'quardy' ),
            'invalid'           => __( 'rejected as invalid, nothing credited', 'quardy' ),
            'failed'            => __( 'Quardy unreachable, nothing credited', 'quardy' ),
            'skipped'           => __( 'order not paid, nothing credited', 'quardy' ),
        );
        return $labels[ $state ] ?? '';
    }

    /**
     * Statut d'une réponse 200 s'il fait partie des statuts attendus, null sinon.
     */
    private static function status( int $http, ?array $body, array $allowed ): ?string {
        $status = $body['status'] ?? null;
        if ( 200 !== $http || ! in_array( $status, $allowed, true ) ) {
            return null;
        }
        return $status;
    }

    /**
     * 401, 403 et 400 sont définitifs ; réseau, 429, 5xx et 200 illisible se retentent.
     *
     * @param int    $http    Code HTTP.
     * @param string $invalid Note d'une requête rejetée comme invalide (crédit ou remboursement).
     */
    private static function error( int $http, string $invalid ): array {
        if ( 401 === $http ) {
            return self::outcome( 'stop', 'disconnected', __( 'Quardy: this site is no longer connected; reconnect it in WooCommerce > Quardy', 'quardy' ) );
        }
        if ( 403 === $http ) {
            return self::outcome( 'stop', 'no_access', __( 'Quardy: the online shop is not enabled for this business', 'quardy' ) );
        }
        if ( Quardy_Retry::should_retry( $http ) || 200 === $http ) {
            return self::outcome( 'retry', 'pending', '' );
        }
        return self::outcome( 'stop', 'invalid', $invalid );
    }

    private static function credit_note( string $status, ?array $body, string $code, callable $price ): string {
        if ( 'credited' === $status ) {
            $gain = Quardy_Frontend::gain( is_array( $body['gain'] ?? null ) ? $body['gain'] : array(), $price );
            if ( '' === $gain ) {
                /* translators: %s: card code, e.g. ABCD-EFGH. */
                return sprintf( __( 'Quardy: card %s credited', 'quardy' ), $code );
            }
            /* translators: 1: what the order earned, e.g. "+1 stamp"; 2: card code, e.g. ABCD-EFGH. */
            return sprintf( __( 'Quardy: %1$s credited to card %2$s', 'quardy' ), $gain, $code );
        }
        if ( 'refused' === $status ) {
            /* translators: %s: reason of the refusal, e.g. "amount too high". */
            return sprintf( __( 'Quardy: refused (%s); nothing credited', 'quardy' ), self::reason( $body['reason'] ?? null ) );
        }
        $notes = array(
            'already'           => __( 'Quardy: this order was already credited', 'quardy' ),
            'unknown_card'      => __( 'Quardy: card code not recognized, nothing credited', 'quardy' ),
            'card_full'         => __( 'Quardy: card full, reward to collect in store; nothing credited', 'quardy' ),
            'currency_mismatch' => __( 'Quardy: the order currency is not the business currency; nothing credited', 'quardy' ),
        );
        return $notes[ $status ];
    }

    /**
     * Raison d'un refus en clair ; une raison inconnue reste telle quelle.
     *
     * @param mixed $reason Champ reason de la réponse.
     */
    private static function reason( $reason ): string {
        $reasons = array(
            'location_closed'  => __( 'location closed', 'quardy' ),
            'amount_too_high'  => __( 'amount too high', 'quardy' ),
            'card_daily_limit' => __( 'daily limit of online orders reached for this card', 'quardy' ),
            'not_creditable'   => __( 'order too small to be credited', 'quardy' ),
        );
        if ( ! is_string( $reason ) ) {
            return '';
        }
        return $reasons[ $reason ] ?? $reason;
    }

    private static function outcome( string $next, string $state, string $note ): array {
        return array(
            'next'  => $next,
            'state' => $state,
            'note'  => $note,
        );
    }
}
