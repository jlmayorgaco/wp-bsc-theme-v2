<?php
/**
 * Herramienta de lectura: base de conocimiento con fuente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant\Tools;

use BSC\Chat\Application\Knowledge\FindAnswer;
use BSC\Chat\Domain\Sales\RoutineQuestion;

/** Devuelve una respuesta aprobada y vigente, o nada. */
final readonly class KnowledgeTool {
	public const NAME = 'knowledge';

	/** Palabras sin contenido en una consulta. Sin acentos y en minúsculas. */
	private const STOP = 'cuanto cuanta cuantos cuantas como cual cuales que quien quienes donde cuando hay tienen tiene tengo quiero puedo para por con del las los una uno unos unas mis tus sus mas muy hola favor buenas estan esta estoy son ser fue era les nos hacia desde hasta sobre entre ese esa eso esto este estos estas mi tu su todo todos todas algo alguna alguno';

	/** Sustantivos que siguen a «a» o «en» sin ser un lugar. */
	private const NOT_PLACES = 'domicilio casa tienda oficina trabajo cualquier ciudad pais region zona';

	/**
	 * Recibe la búsqueda de IA13, el equipo del hilo y el umbral propio de abstención.
	 *
	 * @param FindAnswer $answers Búsqueda de conocimiento.
	 * @param int        $team Equipo verificado del hilo.
	 * @param float      $min_confidence Cobertura mínima de la pregunta para usar la entrada.
	 */
	public function __construct( private FindAnswer $answers, private int $team, private float $min_confidence = 0.6 ) {}

	/**
	 * Busca la entrada. Con baja confianza o texto con aspecto de instrucción, se abstiene.
	 *
	 * @param array<string,string> $args Solo `query`.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 */
	public function run( array $args ): array {
		$query = $args['query'] ?? '';
		if ( ! self::covers( $query ) ) {
			return array(
				'tool'       => self::NAME,
				'empty'      => true,
				'confidence' => 0.0,
				'items'      => array(),
			);
		}
		// Sin registrar la brecha: la consulta reformulada por el modelo no es la pregunta de la clienta.
		$found = $this->answers->find( $this->team, $query, null, false );
		$entry = $found['entry'];
		if ( ! $found['found'] || null === $entry || $found['confidence'] < $this->min_confidence || ! self::names_only_known_places( $query, $entry['title'] . ' ' . $entry['text'] )
			|| ToolRegistry::is_injected( $entry['text'] ) || ToolRegistry::is_injected( $entry['title'] ) ) {
			return array(
				'tool'       => self::NAME,
				'empty'      => true,
				'confidence' => $found['found'] ? $found['confidence'] : 0.0,
				'items'      => array(),
			);
		}
		return array(
			'tool'       => self::NAME,
			'empty'      => false,
			'confidence' => $found['confidence'],
			'items'      => array(
				array(
					'ref'         => 'k1',
					'kind'        => 'knowledge',
					'label'       => $entry['title'],
					'price_cents' => null,
					'available'   => null,
					'text'        => $entry['text'],
					'source'      => $entry['source'],
					'url'         => null,
					'entry_id'    => $entry['id'],
				),
			),
		);
	}

	/**
	 * Una consulta de una sola palabra con contenido no alcanza para elegir una entrada.
	 *
	 * @param string $query Consulta del modelo.
	 */
	private static function covers( string $query ): bool {
		return count( self::content_words( $query ) ) >= 2;
	}

	/**
	 * Un lugar nombrado en la consulta debe aparecer en la entrada: «llega a Leticia» no se responde con Bogotá.
	 *
	 * @param string $query Consulta del modelo.
	 * @param string $entry Título y texto de la entrada.
	 */
	private static function names_only_known_places( string $query, string $entry ): bool {
		$haystack = ' ' . self::plain( $entry ) . ' ';
		$skip     = array_fill_keys( explode( ' ', self::STOP . ' ' . self::NOT_PLACES ), 1 );
		$words    = (array) preg_split( '/[^\p{L}\p{N}]+/u', $query, -1, PREG_SPLIT_NO_EMPTY );
		$previous = '';
		foreach ( $words as $index => $word ) {
			$word     = (string) $word;
			$key      = self::plain( $word );
			$is_place = ( $index > 0 && 1 === preg_match( '/^\p{Lu}\p{Ll}{2,}$/u', $word ) )
				|| in_array( $previous, array( 'a', 'en', 'hacia', 'hasta', 'para' ), true );
			$previous = $key;
			if ( ! $is_place || isset( $skip[ $key ] ) || strlen( $key ) < 4 ) {
				continue;
			}
			if ( ! str_contains( $haystack, ' ' . substr( $key, 0, 5 ) ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Palabras con contenido de la consulta.
	 *
	 * @param string $query Consulta del modelo.
	 * @return list<string>
	 */
	private static function content_words( string $query ): array {
		$skip  = array_fill_keys( explode( ' ', self::STOP ), 1 );
		$words = array();
		foreach ( (array) preg_split( '/[^\p{L}\p{N}]+/u', self::plain( $query ), -1, PREG_SPLIT_NO_EMPTY ) as $word ) {
			if ( strlen( (string) $word ) >= 3 && ! isset( $skip[ $word ] ) ) {
				$words[] = (string) $word;
			}
		}
		return $words;
	}

	/**
	 * Minúsculas y sin acentos.
	 *
	 * @param string $text Texto.
	 */
	private static function plain( string $text ): string {
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', RoutineQuestion::fold( $text ) ) );
	}
}
