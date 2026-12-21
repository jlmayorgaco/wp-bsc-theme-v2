<?php
/**
 * Búsqueda de una respuesta aprobada y lectura de la base de conocimiento.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Knowledge;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Knowledge\Entry;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ContextMinimizer;
use BSC\Chat\Ports\KnowledgeStore;

/**
 * Devuelve una respuesta aprobada con su fuente, o nada.
 *
 * Solo cuenta lo publicado y vigente en el momento de la pregunta (los días se cuentan en America/Bogota). La
 * coincidencia es léxica y determinista: palabras de la pregunta contra el título (peso 3) y el texto (peso 1),
 * más 2 si el tema de la entrada es el que la pregunta sugiere. Sin una coincidencia real no responde, aunque el
 * tema coincida. Cuando no hay respuesta se registra la pregunta, ya sin datos personales, en un grupo de
 * preguntas parecidas para que el equipo la convierta en entrada. El texto original de la persona nunca se guarda.
 */
final class FindAnswer {
	/** Puntaje mínimo para responder. */
	private const THRESHOLD = 3;

	/** Largo máximo de la pregunta que se analiza, en caracteres. */
	private const MAX_QUESTION = 500;

	/** Largo máximo del ejemplo que se guarda, en caracteres. */
	private const MAX_SAMPLE = 200;

	/** Palabras sin carga de significado, sin acentos, separadas por espacios. */
	private const STOPWORDS = 'los las una uno unos unas con por para que son mis tus sus del como cual cuales cuanto cuanta cuantos cuantas donde cuando hay tienen tiene tengo quiero quisiera puedo pueden puede hola buenas buenos dias tardes noches gracias favor mas muy ser esta este esto estan estoy hacen hace saber informacion sobre pregunta tambien solo algo otro otra proximo proxima hago hacer necesito gustaria podria podrian duda ayuda ayudar conocer';

	/**
	 * Términos públicos del negocio que la redacción de datos personales no debe borrar: clave sin acentos y
	 * en minúsculas, separada por `|` de su forma de escritura.
	 */
	private const PUBLIC_TERMS = 'nequi|Nequi;daviplata|Daviplata;pse|PSE;addi|Addi;wompi|Wompi;bancolombia|Bancolombia;sistecredito|Sistecredito;contraentrega|contraentrega;contra entrega|contra entrega;tarjeta|tarjeta';

	/** Ciudades principales de Colombia: clave sin acentos y su escritura. */
	private const CITIES = 'Bogotá;Medellín;Cali;Barranquilla;Cartagena;Bucaramanga;Pereira;Manizales;Cúcuta;Santa Marta;Ibagué;Villavicencio;Montería;Neiva;Popayán;Valledupar;Sincelejo;Tunja;Riohacha;Yopal;Quibdó;Soacha;Itagüí;Envigado;Sabaneta;Rionegro;Palmira;Tuluá;Buenaventura;Barrancabermeja;Girardot;Zipaquirá;Chía;Cajicá;Sogamoso;Duitama;Apartadó';

	/**
	 * Ciudades que también son nombres de pila. No se protegen de la redacción, pero tampoco cuentan como
	 * contenido de una pregunta («envíos a Armenia»).
	 */
	private const AMBIGUOUS_CITIES = 'Florencia;Armenia;Bello;Turbo;Pasto';

	/** Palabras que sugieren un tema, sin acentos y separadas por espacios. */
	private const LEXICON = array(
		'envios'        => 'envio enviar envian despacho despachar entrega entregan entregar domicilio flete transportadora guia rastreo rastrear llega llegar tarda demora cobertura',
		'devoluciones'  => 'devolucion devolver reembolso cambio cambiar garantia retracto reclamo',
		'bubble_points' => 'punto bubble canje canjear redimir redencion acumular acumulo recompensa',
		'pagos'         => 'pago pagar tarjeta pse nequi daviplata transferencia contraentrega cuota efectivo factura wompi credito debito',
		'talleres'      => 'taller curso clase evento inscripcion inscribir cupo',
		'producto'      => 'producto ingrediente piel rutina uso usar aplicar textura spf humectante limpiador serum sensible',
	);

	/**
	 * Sinónimos por tema, sin acentos: cada grupo es un conjunto de palabras que, para una entrada de ese tema,
	 * cuentan como una sola. Una palabra de la pregunta que pertenece a un grupo del tema de la entrada deja de
	 * contar como «sin cubrir»; suma puntos solo si la entrada usa alguna palabra del grupo.
	 */
	private const SYNONYMS = array(
		'envios'        => array( 'demora tarda tiempo entrega llega' ),
		'devoluciones'  => array( 'devolver devuelvo devolucion cambio' ),
		'bubble_points' => array( 'punto point bubble', 'funcionar funcionan uso usar', 'dar dan ganar gano' ),
		'pagos'         => array( 'recibir reciben aceptar aceptan aceptamos', 'tarjeta credito debito' ),
	);

	/**
	 * Grupos de sinónimos ya normalizados: tema => lista de conjuntos palabra => 1.
	 *
	 * @var array<string,list<array<string,int>>>|null
	 */
	private ?array $synonym_groups = null;

	/**
	 * Conjuntos de palabras ya normalizados, por tema.
	 *
	 * @var array<string,array<string,int>>|null
	 */
	private ?array $topic_words = null;

	/**
	 * Patrones de los términos públicos y su escritura, ya compilados.
	 *
	 * @var list<array{0:string,1:string}>|null
	 */
	private ?array $protected = null;

	/**
	 * Palabras de ciudades (sin acentos y en singular aproximado), como conjunto.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $places = null;

	/**
	 * Palabras vacías, como conjunto.
	 *
	 * @var array<string,int>|null
	 */
	private ?array $stopwords = null;

	/**
	 * Recibe los puertos que necesita.
	 *
	 * @param KnowledgeStore   $store Almacén de entradas y preguntas sin respuesta.
	 * @param Clock            $clock Reloj UTC.
	 * @param ContextMinimizer $minimizer Redacta datos personales antes de guardar una pregunta.
	 */
	public function __construct( private readonly KnowledgeStore $store, private readonly Clock $clock, private readonly ContextMinimizer $minimizer ) {}

	/**
	 * Busca la respuesta aprobada de una pregunta.
	 *
	 * Conservadora: una entrada solo responde si alcanza el puntaje mínimo y las palabras con contenido de la
	 * pregunta que la entrada no cubre son pocas (una por cada cinco; con menos de cinco, ninguna). «Precio»,
	 * «internacional» o «tarjeta de regalo» bloquean la respuesta si la entrada no los menciona. Los nombres de
	 * ciudad no cuentan como contenido: cambian el destino, no el tema.
	 *
	 * @param int         $team Equipo.
	 * @param string      $question Pregunta de la persona. No se guarda.
	 * @param string|null $topic Tema ya conocido; un valor fuera de la lista se ignora.
	 * @param bool        $record Si es verdadero y no hay respuesta, registra la pregunta sin datos personales.
	 * @return array{found:bool,handoff:bool,score:int,confidence:float,entry:array{id:int,topic:string,title:string,text:string,source:string,valid_until:?string}|null} `score` y `confidence` (0 a 1, palabras cubiertas) permiten a quien llama abstenerse por debajo de su propio umbral.
	 */
	public function find( int $team, string $question, ?string $topic = null, bool $record = true ): array {
		$question = $this->question( $question );
		$tokens   = array_values( array_unique( $this->tokens( $question, true ) ) );
		$topic    = null !== $topic && in_array( $topic, Entry::TOPICS, true ) ? $topic : null;
		$topics   = null === $topic ? $this->topics_of( $tokens ) : array( $topic => 1 );
		$guess    = $topic ?? $this->guess_topic( $topics );
		$allowed  = intdiv( count( $tokens ), 5 );
		$best     = null;
		$score    = 0;
		$coverage = 0.0;
		if ( array() !== $tokens ) {
			foreach ( $this->store->live( $team, $this->clock->now()->getTimestamp() ) as $entry ) {
				// Los pares de compatibilidad (IA30) alimentan `ApprovedPairs`; nunca son una respuesta suelta.
				if ( Entry::PAIR_TOPIC === $entry->topic || ( null !== $topic && $entry->topic !== $topic ) ) {
					continue;
				}
				$result = $this->score( $entry, $tokens, $topics );
				if ( $result['score'] < self::THRESHOLD || $result['uncovered'] > $allowed ) {
					continue;
				}
				if ( $result['score'] > $score || ( $result['score'] === $score && null !== $best && $entry->updated_at > $best->updated_at ) ) {
					$best     = $entry;
					$score    = $result['score'];
					$coverage = ( count( $tokens ) - $result['uncovered'] ) / count( $tokens );
				}
			}
		}
		if ( null === $best ) {
			if ( $record && array() !== $tokens ) {
				$this->record( $team, $question, $guess );
			}
			return array(
				'found'      => false,
				'handoff'    => true,
				'score'      => 0,
				'confidence' => 0.0,
				'entry'      => null,
			);
		}
		return array(
			'found'      => true,
			'handoff'    => false,
			'score'      => $score,
			'confidence' => round( $coverage, 2 ),
			'entry'      => array(
				'id'          => $best->id,
				'topic'       => $best->topic,
				'title'       => $best->title,
				'text'        => $best->body,
				'source'      => $best->source,
				'valid_until' => $best->valid_until > 0 ? Entry::day_label( $best->valid_until - 1 ) : null,
			),
		);
	}

	/**
	 * Borra los grupos de preguntas sin respuesta que ya no hacen falta.
	 *
	 * Resueltos y descartados sin tocar desde hace `$days`, y abiertos que se preguntaron una sola vez y no
	 * volvieron en ese tiempo. Pensado para el trabajo periódico; no usa actor.
	 *
	 * @param int $days Antigüedad mínima en días.
	 * @param int $limit Máximo de filas por pasada.
	 * @return int Filas borradas.
	 */
	public function purge_gaps( int $days = 90, int $limit = 500 ): int {
		return $this->store->purge_gaps( $this->clock->now()->getTimestamp() - max( 1, $days ) * 86400, $limit );
	}

	/**
	 * Lista las entradas del equipo, de la más antigua a la más reciente.
	 *
	 * @param Actor       $actor Persona con `bsc_chat_read`; el equipo sale de ella.
	 * @param string|null $topic Tema o null.
	 * @param string|null $stage `draft`, `published`, `live`, `expired` o null.
	 * @param int         $after Último identificador ya visto.
	 * @param int         $limit Máximo de 1 a 50.
	 * @return array{items:list<array<string,mixed>>,next_cursor:?string}
	 * @throws OperationRejected Con `forbidden` o `invalid_request`.
	 */
	public function entries( Actor $actor, ?string $topic, ?string $stage, int $after, int $limit ): array {
		self::allow( $actor, 'bsc_chat_read' );
		if ( ( null !== $topic && ! in_array( $topic, Entry::TOPICS, true ) ) || ( null !== $stage && ! in_array( $stage, array( 'draft', 'published', 'live', 'expired' ), true ) ) || $after < 0 || $limit < 1 || $limit > 50 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$rows  = $this->store->entries( $actor->team_id, $topic, $stage, $this->clock->now()->getTimestamp(), $after, $limit + 1 );
		$more  = count( $rows ) > $limit;
		$rows  = array_slice( $rows, 0, $limit );
		$items = array_map( static fn( Entry $entry ): array => $entry->to_array(), $rows );
		return array(
			'items'       => $items,
			'next_cursor' => $more && array() !== $rows ? (string) $rows[ count( $rows ) - 1 ]->id : null,
		);
	}

	/**
	 * Una entrada del equipo.
	 *
	 * @param Actor $actor Persona con `bsc_chat_read`.
	 * @param int   $id Identificador.
	 * @return array<string,mixed>
	 * @throws OperationRejected Con `forbidden` o `not_found`.
	 */
	public function entry( Actor $actor, int $id ): array {
		self::allow( $actor, 'bsc_chat_read' );
		$entry = $this->store->find( $actor->team_id, $id );
		if ( null === $entry ) {
			throw new OperationRejected( 'not_found' );
		}
		return $entry->to_array();
	}

	/**
	 * Grupos de preguntas sin respuesta, de más a menos frecuentes.
	 *
	 * @param Actor  $actor Persona con `bsc_chat_read`.
	 * @param string $state `open`, `resolved`, `dismissed` o `all`.
	 * @param int    $offset Posición inicial.
	 * @param int    $limit Máximo de 1 a 50.
	 * @return array{items:list<array<string,mixed>>,next_cursor:?string}
	 * @throws OperationRejected Con `forbidden` o `invalid_request`.
	 */
	public function gaps( Actor $actor, string $state, int $offset, int $limit ): array {
		self::allow( $actor, 'bsc_chat_read' );
		if ( ! in_array( $state, array( 'open', 'resolved', 'dismissed', 'all' ), true ) || $offset < 0 || $limit < 1 || $limit > 50 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$rows = $this->store->gaps( $actor->team_id, $state, $offset, $limit + 1 );
		$more = count( $rows ) > $limit;
		$rows = array_slice( $rows, 0, $limit );
		return array(
			'items'       => array_map( static fn( array $row ): array => SaveEntry::gap_view( $row ), $rows ),
			'next_cursor' => $more ? (string) ( $offset + $limit ) : null,
		);
	}

	/**
	 * Comprueba una capacidad del actor.
	 *
	 * @param Actor  $actor Persona.
	 * @param string $capability Capacidad exigida.
	 * @throws OperationRejected Con `forbidden`.
	 */
	private static function allow( Actor $actor, string $capability ): void {
		if ( ! in_array( $capability, $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
	}

	/**
	 * Recorta la pregunta; vacía si no es UTF-8 válido.
	 *
	 * @param string $question Pregunta recibida.
	 */
	private function question( string $question ): string {
		return mb_check_encoding( $question, 'UTF-8' ) ? trim( mb_substr( $question, 0, self::MAX_QUESTION, 'UTF-8' ) ) : '';
	}

	/**
	 * Registra una pregunta sin respuesta con el texto ya redactado.
	 *
	 * Antes de redactar se protegen los términos públicos del negocio (medios de pago y ciudades) y se restauran
	 * después, sin depender de mayúsculas. Si tras redactar no queda nada, cuenta contra un grupo general por tema.
	 *
	 * @param int         $team Equipo.
	 * @param string      $question Pregunta recortada.
	 * @param string|null $guess Tema probable.
	 */
	private function record( int $team, string $question, ?string $guess ): void {
		$now                = $this->clock->now()->getTimestamp();
		list( $safe, $map ) = $this->protect( $question );
		$clean              = $this->minimizer->minimize( $safe );
		$kept               = $this->minimizer->has_content( $clean ) ? $this->tokens( preg_replace( '/\[[^\]]*\]/u', ' ', strtr( $clean, $map ) ) ?? '', false ) : array();
		if ( array() === $kept ) {
			$this->store->record_gap( $team, hash( 'sha256', 'tema:' . ( $guess ?? 'general' ) ), '[contenido redactado]', $guess ?? '', $now );
			return;
		}
		$kept = array_values( array_unique( $kept ) );
		sort( $kept, SORT_STRING );
		$sample = trim( mb_substr( strtr( $clean, $map ), 0, self::MAX_SAMPLE, 'UTF-8' ) );
		$this->store->record_gap( $team, hash( 'sha256', implode( ' ', $kept ) ), $sample, $guess ?? '', $now );
	}

	/**
	 * Sustituye los términos públicos por marcas que la redacción no toca.
	 *
	 * @param string $text Pregunta.
	 * @return array{0:string,1:array<string,string>} Texto con marcas y mapa marca => escritura original.
	 */
	private function protect( string $text ): array {
		if ( null === $this->protected ) {
			$this->protected = array();
			$entries         = array();
			foreach ( explode( ';', self::PUBLIC_TERMS ) as $pair ) {
				$parts     = explode( '|', $pair );
				$entries[] = array( $parts[0], $parts[1], false );
			}
			foreach ( explode( ';', self::CITIES ) as $city ) {
				$entries[] = array( $this->fold( $city ), $city, true );
			}
			// Los términos largos primero: «contra entrega» antes que «entrega».
			usort( $entries, static fn( array $a, array $b ): int => strlen( $b[0] ) <=> strlen( $a[0] ) );
			foreach ( $entries as $entry ) {
				$class = array(
					'a' => '[aáàäâ]',
					'e' => '[eéèëê]',
					'i' => '[iíìïî]',
					'o' => '[oóòöô]',
					'u' => '[uúùüû]',
					'n' => '[nñ]',
				);
				$word  = preg_replace_callback( '/[aeioun]/', static fn( array $m ): string => $class[ $m[0] ], str_replace( ' ', '\\s+', $entry[0] ) ) ?? '';
				// Una ciudad solo se protege tras «a», «en», «de», «desde» o «para»: sin ellos puede ser un apellido o un nombre.
				$before            = $entry[2] ? '(\b(?:a|en|de|desde|para)\s+)' : '()';
				$this->protected[] = array( '/(?<![\p{L}\p{N}@._-])' . $before . $word . '(?![\p{L}\p{N}@_-]|\.\p{L})/iu', $entry[1] );
			}
		}
		$map = array();
		foreach ( $this->protected as $index => $entry ) {
			$mark = 'xqprot' . chr( 97 + intdiv( $index, 26 ) ) . chr( 97 + $index % 26 );
			$text = preg_replace_callback(
				$entry[0],
				static function ( array $found ) use ( $mark, &$map, $entry ): string {
					$map[ $mark ] = $entry[1];
					return $found[1] . $mark;
				},
				$text
			) ?? $text;
		}
		return array( $text, $map );
	}

	/**
	 * Puntaje de una entrada y palabras de la pregunta que no cubre.
	 *
	 * @param Entry $entry Entrada vigente.
	 * @param array $tokens Palabras de la pregunta, sin repetir.
	 * @param array $topics Palabras de la pregunta que sugieren cada tema.
	 * @phpstan-param list<string> $tokens
	 * @phpstan-param array<string,int> $topics
	 * @return array{score:int,uncovered:int}
	 */
	private function score( Entry $entry, array $tokens, array $topics ): array {
		$title     = $this->tokens( $entry->title, false );
		$body      = $this->tokens( $entry->body, false );
		$points    = 0;
		$uncovered = 0;
		$groups    = $this->groups_of( $entry->topic );
		foreach ( $tokens as $token ) {
			if ( $this->near_any( $title, $token ) ) {
				$points += 3;
			} elseif ( $this->near_any( $body, $token ) ) {
				++$points;
			} else {
				$gain = $this->synonym_points( $groups, $token, $title, $body );
				if ( null === $gain ) {
					++$uncovered;
				} else {
					$points += $gain;
				}
			}
		}
		return array(
			'score'     => $points > 0 && isset( $topics[ $entry->topic ] ) ? $points + 2 : $points,
			'uncovered' => $uncovered,
		);
	}

	/**
	 * Grupos de sinónimos de un tema, con las palabras normalizadas como el resto del texto.
	 *
	 * @param string $topic Tema de la entrada.
	 * @return list<array<string,int>>
	 */
	private function groups_of( string $topic ): array {
		if ( null === $this->synonym_groups ) {
			$this->synonym_groups = array();
			foreach ( self::SYNONYMS as $name => $groups ) {
				foreach ( $groups as $group ) {
					$this->synonym_groups[ $name ][] = array_flip( array_map( fn( string $word ): string => $this->stem( $word ), explode( ' ', $group ) ) );
				}
			}
		}
		return $this->synonym_groups[ $topic ] ?? array();
	}

	/**
	 * Puntos que aporta una palabra por sinónimo, o null si ningún grupo del tema la incluye.
	 *
	 * @param array  $groups Grupos del tema.
	 * @phpstan-param list<array<string,int>> $groups
	 * @param string $token Palabra de la pregunta.
	 * @param array  $title Palabras del título.
	 * @phpstan-param list<string> $title
	 * @param array  $body Palabras del cuerpo.
	 * @phpstan-param list<string> $body
	 */
	private function synonym_points( array $groups, string $token, array $title, array $body ): ?int {
		foreach ( $groups as $group ) {
			if ( ! isset( $group[ $token ] ) ) {
				continue;
			}
			$words = array_keys( $group );
			if ( array() !== array_intersect( $words, $title ) ) {
				return 3;
			}
			return array() !== array_intersect( $words, $body ) ? 1 : 0;
		}
		return null;
	}

	/**
	 * Si alguna palabra de la lista es la misma que `$token` o una variante cercana (conjugación o plural).
	 *
	 * @param array  $words Palabras de la entrada.
	 * @param string $token Palabra de la pregunta.
	 * @phpstan-param list<string> $words
	 */
	private function near_any( array $words, string $token ): bool {
		foreach ( $words as $word ) {
			if ( $word === $token ) {
				return true;
			}
			$min = min( strlen( $word ), strlen( $token ) );
			if ( $min < 4 ) {
				continue;
			}
			$common = 0;
			while ( $common < $min && $word[ $common ] === $token[ $common ] ) {
				++$common;
			}
			if ( $common >= 3 && ( $common >= $min - 1 || ( $common >= 5 && $common >= 0.6 * $min ) ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Minúsculas sin acentos.
	 *
	 * @param string $text Texto.
	 */
	private function fold( string $text ): string {
		return strtr(
			mb_strtolower( $text, 'UTF-8' ),
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
	}

	/**
	 * Cuántas palabras de la pregunta sugieren cada tema.
	 *
	 * @param array $tokens Palabras de la pregunta.
	 * @phpstan-param list<string> $tokens
	 * @return array<string,int> Solo los temas con al menos una palabra.
	 */
	private function topics_of( array $tokens ): array {
		$this->topic_words ??= array_map( fn( string $words ): array => array_flip( array_map( fn( string $word ): string => $this->stem( $word ), explode( ' ', $words ) ) ), self::LEXICON );
		$found               = array();
		foreach ( $this->topic_words as $topic => $words ) {
			$hits = count( array_filter( array_unique( $tokens ), static fn( string $token ): bool => isset( $words[ $token ] ) ) );
			if ( $hits > 0 ) {
				$found[ $topic ] = $hits;
			}
		}
		return $found;
	}

	/**
	 * Tema único que más palabras sugieren, o null si ninguno destaca.
	 *
	 * @param array $topics Palabras por tema.
	 * @phpstan-param array<string,int> $topics
	 */
	private function guess_topic( array $topics ): ?string {
		arsort( $topics );
		$names = array_keys( $topics );
		return array() === $names || ( isset( $names[1] ) && $topics[ $names[0] ] === $topics[ $names[1] ] ) ? null : $names[0];
	}

	/**
	 * Palabras con significado de un texto: minúsculas, sin acentos y en forma singular aproximada.
	 *
	 * @param string $text Texto.
	 * @param bool   $skip_places Si es verdadero, omite los nombres de ciudad.
	 * @return list<string>
	 */
	private function tokens( string $text, bool $skip_places = false ): array {
		$parts             = preg_split( '/[^a-z0-9]+/', $this->fold( $text ), -1, PREG_SPLIT_NO_EMPTY );
		$out               = array();
		$this->stopwords ??= array_flip( explode( ' ', self::STOPWORDS ) );
		if ( null === $this->places ) {
			$city         = preg_split( '/[^a-z0-9]+/', $this->fold( self::CITIES . ';' . self::AMBIGUOUS_CITIES ), -1, PREG_SPLIT_NO_EMPTY );
			$this->places = array_flip( array_map( fn( string $word ): string => $this->stem( $word ), false === $city ? array() : $city ) );
		}
		foreach ( false === $parts ? array() : $parts as $word ) {
			$stem = $this->stem( $word );
			if ( strlen( $stem ) >= 3 && ! ( isset( $this->stopwords[ $word ] ) || isset( $this->stopwords[ $stem ] ) ) && ! ctype_digit( $stem ) && ! ( $skip_places && isset( $this->places[ $stem ] ) ) ) {
				$out[] = $stem;
			}
		}
		return $out;
	}

	/**
	 * Reduce un plural a su forma aproximada de singular.
	 *
	 * @param string $word Palabra en minúsculas y sin acentos.
	 */
	private function stem( string $word ): string {
		$length = strlen( $word );
		if ( $length > 5 && str_ends_with( $word, 'es' ) ) {
			return substr( $word, 0, -2 );
		}
		return $length > 3 && str_ends_with( $word, 's' ) ? substr( $word, 0, -1 ) : $word;
	}
}
