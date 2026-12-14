<?php
/**
 * Texte suggéré pour la politique de confidentialité du site (Réglages > Confidentialité).
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Privacy {

    const TERMS_URL   = 'https://quardy.app/cgu';
    const PRIVACY_URL = 'https://quardy.app/privacy';

    public function register() {
        add_action( 'admin_init', array( $this, 'add_content' ) );
    }

    public function add_content() {
        if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
            return;
        }
        wp_add_privacy_policy_content( __( 'Quardy', 'quardy' ), $this->content() );
    }

    /**
     * Même liste que la section « External services » du readme.txt.
     */
    public function content(): string {
        $html  = '<h2>' . esc_html__( 'Quardy loyalty card', 'quardy' ) . '</h2>';
        $html .= '<p class="privacy-policy-tutorial">' . esc_html__( 'Suggested text. Adapt it to your shop.', 'quardy' ) . '</p>';
        $html .= '<p>' . esc_html__( 'If you have a Quardy loyalty card, you can enter its code when you order. We then send the following to Quardy, which runs our loyalty program:', 'quardy' ) . '</p>';
        $html .= '<ul>';
        $html .= '<li>' . esc_html__( 'when an order is paid: your card code, the amount, the currency, the order id and number, and the payment date;', 'quardy' ) . '</li>';
        $html .= '<li>' . esc_html__( 'when an order is refunded or cancelled: the order id, the total refunded amount and whether the whole order is refunded or cancelled;', 'quardy' ) . '</li>';
        $html .= '<li>' . esc_html__( 'when you type your card code: the code, the cart amount, the currency and your IP address, which Quardy uses only to limit the number of attempts.', 'quardy' ) . '</li>';
        $html .= '</ul>';
        $html .= '<p>' . esc_html__( 'Your name, email address, postal address and phone number are not sent to Quardy.', 'quardy' ) . '</p>';
        $html .= '<p>' . sprintf(
            /* translators: 1: link to Quardy's terms of use, 2: link to Quardy's privacy policy. */
            esc_html__( 'Quardy terms of use: %1$s. Quardy privacy policy: %2$s.', 'quardy' ),
            esc_html( self::TERMS_URL ),
            esc_html( self::PRIVACY_URL )
        ) . '</p>';
        return $html;
    }
}
