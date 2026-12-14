<?php
/**
 * Désinstallation : efface la connexion à Quardy et les tâches en attente.
 * Les méta des commandes et des clients (code de carte, état du crédit) restent : ce sont les données du commerçant.
 *
 * @package quardy
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'quardy_shop_key' );
delete_option( 'quardy_oauth_client' );
delete_option( 'quardy_allow_signup' );
delete_option( 'quardy_connection' );

// Action Scheduler n'existe que si WooCommerce est actif au moment de la désinstallation. Tout le groupe, sans nom de
// tâche : avec un nom, Action Scheduler compare aussi les arguments et laisserait les tâches { order_id }.
if ( function_exists( 'as_unschedule_all_actions' ) ) {
    as_unschedule_all_actions( '', array(), 'quardy' );
}
