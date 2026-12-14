/* Encart « Have a loyalty card? » des blocs Panier et Commande, à côté des codes promo (ExperimentalDiscountsMeta).
 * Textes fixes : quardyCardBox (PHP) ; état et message : extensions.quardy du panier (Store API), passé par la zone. */
( function () {
    var config = window.quardyCardBox;
    var cardCode = window.quardyCardCode;
    var blocks = window.wc && window.wc.blocksCheckout;
    if ( ! config || ! cardCode || ! blocks || ! blocks.ExperimentalDiscountsMeta || ! window.wp || ! wp.plugins ) {
        return;
    }
    var el = wp.element.createElement;
    var useState = wp.element.useState;
    var useEffect = wp.element.useEffect;
    var strings = config.strings;
    var signup = config.signup;
    var ID = 'quardy-card-blocks';

    // XXXX-XXXX à la frappe : caractères du code seulement, tiret après le 4e.
    function formatTyping( raw ) {
        var clean = raw.toUpperCase().replace( /[^A-Z0-9]/g, '' ).slice( 0, 8 );
        return clean.length > 4 ? clean.slice( 0, 4 ) + '-' + clean.slice( 4 ) : clean;
    }

    function Box( props ) {
        var data = ( props.extensions && props.extensions.quardy ) || {};
        var openState = useState( !! data.code );
        var value = useState( data.code || '' );
        var busy = useState( false );
        // Erreur posée sur place (format faux, échec du site), remplacée par la réponse suivante du serveur.
        var local = useState( null );

        // Code reçu du serveur (réponse, ou panier chargé après le premier rendu) : champ rempli, encart ouvert.
        useEffect( function () {
            value[ 1 ]( data.code || '' );
            if ( data.code ) {
                openState[ 1 ]( true );
            }
        }, [ data.code, data.status ] );

        if ( ! data.status ) {
            return null;
        }

        function send( code ) {
            busy[ 1 ]( true );
            local[ 1 ]( null );
            return blocks.extensionCartUpdate( { namespace: 'quardy', data: { code: code } } )
                .catch( function () {
                    // Quardy injoignable : le site répond « unavailable » (code gardé). Échec du site : rien de gardé.
                    local[ 1 ]( config.notSaved );
                } )
                .then( function () {
                    busy[ 1 ]( false );
                } );
        }

        function apply() {
            // Code retenu (champ désactivé) : rien à appliquer, « Retirer » d'abord.
            if ( busy[ 0 ] || held ) {
                return;
            }
            var raw = value[ 0 ];
            if ( raw.trim() === '' ) {
                send( '' );
                return;
            }
            if ( cardCode.normalize( raw ) === null ) {
                local[ 1 ]( config.invalid );
                return;
            }
            value[ 1 ]( cardCode.format( raw ) );
            send( cardCode.format( raw ) );
        }

        function remove() {
            value[ 1 ]( '' );
            send( '' );
        }

        // Code retenu → champ désactivé, « Retirer » seul, plus d'aide ; sinon « Appliquer » seul.
        var held = !! data.held;
        var message = local[ 0 ] !== null ? local[ 0 ] : data.message || '';
        var tone = local[ 0 ] !== null ? 'error' : data.tone || '';

        var panel = el(
            blocks.Panel,
            {
                className: 'quardy-card quardy-card--blocks',
                title: strings.title,
                state: openState
            },
            el(
                'div',
                { className: 'quardy-card__row' },
                el( blocks.TextInput, {
                    id: ID + '-code',
                    className: 'quardy-card__input' + ( tone === 'error' ? ' has-error' : '' ),
                    label: strings.label,
                    placeholder: strings.placeholder,
                    value: value[ 0 ],
                    maxLength: 9,
                    autoCapitalize: 'characters',
                    spellCheck: false,
                    ariaDescribedBy: ID + '-message',
                    disabled: held,
                    'aria-invalid': tone === 'error' ? 'true' : undefined,
                    onChange: function ( next ) {
                        value[ 1 ]( next.length < value[ 0 ].length ? next : formatTyping( next ) );
                    },
                    onKeyDown: function ( event ) {
                        if ( event.key !== 'Enter' ) {
                            return;
                        }
                        event.preventDefault();
                        apply();
                    }
                } ),
                held
                    ? el(
                        'button',
                        {
                            type: 'button',
                            className: 'quardy-card__remove',
                            disabled: busy[ 0 ],
                            onClick: remove
                        },
                        strings.remove
                    )
                    : el(
                        blocks.Button,
                        {
                            className: 'quardy-card__apply',
                            disabled: busy[ 0 ],
                            showSpinner: busy[ 0 ],
                            onClick: function ( event ) {
                                event.preventDefault();
                                apply();
                            }
                        },
                        strings.apply
                    )
            ),
            el(
                'p',
                {
                    id: ID + '-message',
                    className: 'quardy-card__message',
                    role: 'status',
                    'aria-live': 'polite',
                    'data-tone': tone
                },
                message
            ),
            el(
                'p',
                { className: 'quardy-card__help' },
                config.helpUrl && ! held ? el( 'a', { href: config.helpUrl, target: '_blank', rel: 'noopener' }, strings.help ) : null,
                el( 'span', null, strings.rewards )
            )
        );

        // Code retenu : le client a déjà une carte.
        if ( ! signup || held ) {
            return panel;
        }
        // Hors du volet : visible encart replié ou ouvert.
        return el(
            wp.element.Fragment,
            null,
            panel,
            el(
                'p',
                { className: 'quardy-card__signup quardy-card__signup--blocks' },
                signup.prompt + ' ',
                el( 'a', { href: signup.url, target: '_blank', rel: 'noopener' }, signup.link )
            )
        );
    }

    wp.plugins.registerPlugin( 'quardy', {
        scope: 'woocommerce-checkout',
        render: function () {
            // La zone passe { cart, extensions, context } à ses enfants ; extensions = cart.extensions de la Store API.
            return el( blocks.ExperimentalDiscountsMeta, null, el( Box ) );
        }
    } );
}() );
