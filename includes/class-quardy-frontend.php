<?php
/**
 * Encart « Have a loyalty card? » au panier et au checkout : classique (shortcodes, wc-ajax) et blocs (Store API).
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Frontend {

    const NONCE     = 'quardy-card-code';
    const STORE_KEY = 'quardy';

    /** Statuts où un code est retenu pour la commande : champ désactivé, seul « Retirer » reste, plus d'aide. */
    const HELD = array( 'recognized', 'saved', 'unavailable' );

    /** @var Quardy_Checkout */
    private $checkout;

    /**
     * Résultat de la saisie de la requête en cours (blocs) : la réponse du panier le reprend, même « invalid »,
     * que la session ne garde pas.
     *
     * @var array|null
     */
    private $applied = null;

    /** @var int */
    private $boxes = 0;

    public function __construct( Quardy_Checkout $checkout ) {
        $this->checkout = $checkout;
    }

    public function register(): void {
        add_action( 'woocommerce_after_cart_table', array( $this, 'render_classic' ) );
        add_action( 'woocommerce_review_order_before_payment', array( $this, 'render_classic' ) );
        add_action( 'wc_ajax_quardy_card_code', array( $this, 'ajax' ) );
        add_action( 'woocommerce_blocks_loaded', array( $this, 'register_store_api' ) );
        add_filter( 'render_block_woocommerce/cart', array( $this, 'enqueue_blocks' ) );
        add_filter( 'render_block_woocommerce/checkout', array( $this, 'enqueue_blocks' ) );
    }

    /**
     * Texte prêt à afficher pour un état de l'encart.
     *
     * @param array    $state État de Quardy_Card_Field (status, gain, cardFull).
     * @param callable $price Formate un montant de la devise de la boutique.
     */
    public static function message( array $state, callable $price ): string {
        $status = $state['status'] ?? 'empty';
        // Format faux ou carte inconnue : même message, le client corrige son code dans les deux cas.
        if ( 'invalid' === $status || 'unknown' === $status ) {
            return __( 'Card not recognized, check your code', 'quardy' );
        }
        if ( 'unavailable' === $status ) {
            return __( 'Code saved: it will be credited after payment', 'quardy' );
        }
        if ( 'saved' === $status ) {
            return __( 'Code saved on your account', 'quardy' );
        }
        if ( 'recognized' !== $status ) {
            return '';
        }
        if ( ! empty( $state['cardFull'] ) ) {
            return __( 'Card recognized · your card is full: collect your reward in store', 'quardy' );
        }
        $gain = self::gain( is_array( $state['gain'] ?? null ) ? $state['gain'] : array(), $price );
        if ( '' === $gain ) {
            return __( 'Card recognized', 'quardy' );
        }
        /* translators: %s: what the order earns, e.g. "+1 stamp". */
        return sprintf( __( 'Card recognized · you will earn %s', 'quardy' ), $gain );
    }

    /**
     * Ton du message : « error » (code à corriger), « success » (carte reconnue), « » (code retenu sans vérification).
     */
    public static function tone( string $status ): string {
        if ( 'invalid' === $status || 'unknown' === $status ) {
            return 'error';
        }
        return 'recognized' === $status ? 'success' : '';
    }

    public static function held( string $status ): bool {
        return in_array( $status, self::HELD, true );
    }

    /**
     * Messages posés par le JS sans réponse du site : format faux (avant tout envoi) ; échec de WordPress (nonce expiré,
     * réseau, programme coupé) : rien n'est gardé, le client doit recharger. « Code saved… » ne vient que d'une réponse
     * du site (statut unavailable : seul Quardy a manqué).
     *
     * @param callable $price Formate un montant de la devise de la boutique.
     */
    public static function script_messages( callable $price ): array {
        return array(
            'invalid'  => self::message( array( 'status' => 'invalid' ), $price ),
            'notSaved' => __( 'Could not save the code. Reload the page and try again.', 'quardy' ),
        );
    }

    /**
     * Ligne « No card? Create my card now » : textes et adresse, null si l'option est désactivée ou l'adresse inconnue.
     */
    public static function signup(): ?array {
        $url = Quardy_Settings::join_url();
        if ( ! Quardy_Settings::allow_signup() || null === $url ) {
            return null;
        }
        return array(
            'prompt' => __( 'No card?', 'quardy' ),
            'link'   => __( 'Create my card now', 'quardy' ),
            'url'    => $url,
        );
    }

    /**
     * « +1 stamp », « +42 points »… ; « » pour un gain absent ou d'une unité inconnue.
     *
     * @param array    $gain  { unit, amount } de POST /cards/check ou POST /orders.
     * @param callable $price Formateur de montant.
     */
    public static function gain( array $gain, callable $price ): string {
        $unit   = $gain['unit'] ?? null;
        $amount = isset( $gain['amount'] ) && is_numeric( $gain['amount'] ) ? (float) $gain['amount'] : 0.0;
        if ( 'stamp' === $unit ) {
            /* translators: %d: number of stamps. */
            return sprintf( _n( '+%d stamp', '+%d stamps', (int) $amount, 'quardy' ), (int) $amount );
        }
        if ( 'point' === $unit ) {
            /* translators: %s: number of points. */
            return sprintf( __( '+%s points', 'quardy' ), number_format_i18n( (int) $amount ) );
        }
        if ( 'cashback' === $unit ) {
            /* translators: %s: amount added to the card's cashback. */
            return sprintf( __( '+%s in cashback', 'quardy' ), $price( $amount ) );
        }
        if ( 'visit' === $unit ) {
            return __( '+1 visit', 'quardy' );
        }
        if ( 'spend' === $unit ) {
            /* translators: %s: amount counted toward the membership status. */
            return sprintf( __( '+%s toward your status', 'quardy' ), $price( $amount ) );
        }
        return '';
    }

    /**
     * Encart des pages classiques (après le tableau du panier, avant le paiement).
     */
    public function render_classic(): void {
        if ( ! Quardy_Checkout::is_active() ) {
            return;
        }
        $this->enqueue( 'quardy-classic', 'classic.js', array( 'quardy-card-code' ) );
        $state = $this->checkout->field()->state();
        $this->boxes++;
        $id      = 'quardy-card-' . $this->boxes;
        $open    = null !== $state['code'];
        $held    = self::held( $state['status'] );
        $tone    = self::tone( $state['status'] );
        $help    = $this->help_url();
        $strings = self::strings();
        $message = self::message( $state, array( $this, 'price' ) );
        $signup  = self::signup();
        ?>
        <div class="quardy-card" data-quardy-card>
            <button type="button" class="quardy-card__toggle" aria-expanded="<?php echo $open ? 'true' : 'false'; ?>" aria-controls="<?php echo esc_attr( $id ); ?>-panel">
                <?php echo esc_html( $strings['title'] ); ?>
            </button>
            <div class="quardy-card__panel" id="<?php echo esc_attr( $id ); ?>-panel"<?php echo $open ? '' : ' hidden'; ?>>
                <?php // Champ sans « name » : jamais envoyé avec le formulaire du panier ou de la commande. ?>
                <div class="form-row quardy-card__field<?php echo 'error' === $tone ? ' woocommerce-invalid' : ''; ?>">
                    <label class="quardy-card__label" for="<?php echo esc_attr( $id ); ?>-code"><?php echo esc_html( $strings['label'] ); ?></label>
                    <div class="quardy-card__row">
                        <input type="text" id="<?php echo esc_attr( $id ); ?>-code" class="input-text quardy-card__input"
                            value="<?php echo esc_attr( (string) $state['code'] ); ?>"
                            placeholder="<?php echo esc_attr( $strings['placeholder'] ); ?>"
                            maxlength="9" autocomplete="off" autocapitalize="characters" spellcheck="false"
                            aria-describedby="<?php echo esc_attr( $id ); ?>-message"<?php echo $held ? ' disabled' : ''; ?><?php echo 'error' === $tone ? ' aria-invalid="true"' : ''; ?>>
                        <button type="button" class="button quardy-card__apply<?php echo esc_attr( self::button_class() ); ?>"<?php echo $held ? ' hidden' : ''; ?>><?php echo esc_html( $strings['apply'] ); ?></button>
                        <button type="button" class="quardy-card__remove"<?php echo $held ? '' : ' hidden'; ?>><?php echo esc_html( $strings['remove'] ); ?></button>
                    </div>
                </div>
                <p class="quardy-card__message" id="<?php echo esc_attr( $id ); ?>-message" role="status" aria-live="polite" data-tone="<?php echo esc_attr( $tone ); ?>"><?php echo esc_html( $message ); ?></p>
                <p class="quardy-card__help">
                    <?php if ( '' !== $help ) : ?>
                        <a class="quardy-card__help-link" href="<?php echo esc_url( $help ); ?>" target="_blank" rel="noopener"<?php echo $held ? ' hidden' : ''; ?>><?php echo esc_html( $strings['help'] ); ?></a>
                    <?php endif; ?>
                    <span><?php echo esc_html( $strings['rewards'] ); ?></span>
                </p>
            </div>
            <?php if ( null !== $signup ) : ?>
                <p class="quardy-card__signup"<?php echo $held ? ' hidden' : ''; ?>>
                    <?php echo esc_html( $signup['prompt'] ); ?>
                    <a href="<?php echo esc_url( $signup['url'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $signup['link'] ); ?></a>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * ?wc-ajax=quardy_card_code : saisie de l'encart classique, avec la session WooCommerce du visiteur.
     */
    public function ajax(): void {
        if ( ! Quardy_Checkout::is_active() ) {
            wp_send_json_error( null, 404 );
            return;
        }
        check_ajax_referer( self::NONCE, 'nonce' );
        if ( WC()->session && ! WC()->session->has_session() ) {
            WC()->session->set_customer_session_cookie( true );
        }
        $raw = isset( $_POST['code'] ) ? sanitize_text_field( wp_unslash( $_POST['code'] ) ) : '';
        wp_send_json( $this->payload( $this->checkout->field()->apply( $raw ) ) );
    }

    /**
     * Blocs : données « quardy » du panier dans la Store API, et saisie par extensionCartUpdate.
     */
    public function register_store_api(): void {
        if ( ! function_exists( 'woocommerce_store_api_register_endpoint_data' ) ) {
            return;
        }
        woocommerce_store_api_register_endpoint_data(
            array(
                'endpoint'        => \Automattic\WooCommerce\StoreApi\Schemas\V1\CartSchema::IDENTIFIER,
                'namespace'       => self::STORE_KEY,
                'data_callback'   => array( $this, 'store_api_data' ),
                'schema_callback' => array( $this, 'store_api_schema' ),
                'schema_type'     => ARRAY_A,
            )
        );
        woocommerce_store_api_register_update_callback(
            array(
                'namespace' => self::STORE_KEY,
                'callback'  => array( $this, 'store_api_update' ),
            )
        );
    }

    public function store_api_data(): array {
        if ( ! Quardy_Checkout::is_active() ) {
            return array();
        }
        return $this->payload( $this->applied ?? $this->checkout->field()->state() );
    }

    public function store_api_schema(): array {
        $text = array(
            'type'     => array( 'string', 'null' ),
            'context'  => array( 'view', 'edit' ),
            'readonly' => true,
        );
        return array(
            'code'     => $text,
            'status'   => $text,
            'message'  => $text,
            'gain'     => array(
                'type'     => array( 'object', 'null' ),
                'context'  => array( 'view', 'edit' ),
                'readonly' => true,
            ),
            'cardFull' => array(
                'type'     => 'boolean',
                'context'  => array( 'view', 'edit' ),
                'readonly' => true,
            ),
            'tone'     => $text,
            'held'     => array(
                'type'     => 'boolean',
                'context'  => array( 'view', 'edit' ),
                'readonly' => true,
            ),
        );
    }

    /**
     * @param array $data { code } envoyé par blocks.js.
     */
    public function store_api_update( $data ): void {
        if ( ! Quardy_Checkout::is_active() ) {
            return;
        }
        $raw           = is_array( $data ) && isset( $data['code'] ) && is_string( $data['code'] ) ? sanitize_text_field( $data['code'] ) : '';
        $this->applied = $this->checkout->field()->apply( $raw );
    }

    /**
     * Charge blocks.js avec le bloc Panier ou Commande.
     *
     * @param string $content Rendu du bloc, inchangé.
     */
    public function enqueue_blocks( $content ) {
        if ( Quardy_Checkout::is_active() ) {
            $this->enqueue( 'quardy-blocks', 'blocks.js', array( 'quardy-card-code', 'wc-blocks-checkout', 'wp-plugins', 'wp-element', 'wp-data' ) );
        }
        return $content;
    }

    /**
     * Montant en texte brut, dans la devise du commerce Quardy (celle de la boutique à défaut).
     */
    public function price( float $amount ): string {
        $connection = Quardy_Settings::connection();
        $currency   = is_array( $connection ) && ! empty( $connection['currency'] ) ? (string) $connection['currency'] : get_woocommerce_currency();
        return html_entity_decode( wp_strip_all_tags( wc_price( $amount, array( 'currency' => $currency ) ) ), ENT_QUOTES, 'UTF-8' );
    }

    private function payload( array $state ): array {
        $state['message'] = self::message( $state, array( $this, 'price' ) );
        $state['tone']    = self::tone( $state['status'] );
        $state['held']    = self::held( $state['status'] );
        return $state;
    }

    /**
     * Script, feuille de style et textes de l'encart, une seule fois par page.
     *
     * @param string   $handle Poignée du script.
     * @param string   $file   Fichier de assets/.
     * @param string[] $deps   Dépendances.
     */
    private function enqueue( string $handle, string $file, array $deps ): void {
        if ( wp_script_is( $handle, 'enqueued' ) ) {
            return;
        }
        wp_register_script( 'quardy-card-code', plugins_url( 'assets/card-code.js', QUARDY_FILE ), array(), quardy_asset_version( 'card-code.js' ), true );
        wp_enqueue_script( $handle, plugins_url( 'assets/' . $file, QUARDY_FILE ), $deps, quardy_asset_version( $file ), true );
        wp_enqueue_style( 'quardy', plugins_url( 'assets/quardy.css', QUARDY_FILE ), array(), quardy_asset_version( 'quardy.css' ) );
        $data = array_merge(
            self::script_messages( array( $this, 'price' ) ),
            array(
                'strings' => self::strings(),
                'helpUrl' => $this->help_url(),
                'signup'  => self::signup(),
            )
        );
        if ( 'quardy-classic' === $handle ) {
            $data['endpoint'] = WC_AJAX::get_endpoint( 'quardy_card_code' );
            $data['nonce']    = wp_create_nonce( self::NONCE );
        }
        wp_localize_script( $handle, 'quardyCardBox', $data );
    }

    private function help_url(): string {
        $connection = Quardy_Settings::connection();
        $help       = is_array( $connection ) && is_string( $connection['helpUrl'] ?? null ) ? $connection['helpUrl'] : '';
        return '' === $help ? '' : Quardy_Help::url( $help, determine_locale() );
    }

    /**
     * Classe des boutons du thème bloc (wp-element-button) en plus de « button ».
     */
    private static function button_class(): string {
        if ( ! function_exists( 'wc_wp_theme_get_element_class_name' ) ) {
            return '';
        }
        $class = (string) wc_wp_theme_get_element_class_name( 'button' );
        return '' === $class ? '' : ' ' . $class;
    }

    /**
     * Textes fixes de l'encart, communs aux deux variantes.
     */
    private static function strings(): array {
        return array(
            'title'       => __( 'Have a loyalty card?', 'quardy' ),
            'label'       => __( 'Card code', 'quardy' ),
            'placeholder' => __( 'XXXX-XXXX', 'quardy' ),
            'apply'       => __( 'Apply', 'quardy' ),
            'remove'      => __( 'Remove', 'quardy' ),
            'help'        => __( 'Where do I find my code?', 'quardy' ),
            'rewards'     => __( 'Your rewards can be used in store.', 'quardy' ),
        );
    }
}
