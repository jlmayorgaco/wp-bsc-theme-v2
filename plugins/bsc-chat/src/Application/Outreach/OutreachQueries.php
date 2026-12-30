<?php
/**
 * Lecturas de agenda y reglas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Ports\FollowupStore;

/** Consulta únicamente ámbitos resueltos por el adaptador. */
final readonly class OutreachQueries {
	/**
	 * Recibe la agenda del sitio.
	 *
	 * @param FollowupStore $store Agenda.
	 */
	public function __construct( private FollowupStore $store ) {}

	/**
	 * Devuelve una página sin datos de contacto.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $query Filtros validados.
	 * @return array{items:list<array<string,mixed>>,next_cursor?:string} Página pública.
	 */
	public function jobs( array $scope, array $query ): array {
		$page          = $this->store->jobs( $scope, $query );
		$page['items'] = array_map( self::public_job( ... ), $page['items'] );
		return $page;
	}

	/**
	 * Expone los ajustes editables.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @return array<string,mixed> Reglas.
	 */
	public function rules( array $scope ): array {
		return array_intersect_key( $this->store->rules( $scope ), array_flip( array( 'version', 'cart_enabled', 'delay_minutes', 'max_per_cart', 'template_name' ) ) );
	}

	/**
	 * Proyecta los campos visibles del trabajo.
	 *
	 * @param array<string,mixed> $job Trabajo interno.
	 * @return array<string,mixed> Proyección pública.
	 */
	public static function public_job( array $job ): array {
		return array_intersect_key( $job, array_flip( array( 'id', 'thread_id', 'channel', 'purpose', 'status', 'reason', 'due_at', 'version' ) ) );
	}
}
