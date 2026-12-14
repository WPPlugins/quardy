<?php
/**
 * Plugin Name:       Quardy
 * Plugin URI:        https://quardy.app/en/guides/link-online-shop-loyalty-card/
 * Description:       Credits your customers' Quardy loyalty cards for every paid order of your online shop.
 * Version:           1.0.3
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Quardy
 * Author URI:        https://quardy.app
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       quardy
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 */

defined( 'ABSPATH' ) || exit;

define( 'QUARDY_VERSION', '1.0.3' );
define( 'QUARDY_FILE', __FILE__ );

foreach ( glob( __DIR__ . '/includes/*.php' ) as $quardy_include ) {
    require_once $quardy_include;
}

/**
 * Version d'un fichier de assets/ pour son adresse (?ver=) : version du plugin et date du fichier, pour qu'un navigateur
 * ou un cache ne resserve jamais l'ancien fichier après une mise à jour, même à numéro de version égal.
 *
 * @param string $file Fichier de assets/, ex. « quardy.css ».
 */
function quardy_asset_version( $file ) {
    $path = __DIR__ . '/assets/' . $file;
    return file_exists( $path ) ? QUARDY_VERSION . '.' . filemtime( $path ) : QUARDY_VERSION;
}

/**
 * Notice d'admin quand WooCommerce est absent, sur l'écran Extensions seulement (règle 11 de wordpress.org : pas
 * d'avis sur tout le tableau de bord). Les traductions viennent de translate.wordpress.org, chargées par WordPress.
 */
function quardy_missing_woocommerce_notice() {
    if ( ! current_user_can( 'activate_plugins' ) ) {
        return;
    }
    $screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
    if ( null === $screen || 'plugins' !== $screen->id ) {
        return;
    }
    echo '<div class="notice notice-warning"><p>'
        . esc_html__( 'Quardy needs WooCommerce to work. Install and activate WooCommerce to link your shop to Quardy.', 'quardy' )
        . '</p></div>';
}

/**
 * Compatibilité HPOS et blocs Panier / Commande.
 */
function quardy_declare_compatibility() {
    if ( ! class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        return;
    }
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', QUARDY_FILE, true );
    \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', QUARDY_FILE, true );
}

/**
 * Point d'entrée : rien ne s'accroche sans WooCommerce.
 */
function quardy_boot() {
    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', 'quardy_missing_woocommerce_notice' );
        return;
    }
    $checkout = new Quardy_Checkout();
    $checkout->register();
    ( new Quardy_Frontend( $checkout ) )->register();
    ( new Quardy_Orders() )->register();
    ( new Quardy_Connection() )->register();
    if ( is_admin() ) {
        ( new Quardy_Admin() )->register();
        ( new Quardy_Privacy() )->register();
    }
}

add_action( 'before_woocommerce_init', 'quardy_declare_compatibility' );
add_action( 'plugins_loaded', 'quardy_boot' );
