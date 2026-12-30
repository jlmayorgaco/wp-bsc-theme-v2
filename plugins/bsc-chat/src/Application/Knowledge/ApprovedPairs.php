<?php
/**
 * Pares de productos aprobados por una persona, leídos de la base de conocimiento.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Knowledge;

use BSC\Chat\Domain\Knowledge\Compatibility;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\KnowledgeStore;
use Throwable;

/**
 * Lector de pares para `CheckCompatibility`.
 *
 * Un par es una entrada publicada y vigente del tema `compatibilidad`, guardada por una persona (`updated_by` mayor
 * que cero; la IA no escribe en la base de conocimiento). El título lleva la clave: `par MENOR-MAYOR veredicto`, con
 * el veredicto en `combine`, `alternate` o `avoid`. El texto es la indicación aprobada y la fuente es la de la
 * entrada. Todo lo que no cumpla el formato se ignora, y `Compatibility::from_record` valida el resto. Si dos entradas
 * vigentes del mismo par se contradicen, no se afirma nada y se devuelve «evitar» con una indicación neutra.
 *
 * Es un lector: no escribe ni cambia entradas. La lista vigente se reutiliza hasta `TTL` segundos.
 */
final class ApprovedPairs {
	/** Segundos que se reutiliza la lista de entradas vigentes. */
	public const TTL = 60;

	/** Indicación neutra cuando las entradas se contradicen. */
	private const CONFLICT_NOTE = 'Hay datos en conflicto; consulta con una asesora.';

	/** Fuente de la indicación neutra. */
	private const CONFLICT_SOURCE = 'Base de conocimiento BSC';

	/** @var array<string,array{verdict:string,note:string,source:string}>|null */
	private ?array $pairs = null;

	private int $loaded_at = 0;

	/**
	 * Recibe el almacén y el reloj.
	 *
	 * @param KnowledgeStore $store Base de conocimiento.
	 * @param Clock          $clock Reloj.
	 * @param int            $team Equipo.
	 */
	public function __construct( private readonly KnowledgeStore $store, private readonly Clock $clock, private readonly int $team ) {}

	/**
	 * Registro aprobado del par, con la forma que lee `CheckCompatibility`, o null si no hay.
	 *
	 * @param int $a Menor identificador.
	 * @param int $b Mayor identificador.
	 * @return array{verdict:string,note:string,source:string}|null
	 * @throws \RuntimeException Si no se puede leer la base: quien llama deriva a una persona.
	 */
	public function record( int $a, int $b ): ?array {
		if ( $a < 1 || $b < 1 || $a >= $b ) {
			return null;
		}
		return $this->load()[ $a . '-' . $b ] ?? null;
	}

	/**
	 * Pares vigentes por clave.
	 *
	 * @return array<string,array{verdict:string,note:string,source:string}>
	 * @throws \RuntimeException Si el almacén falla.
	 */
	private function load(): array {
		$now = $this->clock->now()->getTimestamp();
		if ( null !== $this->pairs && $now - $this->loaded_at < self::TTL && $now >= $this->loaded_at ) {
			return $this->pairs;
		}
		try {
			$entries = $this->store->live( $this->team, $now );
		} catch ( Throwable ) {
			throw new \RuntimeException( 'pairs_unavailable' );
		}
		$found = array();
		foreach ( $entries as $entry ) {
			$parsed = $this->parse( $entry );
			if ( null === $parsed ) {
				continue;
			}
			$found[ $parsed['key'] ][] = $parsed['record'];
		}
		$pairs = array();
		foreach ( $found as $key => $records ) {
			$verdicts = array_unique( array_column( $records, 'verdict' ) );
			$pairs[ $key ] = 1 === count( $verdicts ) ? $records[0] : array(
				'verdict' => 'avoid',
				'note'    => self::CONFLICT_NOTE,
				'source'  => self::CONFLICT_SOURCE,
			);
		}
		$this->pairs     = $pairs;
		$this->loaded_at = $now;
		return $pairs;
	}

	/**
	 * Entrada de par válida y aprobada por una persona, o null.
	 *
	 * @param Entry $entry Entrada vigente.
	 * @return array{key:string,record:array{verdict:string,note:string,source:string}}|null
	 */
	private function parse( Entry $entry ): ?array {
		if ( Entry::PAIR_TOPIC !== $entry->topic || 'published' !== $entry->status || $entry->updated_by < 1
			|| 1 !== preg_match( '/^par ([1-9][0-9]{0,9})-([1-9][0-9]{0,9}) (combine|alternate|avoid)$/D', $entry->title, $m ) ) {
			return null;
		}
		$a = (int) $m[1];
		$b = (int) $m[2];
		if ( $a >= $b || null === Compatibility::from_record( $a, $b, array( 'verdict' => $m[3], 'note' => $entry->body, 'source' => $entry->source ) ) ) {
			return null;
		}
		return array(
			'key'    => $a . '-' . $b,
			'record' => array(
				'verdict' => $m[3],
				'note'    => $entry->body,
				'source'  => $entry->source,
			),
		);
	}
}
