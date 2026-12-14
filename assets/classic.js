/* Encart « Have a loyalty card? » du panier et du checkout classiques. Textes et adresse : quardyCardBox (PHP). */
( function () {
    var config = window.quardyCardBox;
    var cardCode = window.quardyCardCode;
    if ( ! config || ! cardCode ) {
        return;
    }

    function parts( box ) {
        return {
            toggle: box.querySelector( '.quardy-card__toggle' ),
            panel: box.querySelector( '.quardy-card__panel' ),
            field: box.querySelector( '.quardy-card__field' ),
            input: box.querySelector( '.quardy-card__input' ),
            apply: box.querySelector( '.quardy-card__apply' ),
            remove: box.querySelector( '.quardy-card__remove' ),
            message: box.querySelector( '.quardy-card__message' ),
            help: box.querySelector( '.quardy-card__help-link' ),
            signup: box.querySelector( '.quardy-card__signup' )
        };
    }

    function setOpen( box, open ) {
        var p = parts( box );
        p.toggle.setAttribute( 'aria-expanded', open ? 'true' : 'false' );
        p.panel.hidden = ! open;
        if ( open ) {
            p.input.focus();
        }
    }

    // Message et boutons d'un état : code retenu → champ désactivé, « Retirer » seul, plus d'aide ; sinon « Appliquer » seul.
    function show( box, state ) {
        var p = parts( box );
        p.message.textContent = state.message || '';
        p.message.setAttribute( 'data-tone', state.tone || '' );
        p.field.classList.toggle( 'woocommerce-invalid', state.tone === 'error' );
        if ( state.tone === 'error' ) {
            p.input.setAttribute( 'aria-invalid', 'true' );
        } else {
            p.input.removeAttribute( 'aria-invalid' );
        }
        p.input.disabled = !! state.held;
        p.apply.hidden = !! state.held;
        p.remove.hidden = ! state.held;
        if ( p.help ) {
            p.help.hidden = !! state.held;
        }
        // Code retenu : le client a déjà une carte.
        if ( p.signup ) {
            p.signup.hidden = !! state.held;
        }
        if ( state.code ) {
            p.input.value = state.code;
        }
    }

    function setBusy( box, busy ) {
        var p = parts( box );
        box.setAttribute( 'aria-busy', busy ? 'true' : 'false' );
        p.apply.disabled = busy;
        p.remove.disabled = busy;
    }

    function send( box, code ) {
        var body = new URLSearchParams();
        body.append( 'nonce', config.nonce );
        body.append( 'code', code );
        setBusy( box, true );
        return fetch( config.endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            body: body
        } )
            .then( function ( response ) {
                return response.ok ? response.json() : null;
            } )
            .catch( function () {
                return null;
            } )
            .then( function ( state ) {
                setBusy( box, false );
                return state;
            } );
    }

    function apply( box ) {
        var p = parts( box );
        // Code retenu (champ désactivé) : rien à appliquer, « Retirer » d'abord.
        if ( box.getAttribute( 'aria-busy' ) === 'true' || p.input.disabled ) {
            return;
        }
        var raw = p.input.value;
        if ( raw.trim() === '' ) {
            remove( box );
            return;
        }
        if ( cardCode.normalize( raw ) === null ) {
            show( box, { code: null, message: config.invalid, tone: 'error' } );
            p.input.focus();
            return;
        }
        p.input.value = cardCode.format( raw );
        send( box, p.input.value ).then( function ( state ) {
            // Quardy injoignable : le site répond « unavailable » (code gardé). Pas de réponse du site : rien de gardé.
            show( box, state || { code: null, message: config.notSaved, tone: 'error' } );
            if ( state && state.held ) {
                p.remove.focus();
            }
        } );
    }

    function remove( box ) {
        var p = parts( box );
        send( box, '' ).then( function ( state ) {
            if ( ! state ) {
                p.message.textContent = config.notSaved;
                p.message.setAttribute( 'data-tone', 'error' );
                return;
            }
            p.input.value = '';
            show( box, state );
            p.input.focus();
        } );
    }

    // XXXX-XXXX à la frappe : caractères du code seulement, tiret après le 4e.
    function formatTyping( input ) {
        var clean = input.value.toUpperCase().replace( /[^A-Z0-9]/g, '' ).slice( 0, 8 );
        input.value = clean.length > 4 ? clean.slice( 0, 4 ) + '-' + clean.slice( 4 ) : clean;
    }

    // Délégation : WooCommerce remplace le formulaire du panier après chaque mise à jour.
    document.addEventListener( 'click', function ( event ) {
        var box = event.target.closest( '[data-quardy-card]' );
        if ( ! box ) {
            return;
        }
        if ( event.target.closest( '.quardy-card__toggle' ) ) {
            setOpen( box, parts( box ).toggle.getAttribute( 'aria-expanded' ) !== 'true' );
            return;
        }
        if ( event.target.closest( '.quardy-card__apply' ) ) {
            apply( box );
            return;
        }
        if ( event.target.closest( '.quardy-card__remove' ) ) {
            remove( box );
        }
    } );

    document.addEventListener( 'input', function ( event ) {
        if ( ! event.target.matches( '[data-quardy-card] .quardy-card__input' ) ) {
            return;
        }
        if ( event.inputType && event.inputType.indexOf( 'delete' ) === 0 ) {
            return;
        }
        formatTyping( event.target );
    } );

    // Entrée dans le champ : appliquer le code, jamais envoyer le formulaire du panier ou de la commande.
    document.addEventListener( 'keydown', function ( event ) {
        if ( event.key !== 'Enter' || ! event.target.matches( '[data-quardy-card] .quardy-card__input' ) ) {
            return;
        }
        event.preventDefault();
        apply( event.target.closest( '[data-quardy-card]' ) );
    } );
}() );
