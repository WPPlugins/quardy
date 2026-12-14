<?php
/**
 * Écran WooCommerce > Quardy : connexion du site, état de la connexion, déconnexion.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Admin {

    const PAGE       = 'quardy';
    const CAPABILITY = 'manage_woocommerce';

    /**
     * État lu à l'affichage : none, ok, revoked, access, unreachable.
     *
     * @var string
     */
    private $status = 'none';

    public function register(): void {
        add_action( 'admin_menu', array( $this, 'add_menu' ), 60 );
        add_action( 'admin_post_quardy_connect', array( $this, 'connect' ) );
        add_action( 'admin_post_quardy_disconnect', array( $this, 'disconnect' ) );
        add_action( 'admin_post_quardy_save_options', array( $this, 'save_options' ) );
        add_filter( 'removable_query_args', array( $this, 'removable_query_args' ) );
        add_action( 'admin_notices', array( $this, 'domain_notice' ) );
        add_filter( 'plugin_action_links_' . plugin_basename( QUARDY_FILE ), array( $this, 'action_links' ) );
    }

    /**
     * Lien « Settings » devant « Deactivate » dans la liste des extensions, comme WooCommerce.
     *
     * @param string[] $links Liens de la ligne de l'extension.
     * @return string[]
     */
    public function action_links( $links ): array {
        $links = is_array( $links ) ? $links : array();
        if ( ! current_user_can( self::CAPABILITY ) ) {
            return $links;
        }
        $url = admin_url( 'admin.php?page=' . self::PAGE );
        return array_merge(
            array( 'settings' => '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'quardy' ) . '</a>' ),
            $links
        );
    }

    /**
     * Site copié ou déplacé (adresse différente de celle de la connexion) : notice sur les écrans WooCommerce et Quardy.
     */
    public function domain_notice(): void {
        $domain = Quardy_Settings::other_site();
        if ( null === $domain || ! current_user_can( self::CAPABILITY ) ) {
            return;
        }
        $screen = get_current_screen();
        $ids    = function_exists( 'wc_get_screen_ids' ) ? wc_get_screen_ids() : array();
        if ( null === $screen || ( 'woocommerce_page_' . self::PAGE !== $screen->id && ! in_array( $screen->id, $ids, true ) ) ) {
            return;
        }
        /* translators: %s: address of the connected site, e.g. shop.example.com */
        $message = sprintf( __( "This site's address differs from the connected site (%s). Reconnect or disconnect it in WooCommerce > Quardy.", 'quardy' ), $domain );
        echo '<div class="notice notice-warning"><p>' . esc_html( $message ) . '</p></div>';
    }

    /**
     * Oublie la connexion ; DELETE /connection seulement depuis l'adresse du site connecté : une copie a la même clé, la
     * révoquer couperait le site d'origine.
     *
     * @param Quardy_Api $api Client de l'API.
     */
    public static function forget( Quardy_Api $api ): void {
        if ( null === Quardy_Settings::other_site() ) {
            $api->disconnect();
        }
        Quardy_Settings::forget_connection();
    }

    public function add_menu(): void {
        $hook = add_submenu_page(
            'woocommerce',
            __( 'Quardy', 'quardy' ),
            __( 'Quardy', 'quardy' ),
            self::CAPABILITY,
            self::PAGE,
            array( $this, 'render' )
        );
        if ( false === $hook ) {
            return;
        }
        add_action( 'load-' . $hook, array( $this, 'load' ) );
    }

    /**
     * @param string[] $args Paramètres retirés de l'adresse affichée après chargement.
     */
    public function removable_query_args( $args ) {
        $args[] = 'quardy_notice';
        $args[] = 'quardy_error';
        return $args;
    }

    /**
     * Avant l'affichage : retour de Quardy, puis état de la connexion relu à chaque visite.
     */
    public function load(): void {
        $this->require_capability();
        // Retour OAuth : le state (aléatoire, lié à l'utilisateur, à usage unique, 10 min) tient lieu de nonce.
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( isset( $_GET['state'] ) || isset( $_GET['code'] ) || isset( $_GET['error'] ) ) {
            $this->finish_connect();
        }
        $this->refresh();
        wp_enqueue_style( 'quardy-admin', plugins_url( 'assets/admin.css', QUARDY_FILE ), array(), quardy_asset_version( 'admin.css' ) );
    }

    public function connect(): void {
        $this->require_capability();
        check_admin_referer( 'quardy_connect' );
        $url = $this->connector()->start_connect( get_current_user_id() );
        if ( is_wp_error( $url ) ) {
            $this->back( array( 'quardy_error' => $url->get_error_code() ) );
        }
        // Adresse /authorize de l'API Quardy, hors de ce site : son hôte est ajouté aux redirections permises.
        add_filter( 'allowed_redirect_hosts', array( $this, 'allow_api_host' ) );
        wp_safe_redirect( $url );
        exit;
    }

    /**
     * @param string[] $hosts Hôtes vers lesquels wp_safe_redirect peut renvoyer.
     */
    public function allow_api_host( $hosts ) {
        $hosts[] = (string) wp_parse_url( Quardy_Settings::api_base(), PHP_URL_HOST );
        return $hosts;
    }

    /**
     * DELETE /connection au mieux, puis oubli de la clé même si Quardy est injoignable.
     */
    public function disconnect(): void {
        $this->require_capability();
        check_admin_referer( 'quardy_disconnect' );
        self::forget( new Quardy_Api() );
        $this->back( array( 'quardy_notice' => 'disconnected' ) );
    }

    public function save_options(): void {
        $this->require_capability();
        check_admin_referer( 'quardy_save_options' );
        // Case à cocher : absente de la requête quand elle est décochée.
        // phpcs:ignore WordPress.Security.NonceVerification.Missing
        Quardy_Settings::save_allow_signup( isset( $_POST['quardy_allow_signup'] ) );
        $this->back( array( 'quardy_notice' => 'saved' ) );
    }

    public function render(): void {
        $this->require_capability();
        $connection = Quardy_Settings::connection();
        echo '<div class="wrap quardy-admin">';
        echo '<h1 class="quardy-title"><img src="' . esc_url( plugins_url( 'assets/quardy-logo.svg', QUARDY_FILE ) ) . '" alt="" width="32" height="32" />' . esc_html__( 'Quardy', 'quardy' ) . '</h1>';
        $this->render_flash();
        $this->render_status_notice();
        if ( 'none' === $this->status || 'revoked' === $this->status ) {
            $this->render_connect();
            echo '</div>';
            return;
        }
        // Autre adresse que celle du site connecté : connecter cette adresse, ou oublier la connexion copiée.
        if ( null !== Quardy_Settings::other_site() ) {
            $this->render_connect();
            $this->render_disconnect();
            echo '</div>';
            return;
        }
        if ( is_array( $connection ) && isset( $connection['companyName'] ) ) {
            $this->render_details( $connection );
        }
        $this->render_options();
        $this->render_disconnect();
        echo '</div>';
    }

    private function finish_connect(): void {
        $query = array();
        // Retour d'OAuth : pas de nonce WordPress, la requête est liée à son départ par le paramètre state.
        foreach ( array( 'code', 'state', 'iss', 'error' ) as $name ) {
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            if ( ! isset( $_GET[ $name ] ) || ! is_string( $_GET[ $name ] ) ) {
                continue;
            }
            // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            $query[ $name ] = sanitize_text_field( wp_unslash( $_GET[ $name ] ) );
        }
        $error = $this->connector()->finish_connect( $query, get_current_user_id() );
        if ( null !== $error ) {
            $this->back( array( 'quardy_error' => $error ) );
        }
        $this->back( array( 'quardy_notice' => 'connected' ) );
    }

    private function refresh(): void {
        if ( '' === Quardy_Settings::shop_key() ) {
            $this->status = 'none';
            return;
        }
        $this->status = Quardy_Connection::store( ( new Quardy_Api() )->connection(), time() );
    }

    /**
     * Message laissé par une action (quardy_notice / quardy_error), seulement s'il est connu.
     */
    private function render_flash(): void {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $notice = isset( $_GET['quardy_notice'] ) ? sanitize_key( wp_unslash( $_GET['quardy_notice'] ) ) : '';
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $error   = isset( $_GET['quardy_error'] ) ? sanitize_key( wp_unslash( $_GET['quardy_error'] ) ) : '';
        $notices = array(
            'connected'    => __( 'Site connected.', 'quardy' ),
            'saved'        => __( 'Settings saved.', 'quardy' ),
            'disconnected' => __( 'This site is no longer connected to Quardy.', 'quardy' ),
        );
        $errors  = array(
            'https'        => __( 'Your site must use HTTPS to connect to Quardy.', 'quardy' ),
            'register'     => __( 'Quardy could not be reached. Try again in a moment.', 'quardy' ),
            'state'        => __( 'This connection request has expired or is not valid. Start the connection again.', 'quardy' ),
            'issuer'       => __( 'This answer did not come from Quardy. Start the connection again.', 'quardy' ),
            'denied'       => __( 'The connection was cancelled. Nothing was changed.', 'quardy' ),
            'missing_code' => __( 'Quardy did not finish connecting your site. Start the connection again.', 'quardy' ),
            'token'        => __( 'Quardy did not finish connecting your site. Start the connection again.', 'quardy' ),
        );
        if ( isset( $notices[ $notice ] ) ) {
            $this->notice( 'success', esc_html( $notices[ $notice ] ) );
        }
        if ( isset( $errors[ $error ] ) ) {
            $this->notice( 'error', esc_html( $errors[ $error ] ) );
        }
    }

    private function render_status_notice(): void {
        if ( 'revoked' === $this->status ) {
            $this->notice( 'error', esc_html__( 'This site was disconnected from Quardy. Reconnect it.', 'quardy' ) );
            return;
        }
        if ( 'access' === $this->status ) {
            $this->notice(
                'warning',
                esc_html__( 'The online shop is not enabled for your Quardy business: it is included in Quardy Pro+. Subscribe to Pro+ in the Quardy app.', 'quardy' ) . ' ' . esc_html__( 'Until then, the card code field is hidden at checkout.', 'quardy' )
            );
            return;
        }
        if ( 'unreachable' === $this->status ) {
            $this->notice( 'warning', esc_html__( 'Quardy could not be reached. The details below may be out of date.', 'quardy' ) );
        }
    }

    private function render_connect(): void {
        echo '<p class="quardy-lede">'
            . esc_html__( 'Connect this site to your Quardy account: customers enter their card code at checkout, and each paid order adds to their loyalty card. Refunds and cancellations update the card automatically.', 'quardy' )
            . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="quardy_connect">';
        wp_nonce_field( 'quardy_connect' );
        echo '<p><button type="submit" class="button button-primary button-hero">' . esc_html__( 'Connect my Quardy account', 'quardy' ) . '</button></p>';
        echo '</form>';
        echo '<p class="description">' . esc_html__( 'You will sign in to Quardy, choose your business, then come back here.', 'quardy' ) . '</p>';
    }

    /**
     * @param array $connection Réponse de GET /connection.
     */
    private function render_details( array $connection ): void {
        $types = array(
            'steps'  => __( 'Stamp card', 'quardy' ),
            'points' => __( 'Points card', 'quardy' ),
            'pot'    => __( 'Cashback card', 'quardy' ),
            'tiers'  => __( 'Membership card', 'quardy' ),
        );
        $type  = (string) ( $connection['loyaltyType'] ?? '' );
        $rows  = array(
            __( 'Business', 'quardy' )        => (string) $connection['companyName'],
            __( 'Loyalty program', 'quardy' ) => $types[ $type ] ?? $type,
            __( 'Currency', 'quardy' )        => (string) ( $connection['currency'] ?? '' ),
            __( 'Site', 'quardy' )            => (string) ( $connection['domain'] ?? '' ),
        );
        echo '<h2>' . esc_html__( 'Connected business', 'quardy' ) . '</h2>';
        echo '<table class="form-table quardy-details" role="presentation"><tbody>';
        foreach ( $rows as $label => $value ) {
            echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
        }
        echo '</tbody></table>';
        $help = $connection['helpUrl'] ?? '';
        if ( is_string( $help ) && '' !== $help ) {
            echo '<p><a href="' . esc_url( Quardy_Help::url( $help, get_user_locale() ) ) . '" target="_blank" rel="noopener noreferrer">'
                . esc_html__( 'Where your customers find their card code', 'quardy' )
                . '</a></p>';
        }
    }

    private function render_options(): void {
        echo '<h2>' . esc_html__( 'Checkout', 'quardy' ) . '</h2>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="quardy_save_options">';
        wp_nonce_field( 'quardy_save_options' );
        echo '<p><label><input type="checkbox" name="quardy_allow_signup" value="1"' . checked( Quardy_Settings::allow_signup(), true, false ) . '> '
            . esc_html__( 'Allow customers to create a loyalty card from the site', 'quardy' )
            . '</label></p>';
        echo '<p class="description">' . esc_html__( 'Shows a “No card? Create my card now” link under the loyalty card box.', 'quardy' ) . '</p>';
        echo '<p><button type="submit" class="button button-primary">' . esc_html__( 'Save changes', 'quardy' ) . '</button></p>';
        echo '</form>';
    }

    private function render_disconnect(): void {
        echo '<h2>' . esc_html__( 'Disconnect', 'quardy' ) . '</h2>';
        echo '<p class="quardy-lede">' . esc_html__( 'Orders will no longer add to loyalty cards and the card code field will leave checkout. Cards already credited keep their rewards.', 'quardy' ) . '</p>';
        echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
        echo '<input type="hidden" name="action" value="quardy_disconnect">';
        wp_nonce_field( 'quardy_disconnect' );
        echo '<p><button type="submit" class="button">' . esc_html__( 'Disconnect this site', 'quardy' ) . '</button></p>';
        echo '</form>';
    }

    /**
     * @param string $type    success, error, warning.
     * @param string $message HTML déjà échappé.
     */
    private function notice( string $type, string $message ): void {
        echo '<div class="notice notice-' . esc_attr( $type ) . ' inline"><p>' . $message . '</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
    }

    private function connector(): Quardy_Connector {
        return new Quardy_Connector( admin_url( 'admin.php?page=' . self::PAGE ) );
    }

    private function require_capability(): void {
        if ( current_user_can( self::CAPABILITY ) ) {
            return;
        }
        wp_die( esc_html__( 'You are not allowed to manage Quardy on this site.', 'quardy' ), '', array( 'response' => 403 ) );
    }

    /**
     * Retour sur l'écran, sans les paramètres d'OAuth.
     *
     * @param array $args quardy_notice ou quardy_error.
     */
    private function back( array $args ): void {
        wp_safe_redirect( add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) ) );
        exit;
    }
}
