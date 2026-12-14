<?php
/**
 * Délais des nouvelles tentatives d'envoi à Quardy.
 *
 * @package quardy
 */

defined( 'ABSPATH' ) || exit;

class Quardy_Retry {

    const DELAYS = array( 60, 300, 900, 3600, 10800, 43200 );

    /**
     * Secondes avant la tentative suivante (tentative 1 à 6), null au-delà.
     */
    public static function delay( int $attempt ): ?int {
        return self::DELAYS[ $attempt - 1 ] ?? null;
    }

    /**
     * Erreur réseau (0), 429 et 5xx se retentent ; le reste est définitif.
     */
    public static function should_retry( int $http ): bool {
        return 0 === $http || 429 === $http || $http >= 500;
    }
}
