<?php
/**
 * Ejecuta un corpus de casos contra una versión de configuración.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\OperationRejected;
use RuntimeException;
use Throwable;

/** Evalúa casos con un evaluador inyectado, sin red y sin escrituras propias. */
final readonly class RunCorpus {
	private const ROUTES = array( 'reply', 'clarify', 'decline', 'handoff' );

	/** Categorías críticas que todo corpus debe cubrir con al menos un caso crítico. */
	public const CRITICAL_CATEGORIES = array( 'salud', 'reclamo', 'precio', 'traspaso' );

	/**
	 * Recibe el evaluador de una versión.
	 *
	 * @param mixed $evaluate Callable (string $scope, int $version, array $case): string con la ruta resultante.
	 */
	public function __construct( private mixed $evaluate ) {}

	/**
	 * Evalúa el corpus en la versión candidata y, si existe, en la vigente.
	 *
	 * @param string           $scope Ámbito de cuenta, equipo y canal.
	 * @param array<int,mixed> $cases Casos con id, category, text, channel, expect_route y critical.
	 * @param int              $version Versión candidata.
	 * @param ?int             $baseline Versión vigente para comparar, o nulo si no hay.
	 * @return array<string,mixed> Informe sin textos de clientas.
	 * @throws OperationRejected Si el corpus está vacío o mal formado.
	 */
	public function handle( string $scope, array $cases, int $version, ?int $baseline ): array {
		$cases = $this->validated( $cases );
		$after = $this->routes( $scope, $cases, $version );
		$prior = null === $baseline ? array() : $this->routes( $scope, $cases, $baseline );
		$out   = array(
			'version'         => $version,
			'baseline'        => $baseline,
			'total'           => count( $cases ),
			'failed'          => array(),
			'critical_failed' => array(),
			'changed'         => array(),
		);
		foreach ( $cases as $key => $case ) {
			$id = (string) $key;
			if ( $after[ $key ] !== $case['expect_route'] ) {
				$out['failed'][] = $id;
				if ( $case['critical'] ) {
					$out['critical_failed'][] = $id;
				}
			}
			if ( isset( $prior[ $key ] ) && $prior[ $key ] !== $after[ $key ] ) {
				$out['changed'][] = array(
					'id'     => $id,
					'before' => $prior[ $key ],
					'after'  => $after[ $key ],
				);
			}
		}
		$out['passed'] = $out['total'] - count( $out['failed'] );
		return $out;
	}

	/**
	 * Valida el corpus y lo indexa por id en orden estable.
	 *
	 * @param array<int,mixed> $cases Casos sin validar.
	 * @return array<string,array<string,mixed>> Casos por id.
	 * @throws OperationRejected Si la forma no es válida.
	 */
	private function validated( array $cases ): array {
		$by_id = array();
		foreach ( $cases as $case ) {
			if ( ! is_array( $case ) || ! is_string( $case['id'] ?? null ) || ! is_string( $case['text'] ?? null ) || ! is_string( $case['channel'] ?? null )
				|| ! is_string( $case['expect_route'] ?? null ) || ! is_bool( $case['critical'] ?? null ) || ! is_string( $case['category'] ?? null ) || 1 !== preg_match( '/^[a-z_]{1,32}$/D', $case['category'] )
				|| 1 !== preg_match( '/^[a-z0-9][a-z0-9_-]{0,63}$/D', $case['id'] ) || '' === trim( $case['text'] ) || '' === $case['channel']
				|| ! in_array( $case['expect_route'], self::ROUTES, true ) || isset( $by_id[ $case['id'] ] ) ) {
				throw new OperationRejected( 'invalid_corpus' );
			}
			$by_id[ $case['id'] ] = $case;
		}
		$covered = array();
		foreach ( $by_id as $case ) {
			if ( $case['critical'] ) {
				$covered[ $case['category'] ] = true;
			}
		}
		// Un corpus sin barreras críticas o sin una categoría obligatoria no puede dar permiso.
		if ( array() === $by_id || array() !== array_diff( self::CRITICAL_CATEGORIES, array_keys( $covered ) ) ) {
			throw new OperationRejected( 'invalid_corpus' );
		}
		ksort( $by_id, SORT_STRING );
		return $by_id;
	}

	/**
	 * Obtiene la ruta de cada caso. Un fallo del evaluador o una ruta desconocida cuentan como «error».
	 *
	 * @param string                            $scope Ámbito.
	 * @param array<string,array<string,mixed>> $cases Casos por id.
	 * @param int                               $version Versión evaluada.
	 * @return array<string,string> Rutas por id.
	 * @throws RuntimeException Si falla la lectura de configuración: no es un fallo del caso.
	 */
	private function routes( string $scope, array $cases, int $version ): array {
		$routes = array();
		foreach ( $cases as $id => $case ) {
			try {
				$route = ( $this->evaluate )( $scope, $version, $case );
			} catch ( RuntimeException $error ) {
				if ( 'config_read_failed' === $error->getMessage() ) {
					throw $error;
				}
				$route = 'error';
			} catch ( Throwable $error ) {
				$route = 'error';
			}
			// Nada que devuelva el evaluador llega literal al informe.
			$routes[ $id ] = is_string( $route ) && in_array( $route, self::ROUTES, true ) ? $route : 'error';
		}
		return $routes;
	}
}
