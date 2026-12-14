<?php
/**
 * État de la connexion gardé à jour : actualisation de GET /connection en tâche de fond (Action Scheduler) quand l'état
 * gardé a une heure ou plus. Aucune requête d'un client n'attend Quardy : elle sert le dernier état connu.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Connection {

    const HOOK = 'quardy_refresh_connection';

    /** @var Quardy_Api */
    private $api;

    /**
     * has_scheduled( hook, args, group ), enqueue( hook, args, group ), now().
     *
     * @var array
     */
    private $adapter;

    /**
     * @param Quardy_Api|null $api     Client de l'API.
     * @param array|null      $adapter Action Scheduler et horloge ; par défaut ceux de WooCommerce.
     */
    public function __construct( ?Quardy_Api $api = null, ?array $adapter = null ) {
        $this->api     = $api ?? new Quardy_Api();
        $this->adapter = $adapter ?? array(
            'has_scheduled' => 'as_has_scheduled_action',
            'enqueue'       => 'as_enqueue_async_action',
            'now'           => 'time',
        );
    }

    public function register(): void {
        // Après l'init d'Action Scheduler (priorité 1).
        add_action( 'init', array( $this, 'maybe_schedule' ), 20 );
        add_action( self::HOOK, array( $this, 'refresh' ) );
    }

    /**
     * État absent ou vieux d'une heure : une seule actualisation en file à la fois.
     */
    public function maybe_schedule(): void {
        if ( null !== Quardy_Settings::other_site() || ! Quardy_Settings::connection_stale( (int) $this->call( 'now' ) ) ) {
            return;
        }
        if ( $this->call( 'has_scheduled', self::HOOK, array(), Quardy_Orders::GROUP ) ) {
            return;
        }
        $this->call( 'enqueue', self::HOOK, array(), Quardy_Orders::GROUP );
    }

    /**
     * Tâche de fond : GET /connection et état gardé ; rien depuis une autre adresse que celle du site connecté.
     */
    public function refresh(): void {
        if ( '' === Quardy_Settings::shop_key() || null !== Quardy_Settings::other_site() ) {
            return;
        }
        self::store( $this->api->connection(), (int) $this->call( 'now' ) );
    }

    /**
     * Garde la réponse de GET /connection : 200 tel quel, 401 et 403 sans accès ; réseau, 5xx ou réponse illisible :
     * dernier état gardé, daté de cet essai, pour que le suivant attende une heure et pas le prochain passage d'Action
     * Scheduler. Rend ok, revoked, access ou unreachable.
     *
     * @param array $res Réponse de Quardy_Api::connection().
     * @param int   $now Heure de la lecture.
     */
    public static function store( array $res, int $now ): string {
        if ( 200 === $res['http'] && is_array( $res['body'] ) ) {
            Quardy_Settings::cache_connection( $res['body'], $now );
            return 'ok';
        }
        if ( 401 === $res['http'] ) {
            Quardy_Settings::cache_connection(
                array(
                    'access' => false,
                    'error'  => 'INVALID_KEY',
                ),
                $now
            );
            return 'revoked';
        }
        if ( 403 === $res['http'] ) {
            Quardy_Settings::cache_connection(
                array(
                    'access' => false,
                    'error'  => 'ESHOP_ACCESS_REQUIRED',
                ),
                $now
            );
            return 'access';
        }
        $last = Quardy_Settings::connection();
        if ( null !== $last ) {
            Quardy_Settings::cache_connection( $last, $now );
        }
        return 'unreachable';
    }

    /**
     * @param string $name    Entrée de l'adaptateur.
     * @param mixed  ...$args Arguments.
     * @return mixed
     */
    private function call( string $name, ...$args ) {
        return call_user_func_array( $this->adapter[ $name ], $args );
    }
}
