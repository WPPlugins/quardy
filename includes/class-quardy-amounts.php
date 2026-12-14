<?php
/**
 * Montants envoyés à Quardy, en centimes.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Amounts {

    public static function cents( float $amount ): int {
        return (int) round( $amount * 100 );
    }

    /**
     * Produits après remises, TTC, sans port : arrondi de la somme, pas de chaque ligne.
     *
     * @param array $lines Liste de [ total, tax ].
     */
    public static function order_cents( array $lines ): int {
        $sum = 0.0;
        foreach ( $lines as $line ) {
            $sum += (float) $line[0] + (float) $line[1];
        }
        return self::cents( $sum );
    }

    /**
     * Centimes à retirer du crédit : lignes produits des remboursements avec articles,
     * prorata du montant pour un remboursement sans article, cumul borné au crédit.
     *
     * @param array $refunds        Liste de [ has_items, product_lines, amount ] (valeurs absolues).
     * @param int   $credited_cents Centimes crédités.
     * @param float $order_total    Total de la commande.
     */
    public static function refunded_cents( array $refunds, int $credited_cents, float $order_total ): int {
        $sum = 0;
        foreach ( $refunds as $refund ) {
            if ( $refund['has_items'] ) {
                $sum += self::order_cents( $refund['product_lines'] );
                continue;
            }
            if ( $order_total <= 0 ) {
                continue;
            }
            $sum += (int) round( (float) $refund['amount'] * $credited_cents / $order_total );
        }
        return min( $sum, $credited_cents );
    }
}
