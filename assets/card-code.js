/* Règle du code de carte, copie de functions/src/shared/cardCode.ts (normalizeCardCode). */
( function ( root, factory ) {
    var api = factory();
    if ( typeof module === 'object' && module.exports ) {
        module.exports = api;
        return;
    }
    root.quardyCardCode = api;
}( typeof globalThis !== 'undefined' ? globalThis : this, function () {
    var CHARSET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    var BASE = CHARSET.length;
    var LENGTH = 8;

    function normalize( raw ) {
        if ( typeof raw !== 'string' ) {
            return null;
        }
        var code = raw.replace( /[\s-]/g, '' ).toUpperCase();
        if ( code.length !== LENGTH ) {
            return null;
        }
        var sum = 0;
        var factor = 1;
        for ( var i = LENGTH - 1; i >= 0; i-- ) {
            var index = CHARSET.indexOf( code.charAt( i ) );
            if ( index === -1 ) {
                return null;
            }
            var addend = factor * index;
            sum += Math.floor( addend / BASE ) + ( addend % BASE );
            factor = 3 - factor;
        }
        return sum % BASE === 0 ? code : null;
    }

    function format( raw ) {
        var code = normalize( raw );
        if ( code === null ) {
            return null;
        }
        return code.slice( 0, LENGTH / 2 ) + '-' + code.slice( LENGTH / 2 );
    }

    return { normalize: normalize, format: format };
} ) );
