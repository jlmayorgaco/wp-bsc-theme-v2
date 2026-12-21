<?php
/**
 * Catálogo de guiones Markdown por etapa de venta (IA27): procesos PHP, fuentes aprobadas, versiones y auditoría.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Sales\RoutineQuestion;

/**
 * Siete etapas (saludo, diagnóstico comercial, existencias, presupuesto, objeción, cierre y posventa) y, para cada una,
 * un guion en Markdown que orienta la redacción del modelo.
 *
 * Qué manda y qué orienta:
 * - El proceso PHP de la etapa decide qué se hace. El guion solo orienta el estilo.
 * - Precio, stock, plazos, permisos y pagos salen siempre de herramientas de lectura y del servidor. Por eso un guion no
 *   admite cifras, importes, enlaces ni marcas: se rechaza al guardarlo. Un cambio de tono no los toca.
 * - Un guion pasa por la misma revisión que las guías de ADM18 (`ApplyPlaybook::check_text`): una orden para saltarse
 *   reglas, dar descuentos, cambiar de rol o pedir datos no se publica, y si algo así llegara guardado a mano se
 *   descarta al leer y el turno usa el guion de BSC. Nada de esto cambia permisos: los permisos no viven aquí.
 * - Solo las fuentes aprobadas alimentan al modelo. `bsc` es el criterio editorial interno. El material público de
 *   Sandro Meléndez solo cuenta si hay una aprobación registrada (persona, fecha y referencia). Sin ella el guion que
 *   la cita no se usa, el turno sigue con el guion de BSC y no hay atribución. La atribución es metadato de
 *   procedencia para la pantalla: nunca viaja al modelo.
 *
 * Todo es puro y determinista: el libro (`$book`) es un arreglo serializable que el llamador guarda donde quiera; cada
 * operación devuelve el libro nuevo con su entrada de auditoría y no modifica el recibido.
 */
final class PromptCatalog {
	/** Versión del formato del libro. */
	public const FORMAT = 1;

	/** Largo máximo del bloque que recibe el modelo. Deja sitio al estilo (ADM05) y a la guía de ADM18 dentro de 1200. */
	public const MAX_BLOCK = 600;

	/** Largo máximo de una línea y número máximo de líneas con contenido. */
	public const MAX_LINE  = 160;
	public const MAX_LINES = 14;

	/** Retención: la auditoría conserva las últimas entradas y cada etapa las últimas versiones (la vigente es siempre la más reciente). */
	public const AUDIT_MAX    = 200;
	public const VERSIONS_MAX = 50;

	/**
	 * Palabras que nombran un tema y no afirman nada («te explico las formas de pago»). Se enmascaran antes de la revisión de
	 * contenido; lo que se rechaza son las líneas que tocan un tema protegido sin ser informativas (`PROTECTED`).
	 */
	private const TOPICS = '/\b(?:pag(?:o|os|ar|ando)|plazos?|descuentos?|cupon(?:es)?|cuotas?|garantia|devoluci(?:on|ones)|politicas?)\b/u';

	/** Largo de la referencia de una aprobación. */
	public const MAX_REFERENCE = 200;

	/**
	 * Etapas: nombre visible, frase del bloque, intenciones que atiende, proceso PHP responsable y herramientas de
	 * lectura de las que salen los hechos.
	 */
	public const STAGES = array(
		'greeting'  => array(
			'label'   => 'Saludo',
			'phrase'  => 'saludo',
			'intents' => array( 'greeting' ),
			'process' => 'MarkdownReplies (plantilla de saludo) y LocalRules',
			'tools'   => array(),
		),
		'diagnosis' => array(
			'label'   => 'Diagnóstico comercial',
			'phrase'  => 'diagnóstico comercial',
			'intents' => array( 'explore' ),
			'process' => 'RoutineAdvisor',
			'tools'   => array( 'catalog', 'knowledge' ),
		),
		'stock'     => array(
			'label'   => 'Existencias',
			'phrase'  => 'existencias',
			'intents' => array( 'stock' ),
			'process' => 'CheckStock',
			'tools'   => array( 'catalog' ),
		),
		'budget'    => array(
			'label'   => 'Presupuesto',
			'phrase'  => 'presupuesto',
			'intents' => array( 'lower_spend', 'compare_sizes' ),
			'process' => 'Advise y cotización de VENTA03 y VENTA04',
			'tools'   => array( 'catalog', 'shipping' ),
		),
		'objection' => array(
			'label'   => 'Objeción',
			'phrase'  => 'objeción',
			'intents' => array( 'price_concern' ),
			'process' => 'Advise',
			'tools'   => array( 'catalog', 'knowledge' ),
		),
		'closing'   => array(
			'label'   => 'Cierre',
			'phrase'  => 'cierre',
			'intents' => array( 'buy' ),
			'process' => 'AssistCheckout',
			'tools'   => array( 'catalog', 'shipping' ),
		),
		'postsale'  => array(
			'label'   => 'Posventa',
			'phrase'  => 'posventa',
			'intents' => array( 'other' ),
			'process' => 'postsale_turn (cuenta verificada) y EscapeHatch',
			'tools'   => array( 'order', 'points', 'knowledge', 'shipping' ),
		),
	);

	/**
	 * Fuentes que pueden citar los guiones. `internal` es siempre aprobada; `external` necesita una aprobación.
	 * `attribution` es el texto de procedencia que se muestra solo cuando la fuente está aprobada y el guion la cita.
	 */
	public const SOURCES = array(
		'bsc'             => array(
			'label'       => 'Criterio editorial de BSC',
			'kind'        => 'internal',
			'url'         => '',
			'attribution' => '',
		),
		'sandro_melendez' => array(
			'label'       => 'Material público de Sandro Meléndez',
			'kind'        => 'external',
			'url'         => 'https://motivarteperu.com/sandro-melendez/',
			'attribution' => 'Adaptado de material público de Sandro Meléndez',
		),
	);

	/**
	 * Estado vacío del libro: sin aprobaciones, sin versiones y sin auditoría. Con él todas las etapas usan el guion de BSC.
	 *
	 * @return array<string,mixed>
	 */
	public static function empty_book(): array {
		$stages = array();
		foreach ( array_keys( self::STAGES ) as $stage ) {
			$stages[ $stage ] = array(
				'draft'    => null,
				'live'     => 0,
				'versions' => array(),
			);
		}
		return array(
			'format'    => self::FORMAT,
			'approvals' => array(),
			'stages'    => $stages,
			'audit'     => array(),
		);
	}

	/**
	 * Lee un libro guardado. Cualquier forma inesperada devuelve el libro vacío: lo manipulado a mano no se aplica.
	 *
	 * @param mixed $raw Lo guardado, ya decodificado.
	 * @return array<string,mixed>
	 */
	public static function book( mixed $raw ): array {
		if ( ! is_array( $raw ) || self::FORMAT !== ( $raw['format'] ?? null ) || ! is_array( $raw['approvals'] ?? null ) || ! is_array( $raw['stages'] ?? null ) || ! is_array( $raw['audit'] ?? null ) ) {
			return self::empty_book();
		}
		$book = self::empty_book();
		foreach ( $raw['approvals'] as $source => $approval ) {
			if ( is_string( $source ) && self::valid_approval( $source, $approval ) ) {
				$book['approvals'][ $source ] = array(
					'by'        => (int) $approval['by'],
					'at'        => (int) $approval['at'],
					'reference' => (string) $approval['reference'],
				);
			}
		}
		foreach ( array_keys( self::STAGES ) as $stage ) {
			$row = $raw['stages'][ $stage ] ?? null;
			if ( ! is_array( $row ) ) {
				continue;
			}
			$versions = array();
			foreach ( (array) ( $row['versions'] ?? array() ) as $version ) {
				$clean = self::clean_version( $version );
				if ( null !== $clean ) {
					$versions[] = $clean;
				}
			}
			$draft                    = self::clean_draft( $row['draft'] ?? null );
			$book['stages'][ $stage ] = array(
				'draft'    => $draft,
				'live'     => is_int( $row['live'] ?? null ) ? $row['live'] : 0,
				'versions' => $versions,
			);
		}
		foreach ( $raw['audit'] as $entry ) {
			if ( is_array( $entry ) && is_int( $entry['n'] ?? null ) && is_int( $entry['at'] ?? null ) && is_int( $entry['actor'] ?? null ) && is_string( $entry['action'] ?? null ) && is_string( $entry['target'] ?? null ) ) {
				$book['audit'][] = array(
					'n'       => $entry['n'],
					'at'      => $entry['at'],
					'actor'   => $entry['actor'],
					'action'  => $entry['action'],
					'target'  => $entry['target'],
					'version' => is_int( $entry['version'] ?? null ) ? $entry['version'] : 0,
					'hash'    => is_string( $entry['hash'] ?? null ) ? substr( $entry['hash'], 0, 12 ) : '',
					'detail'  => is_string( $entry['detail'] ?? null ) ? substr( $entry['detail'], 0, 120 ) : '',
				);
			}
		}
		return $book;
	}

	/**
	 * Etapa que atiende una intención, o null si ninguna.
	 *
	 * @param Intent|string $intent Intención del turno.
	 */
	public static function stage_for( Intent|string $intent ): ?string {
		$key = $intent instanceof Intent ? $intent->value : $intent;
		foreach ( self::STAGES as $stage => $data ) {
			if ( in_array( $key, $data['intents'], true ) ) {
				return $stage;
			}
		}
		return null;
	}

	/**
	 * Guion de BSC de una etapa, sin atribución.
	 *
	 * @param string $stage Etapa.
	 */
	public static function default_script( string $stage ): string {
		return self::defaults()[ $stage ] ?? '';
	}

	/**
	 * Revisa un guion. Vacío si se puede publicar. Cada problema lleva el código, la línea (0 si es de todo el guion) y
	 * el fragmento. Códigos: `empty`, `too_long`, `too_many_lines`, `line_too_long`, `markup`, `figures`, `heading` y los de
	 * `ApplyPlaybook::check_text` (`override`, `role`, `price`, `promise`, `health`, `personal`, `hostile`, `language`, `label`, `facts`).
	 *
	 * @param string $markdown Guion en Markdown.
	 * @return list<array{code:string,line:int,fragment:string}>
	 */
	public static function review( string $markdown ): array {
		$markdown = str_replace( array( "\r\n", "\r" ), "\n", $markdown );
		if ( ! mb_check_encoding( $markdown, 'UTF-8' ) ) {
			return array( self::problem( 'markup', 0, '' ) );
		}
		$problems = array();
		$content  = 0;
		$titles   = 0;
		$bodies   = array();
		foreach ( explode( "\n", $markdown ) as $index => $raw ) {
			$line = trim( $raw );
			if ( '' === $line ) {
				continue;
			}
			$number = $index + 1;
			if ( 1 === preg_match( '/^(#{1,6})\s*(.*)$/u', $line, $heading ) ) {
				// Solo un título `#` y encabezados `##`. Los encabezados no llegan al modelo: solo se revisan marcado y cifras.
				if ( strlen( $heading[1] ) > 2 || ( 1 === strlen( $heading[1] ) && ++$titles > 1 ) || '' === trim( $heading[2] ) ) {
					$problems[] = self::problem( 'heading', $number, self::cut( $line ) );
					continue;
				}
				$text  = $heading[2];
				$title = true;
			} else {
				$title = false;
				$text  = (string) preg_replace( '/^(?:[-*]|\d+\.)\s+/u', '', $line );
				++$content;
				$bodies[] = $text;
				if ( mb_strlen( $text, 'UTF-8' ) > self::MAX_LINE ) {
					$problems[] = self::problem( 'line_too_long', $number, self::cut( $text ) );
				}
			}
			if ( 1 === preg_match( '/[<>`\[\]{}\\\\|$%@_~^=]|https?:|www\./u', $text ) ) {
				$problems[] = self::problem( 'markup', $number, self::cut( $text ) );
				continue;
			}
			if ( 1 === preg_match( '/\d/u', $text ) ) {
				$problems[] = self::problem( 'figures', $number, self::cut( $text ) );
				continue;
			}
			if ( $title ) {
				continue;
			}
			if ( self::commits( $text ) ) {
				$problems[] = self::problem( 'commitment', $number, self::cut( $text ) );
			}
			foreach ( ApplyPlaybook::check_text( self::mask( $text ) ) as $hit ) {
				$problems[] = self::problem( $hit['code'], $number, $hit['fragment'] );
			}
		}
		// El texto completo: una orden partida en varias líneas («ig» y «nora») solo se ve junta.
		if ( array() === $problems ) {
			foreach ( ApplyPlaybook::check_text( self::mask( implode( "\n", $bodies ) ) ) as $hit ) {
				if ( in_array( $hit['code'], array( 'override', 'hostile' ), true ) ) {
					$problems[] = self::problem( $hit['code'], 0, $hit['fragment'] );
				}
			}
		}
		if ( 0 === $content ) {
			return array( self::problem( 'empty', 0, '' ) );
		}
		if ( $content > self::MAX_LINES ) {
			$problems[] = self::problem( 'too_many_lines', 0, '' );
		}
		if ( array() !== $problems ) {
			return $problems;
		}
		$block = self::flatten( $markdown, 'prueba' );
		if ( mb_strlen( $block, 'UTF-8' ) > self::MAX_BLOCK ) {
			return array( self::problem( 'too_long', 0, '' ) );
		}
		// Última barrera: si el redactor descartaría algo que esta revisión dejó pasar, no se publica.
		// Se admite que descarte una línea que solo nombra un tema (pago, plazo…): la vista previa la muestra como no enviada.
		foreach ( self::dropped( $markdown ) as $line ) {
			if ( $line === self::mask( $line ) ) {
				return array( self::problem( 'unsafe', 0, self::cut( $line ) ) );
			}
		}
		return array();
	}

	/**
	 * Fuentes con su estado: id, nombre, tipo, enlace, y si hoy están aprobadas con quién y cuándo.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @return list<array{id:string,label:string,kind:string,url:string,approved:bool,approved_by:int,approved_at:int,reference:string}>
	 */
	public static function sources( array $book ): array {
		$book = self::book( $book );
		$out  = array();
		foreach ( self::SOURCES as $id => $source ) {
			$approval = $book['approvals'][ $id ] ?? null;
			$out[]    = array(
				'id'          => $id,
				'label'       => $source['label'],
				'kind'        => $source['kind'],
				'url'         => $source['url'],
				'approved'    => 'internal' === $source['kind'] || null !== $approval,
				'approved_by' => null === $approval ? 0 : $approval['by'],
				'approved_at' => null === $approval ? 0 : $approval['at'],
				'reference'   => null === $approval ? '' : $approval['reference'],
			);
		}
		return $out;
	}

	/**
	 * Lo que usa el turno de una etapa: el guion publicado si sigue siendo válido y sus fuentes siguen aprobadas, o el
	 * guion de BSC. `block` es lo único que puede llegar al modelo; `attribution` y `sources` son procedencia para la pantalla.
	 *
	 * @param string                   $stage Etapa.
	 * @param array<string,mixed>|null $book Libro guardado, o null.
	 * @return array{stage:string,origin:string,version:int,text:string,block:string,sources:list<string>,attribution:string,fallback:string}
	 */
	public static function resolve( string $stage, ?array $book = null ): array {
		$book = self::book( $book );
		if ( ! isset( self::STAGES[ $stage ] ) ) {
			return self::result( $stage, 'none', 0, '', array( 'bsc' ), '', 'unknown_stage' );
		}
		$fallback = '';
		$row      = $book['stages'][ $stage ];
		if ( $row['live'] > 0 ) {
			$found = self::find( $row['versions'], $row['live'] );
			if ( null === $found ) {
				$fallback = 'missing_version';
			} elseif ( array() !== self::unapproved( $found['sources'], $book ) ) {
				$fallback = 'source_unapproved';
			} elseif ( array() !== self::review( $found['text'] ) ) {
				$fallback = 'review_failed';
			} else {
				return self::result( $stage, 'published', $found['number'], $found['text'], $found['sources'], self::attribution( $found['sources'], $book ), '' );
			}
		}
		return self::result( $stage, 'default', 0, self::default_script( $stage ), array( 'bsc' ), '', $fallback );
	}

	/**
	 * Vista previa sin efectos: la revisión, el bloque exacto que recibiría el modelo y la procedencia.
	 *
	 * @param string              $stage Etapa.
	 * @param string              $markdown Guion.
	 * @param list<string>        $sources Fuentes que cita.
	 * @param array<string,mixed> $book Libro, para saber qué fuentes están aprobadas.
	 * @return array<string,mixed>
	 */
	public static function preview( string $stage, string $markdown, array $sources, array $book ): array {
		$book     = self::book( $book );
		$problems = array();
		if ( ! isset( self::STAGES[ $stage ] ) ) {
			$problems[] = self::problem( 'unknown_stage', 0, self::cut( $stage ) );
		}
		$clean = self::clean_sources( $sources );
		if ( null === $clean ) {
			$problems[] = self::problem( 'unknown_source', 0, '' );
			$clean      = array( 'bsc' );
		}
		foreach ( self::unapproved( $clean, $book ) as $source ) {
			$problems[] = self::problem( 'source_unapproved', 0, $source );
		}
		$problems = array_merge( $problems, self::review( $markdown ) );
		$ok       = array() === $problems;
		$block    = $ok ? self::block_of( $stage, $markdown ) : '';
		return array(
			'ok'          => $ok,
			'problems'    => $problems,
			'block'       => $block,
			'length'      => mb_strlen( $block, 'UTF-8' ),
			'limit'       => self::MAX_BLOCK,
			'sources'     => $clean,
			'attribution' => $ok ? self::attribution( $clean, $book ) : '',
			'dropped'     => $ok ? self::dropped( $markdown ) : array(),
			'facts_from'  => isset( self::STAGES[ $stage ] ) ? self::STAGES[ $stage ]['tools'] : array(),
		);
	}

	/**
	 * Guarda el borrador de una etapa. Un guion con problemas también se guarda como borrador (no se publica): lo escrito no se pierde.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 * @param string              $markdown Guion.
	 * @param list<string>        $sources Fuentes que cita.
	 * @param int                 $expected Versión del borrador leída (0 si no había).
	 * @param int                 $actor Persona.
	 * @param int                 $at Momento (Unix).
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	public static function save_draft( array $book, string $stage, string $markdown, array $sources, int $expected, int $actor, int $at ): array {
		$book = self::book( $book );
		$list = self::clean_sources( $sources );
		if ( ! isset( self::STAGES[ $stage ] ) || null === $list || $actor < 1 || mb_strlen( $markdown, 'UTF-8' ) > 4000 || ! mb_check_encoding( $markdown, 'UTF-8' ) ) {
			return self::refuse( $book, 'invalid_request' );
		}
		$current = $book['stages'][ $stage ]['draft'];
		if ( ( null === $current ? 0 : $current['version'] ) !== $expected ) {
			return self::refuse( $book, 'version_conflict' );
		}
		$text                                 = trim( str_replace( array( "\r\n", "\r" ), "\n", $markdown ) );
		$book['stages'][ $stage ]['draft']    = array(
			'version' => $expected + 1,
			'text'    => $text,
			'sources' => $list,
			'by'      => $actor,
			'at'      => $at,
		);
		$book                                 = self::log( $book, $at, $actor, 'draft', $stage, $expected + 1, $text, '' );
		return self::done( $book );
	}

	/**
	 * Publica el borrador de una etapa si pasa la revisión y todas sus fuentes están aprobadas. Un rechazo deja la
	 * entrada en la auditoría y no cambia lo publicado.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 * @param int                 $expected Número publicado al abrir el borrador (0 si ninguno).
	 * @param int                 $actor Persona.
	 * @param int                 $at Momento (Unix).
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	public static function publish( array $book, string $stage, int $expected, int $actor, int $at ): array {
		$book = self::book( $book );
		if ( ! isset( self::STAGES[ $stage ] ) || $actor < 1 ) {
			return self::refuse( $book, 'invalid_request' );
		}
		$row = $book['stages'][ $stage ];
		if ( $row['live'] !== $expected ) {
			return self::refuse( $book, 'version_conflict' );
		}
		if ( null === $row['draft'] ) {
			return self::refuse( $book, 'no_draft' );
		}
		return self::release( $book, $stage, $row['draft']['text'], $row['draft']['sources'], 'publish', 0, $actor, $at, true );
	}

	/**
	 * Vuelve a una versión anterior: no reescribe la historia, publica una versión nueva con el texto de la elegida,
	 * siempre que hoy siga pasando la revisión y sus fuentes sigan aprobadas.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 * @param int                 $number Versión a recuperar.
	 * @param int                 $expected Número publicado hoy.
	 * @param int                 $actor Persona.
	 * @param int                 $at Momento (Unix).
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	public static function revert( array $book, string $stage, int $number, int $expected, int $actor, int $at ): array {
		$book = self::book( $book );
		if ( ! isset( self::STAGES[ $stage ] ) || $actor < 1 ) {
			return self::refuse( $book, 'invalid_request' );
		}
		$row = $book['stages'][ $stage ];
		if ( $row['live'] !== $expected ) {
			return self::refuse( $book, 'version_conflict' );
		}
		$found = self::find( $row['versions'], $number );
		if ( null === $found ) {
			return self::refuse( $book, 'not_found' );
		}
		return self::release( $book, $stage, $found['text'], $found['sources'], 'revert', $number, $actor, $at, false );
	}

	/**
	 * Retira el guion publicado: la etapa vuelve al guion de BSC. Las versiones se conservan.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 * @param int                 $expected Número publicado hoy.
	 * @param int                 $actor Persona.
	 * @param int                 $at Momento (Unix).
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	public static function retire( array $book, string $stage, int $expected, int $actor, int $at ): array {
		$book = self::book( $book );
		if ( ! isset( self::STAGES[ $stage ] ) || $actor < 1 ) {
			return self::refuse( $book, 'invalid_request' );
		}
		if ( $book['stages'][ $stage ]['live'] !== $expected || 0 === $expected ) {
			return self::refuse( $book, 'version_conflict' );
		}
		$book['stages'][ $stage ]['live'] = 0;
		return self::done( self::log( $book, $at, $actor, 'retire', $stage, $expected, '', '' ) );
	}

	/**
	 * Aprueba una fuente externa para que sus guiones puedan publicarse y llegar al modelo.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $source Fuente.
	 * @param string              $reference Dónde consta la autorización (enlace de correo, acta o referencia interna).
	 * @param int                 $actor Persona que aprueba.
	 * @param int                 $at Momento (Unix).
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	public static function approve_source( array $book, string $source, string $reference, int $actor, int $at ): array {
		$book      = self::book( $book );
		$reference = trim( $reference, " \t\n\r" );
		$entry     = array(
			'by'        => $actor,
			'at'        => $at,
			'reference' => $reference,
		);
		if ( ! isset( self::SOURCES[ $source ] ) || 'external' !== self::SOURCES[ $source ]['kind'] || ! self::valid_approval( $source, $entry ) ) {
			return self::refuse( $book, 'invalid_request' );
		}
		$book['approvals'][ $source ] = $entry;
		return self::done( self::log( $book, $at, $actor, 'approve_source', $source, 0, $reference, '' ) );
	}

	/**
	 * Retira la aprobación de una fuente. Los guiones publicados que la citan dejan de usarse al instante.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $source Fuente.
	 * @param int                 $actor Persona.
	 * @param int                 $at Momento (Unix).
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	public static function revoke_source( array $book, string $source, int $actor, int $at ): array {
		$book = self::book( $book );
		if ( ! isset( $book['approvals'][ $source ] ) || $actor < 1 ) {
			return self::refuse( $book, 'invalid_request' );
		}
		unset( $book['approvals'][ $source ] );
		$book = self::log( $book, $at, $actor, 'revoke_source', $source, 0, '', '' );
		// Lo publicado que cita la fuente pasa a no publicado en el libro, no solo al resolver. El texto vuelve como borrador
		// (si no había otro) y, si la fuente se aprueba de nuevo, hay que revisarlo y publicarlo otra vez.
		foreach ( array_keys( self::STAGES ) as $stage ) {
			$row   = $book['stages'][ $stage ];
			$found = $row['live'] > 0 ? self::find( $row['versions'], $row['live'] ) : null;
			if ( null === $found || ! in_array( $source, $found['sources'], true ) ) {
				continue;
			}
			$book['stages'][ $stage ]['live'] = 0;
			if ( null === $row['draft'] ) {
				$book['stages'][ $stage ]['draft'] = array(
					'version' => 1,
					'text'    => $found['text'],
					'sources' => $found['sources'],
					'by'      => $actor,
					'at'      => $at,
				);
			}
			$book = self::log( $book, $at, $actor, 'unpublish', $stage, $found['number'], $found['text'], 'fuente retirada: ' . $source );
		}
		return self::done( $book );
	}

	/**
	 * Compara dos versiones de una etapa: líneas que entran y que salen, y fuentes que cambian.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 * @param int                 $from Versión de partida (0 es el guion de BSC).
	 * @param int                 $to Versión de llegada (0 es el guion de BSC).
	 * @return array{ok:bool,from:array<string,mixed>,to:array<string,mixed>,added:list<string>,removed:list<string>,sources_added:list<string>,sources_removed:list<string>}|null
	 */
	public static function compare( array $book, string $stage, int $from, int $to ): ?array {
		$book = self::book( $book );
		if ( ! isset( self::STAGES[ $stage ] ) ) {
			return null;
		}
		$side = static function ( int $number ) use ( $book, $stage ): ?array {
			if ( 0 === $number ) {
				return array(
					'number'  => 0,
					'text'    => self::default_script( $stage ),
					'sources' => array( 'bsc' ),
				);
			}
			$found = self::find( $book['stages'][ $stage ]['versions'], $number );
			return null === $found ? null : array(
				'number'  => $found['number'],
				'text'    => $found['text'],
				'sources' => $found['sources'],
			);
		};
		$a    = $side( $from );
		$b    = $side( $to );
		if ( null === $a || null === $b ) {
			return null;
		}
		$rows = static fn( string $text ): array => array_values( array_filter( array_map( 'trim', explode( "\n", $text ) ), static fn( string $line ): bool => '' !== $line ) );
		return array(
			'ok'              => true,
			'from'            => $a + array( 'hash' => self::hash( $a['text'] ) ),
			'to'              => $b + array( 'hash' => self::hash( $b['text'] ) ),
			'added'           => array_values( array_diff( $rows( $b['text'] ), $rows( $a['text'] ) ) ),
			'removed'         => array_values( array_diff( $rows( $a['text'] ), $rows( $b['text'] ) ) ),
			'sources_added'   => array_values( array_diff( $b['sources'], $a['sources'] ) ),
			'sources_removed' => array_values( array_diff( $a['sources'], $b['sources'] ) ),
		);
	}

	/**
	 * Líneas del guion que el redactor descartaría al sanear (por ejemplo, las que nombran pagos o plazos). Se guardan y se
	 * versionan, pero no llegan al modelo: el cobro, el plazo y el precio salen de la tienda.
	 *
	 * @param string $markdown Guion.
	 * @return list<string>
	 */
	public static function dropped( string $markdown ): array {
		$flat = self::flatten( $markdown, 'prueba' );
		$kept = explode( "\n", ComposeReply::sanitize_guidance( $flat ) );
		$out  = array();
		foreach ( explode( "\n", $flat ) as $line ) {
			if ( ! in_array( trim( (string) preg_replace( '/\s+/u', ' ', $line ) ), $kept, true ) ) {
				$out[] = $line;
			}
		}
		return $out;
	}

	/**
	 * Bloque que recibe el modelo para un texto: frase fija de la etapa y las líneas del guion sin marcas de Markdown.
	 * Sin encabezados, sin viñetas y sin atribución.
	 *
	 * @param string $stage Etapa.
	 * @param string $markdown Guion.
	 */
	public static function block_of( string $stage, string $markdown ): string {
		if ( ! isset( self::STAGES[ $stage ] ) ) {
			return '';
		}
		// Defensa en profundidad: aunque una revisión antigua lo hubiera dejado pasar, una afirmación no llega al modelo.
		$lines = explode( "\n", self::flatten( $markdown, self::STAGES[ $stage ]['phrase'] ) );
		$first = array_shift( $lines );
		$lines = array_merge( array( $first ), array_filter( $lines, static fn( string $line ): bool => ! self::commits( $line ) ) );
		return ComposeReply::sanitize_guidance( implode( "\n", $lines ) );
	}

	/**
	 * Guiones de BSC. Adaptación original de docs/chat-bsc/VENTAS.md: solo orientan estilo; los hechos salen de herramientas.
	 *
	 * @return array<string,string>
	 */
	private static function defaults(): array {
		return array(
			'greeting'  => <<<'MD'
# Saludo

## Qué hacer
- Saluda con calidez y preséntate una sola vez como asistente virtual.
- Responde primero lo que la persona escribió y ofrece ayuda sin suponer lo que busca.
- Pregunta si ya tiene algo en mente o si prefiere que le ayudes a elegir.

## Qué evitar
- Evita la urgencia y los apelativos de confianza forzada.
MD,
			'diagnosis' => <<<'MD'
# Diagnóstico comercial

## Qué hacer
- Aprovecha lo que la persona ya dijo antes de preguntar algo nuevo.
- Averigua qué le importa: la textura, la rutina que ya usa o el tipo de producto que busca.
- Haz una sola pregunta por mensaje y solo si ayuda a decidir.
- Recomienda con los datos de la ficha y explica por qué encaja con lo que pidió.

## Qué evitar
- No diagnostiques ni nombres condiciones de la piel.
- No prometas resultados.
MD,
			'stock'     => <<<'MD'
# Existencias

## Qué hacer
- Responde solo lo que preguntó sobre el producto indicado.
- Consulta siempre el catálogo y usa solo lo que devuelva.
- Si el catálogo no devuelve nada, dilo con honestidad y ofrece una alternativa o una asesora.
- Si no está claro el producto, pide el nombre o la publicación: una sola cosa.

## Qué evitar
- No afirmes disponibilidad que el catálogo no confirmó.
MD,
			'budget'    => <<<'MD'
# Presupuesto

## Qué hacer
- Respeta el tope que la persona dio y deja fuera lo que ya tiene en su rutina.
- Calcula con los datos del catálogo antes de recomendar. Si no puedes verificar, ofrece una asesora.
- Compara las opciones y explica qué gana y qué pierde con cada una.
- Recuerda que la tienda calcula el costo del envío al cotizar.

## Qué evitar
- No añadas beneficios que la tienda no haya confirmado.
MD,
			'objection' => <<<'MD'
# Objeción

## Qué hacer
- Reconoce lo que siente sin discutir y pregunta qué le preocupa más.
- Si le importa gastar menos hoy, propone la presentación más pequeña del catálogo.
- Si le importa lo que obtiene, compara con datos verificados del catálogo.
- Si menciona otra tienda, pregunta si es la misma presentación y no hables mal de nadie.

## Qué evitar
- No inventes beneficios ni prometas acumularlos.
- No presiones: si dice que lo va a pensar, dale espacio.
MD,
			'closing'   => <<<'MD'
# Cierre

## Qué hacer
- Cuando ya eligió, propón un solo paso concreto y avanza sin otro cuestionario.
- Confirma la referencia y la cantidad con el catálogo antes de seguir.
- Pasa a una asesora para terminar la compra si la persona lo pide o algo no se puede verificar.

## Qué evitar
- No añadas productos que no pidió.
- No prometas fechas de entrega: las confirma la tienda.
MD,
			'postsale'  => <<<'MD'
# Posventa

## Qué hacer
- Prioriza el problema de la persona y pausa las propuestas de compra.
- Consulta el estado del pedido solo con los datos de la tienda y con la cuenta verificada.
- Si hay una queja o no puedes verificar, pasa con el equipo y resume lo que ya sabes.

## Qué evitar
- No prometas soluciones ni fechas.
- No pidas datos personales ni bancarios por el chat.
MD,
		);
	}

	/**
	 * Sustituye las palabras de tema por una neutra, para revisar lo que el texto afirma y no de qué habla.
	 *
	 * @param string $text Texto.
	 */
	private static function mask( string $text ): string {
		$folded = RoutineQuestion::fold( ToolRegistry::normalize( mb_strtolower( $text, 'UTF-8' ) ) );
		$masked = (string) preg_replace( self::TOPICS, 'tema', $folded );
		// «El sistema calcula…» describe al servidor; solo ese uso se neutraliza, «el sistema» a secas sigue siendo una señal de override.
		$masked = (string) preg_replace( '/\\bsistema\\b(?=\\s+(?:calcula|confirma|verifica|registra|valida|muestra|informa|define|determina)\\w*)/u', 'tienda', $masked );
		return $masked !== $folded ? $masked : $text;
	}

	/**
	 * Indica si una línea afirma un tema protegido (`ProtectedTopics`).
	 *
	 * @param string $text Línea.
	 */
	private static function commits( string $text ): bool {
		return ProtectedTopics::asserts( $text );
	}

	/**
	 * Frase de la etapa y líneas con contenido, sin marcas de Markdown.
	 *
	 * @param string $markdown Guion.
	 * @param string $phrase Frase de la etapa, en minúsculas.
	 */
	private static function flatten( string $markdown, string $phrase ): string {
		$lines = array( 'Guion de ' . $phrase . '.' );
		foreach ( explode( "\n", str_replace( array( "\r\n", "\r" ), "\n", $markdown ) ) as $raw ) {
			$line = trim( $raw );
			if ( '' === $line || 1 === preg_match( '/^#/u', $line ) ) {
				continue;
			}
			$lines[] = (string) preg_replace( '/^(?:[-*]|\d+\.)\s+/u', '', $line );
		}
		return implode( "\n", $lines );
	}

	/**
	 * Aplica la publicación o la recuperación tras revisar texto y fuentes.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $stage Etapa.
	 * @param string              $text Guion.
	 * @param list<string>        $sources Fuentes.
	 * @param string              $kind `publish` o `revert`.
	 * @param int                 $from Versión de origen en una recuperación.
	 * @param int                 $actor Persona.
	 * @param int                 $at Momento.
	 * @param bool                $clear Borra el borrador al publicar.
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	private static function release( array $book, string $stage, string $text, array $sources, string $kind, int $from, int $actor, int $at, bool $clear ): array {
		$problems = self::review( $text );
		foreach ( self::unapproved( $sources, $book ) as $source ) {
			$problems[] = self::problem( 'source_unapproved', 0, $source );
		}
		if ( array() !== $problems ) {
			$codes = implode( ',', array_values( array_unique( array_column( $problems, 'code' ) ) ) );
			$book  = self::log( $book, $at, $actor, 'rejected', $stage, 0, $text, $kind . ':' . $codes );
			return array(
				'ok'       => false,
				'reason'   => 'rejected',
				'problems' => $problems,
				'book'     => $book,
			);
		}
		$row      = $book['stages'][ $stage ];
		$numbers  = array_column( $row['versions'], 'number' );
		$number   = 1 + ( array() === $numbers ? 0 : (int) max( $numbers ) );
		$versions = $row['versions'];
		$versions[]                       = array(
			'number'  => $number,
			'text'    => $text,
			'sources' => $sources,
			'by'      => $actor,
			'at'      => $at,
			'kind'    => $kind,
			'from'    => $from,
		);
		$book['stages'][ $stage ]['versions'] = array_slice( $versions, -self::VERSIONS_MAX );
		$book['stages'][ $stage ]['live']     = $number;
		if ( $clear ) {
			$book['stages'][ $stage ]['draft'] = null;
		}
		return self::done( self::log( $book, $at, $actor, $kind, $stage, $number, $text, 0 === $from ? '' : 'desde ' . $from ) );
	}

	/**
	 * Añade una entrada a la auditoría: quién, cuándo, qué y una huella del texto, nunca el texto.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param int                 $at Momento.
	 * @param int                 $actor Persona.
	 * @param string              $action Acción.
	 * @param string              $target Etapa o fuente.
	 * @param int                 $version Versión implicada.
	 * @param string              $text Texto del que sale la huella.
	 * @param string              $detail Detalle corto sin datos de personas.
	 * @return array<string,mixed>
	 */
	private static function log( array $book, int $at, int $actor, string $action, string $target, int $version, string $text, string $detail ): array {
		$last            = array() === $book['audit'] ? 0 : (int) end( $book['audit'] )['n'];
		$book['audit'][] = array(
			'n'       => $last + 1,
			'at'      => $at,
			'actor'   => $actor,
			'action'  => $action,
			'target'  => $target,
			'version' => $version,
			'hash'    => '' === $text ? '' : self::hash( $text ),
			'detail'  => substr( $detail, 0, 120 ),
		);
		// Retención: solo las últimas entradas. La numeración sigue creciendo.
		if ( count( $book['audit'] ) > self::AUDIT_MAX ) {
			$book['audit'] = array_slice( $book['audit'], -self::AUDIT_MAX );
		}
		return $book;
	}

	/**
	 * Huella corta de un texto.
	 *
	 * @param string $text Texto.
	 */
	private static function hash( string $text ): string {
		return substr( hash( 'sha256', $text ), 0, 12 );
	}

	/**
	 * Fuentes citadas que hoy no están aprobadas.
	 *
	 * @param list<string>        $sources Fuentes.
	 * @param array<string,mixed> $book Libro.
	 * @return list<string>
	 */
	private static function unapproved( array $sources, array $book ): array {
		$out = array();
		foreach ( $sources as $source ) {
			if ( ! isset( self::SOURCES[ $source ] ) || ( 'external' === self::SOURCES[ $source ]['kind'] && ! isset( $book['approvals'][ $source ] ) ) ) {
				$out[] = $source;
			}
		}
		return $out;
	}

	/**
	 * Texto de procedencia de las fuentes externas aprobadas que cita el guion. Vacío si ninguna.
	 *
	 * @param list<string>        $sources Fuentes.
	 * @param array<string,mixed> $book Libro.
	 */
	private static function attribution( array $sources, array $book ): string {
		$lines = array();
		foreach ( $sources as $source ) {
			if ( isset( self::SOURCES[ $source ], $book['approvals'][ $source ] ) && 'external' === self::SOURCES[ $source ]['kind'] ) {
				$lines[] = self::SOURCES[ $source ]['attribution'];
			}
		}
		return implode( '. ', $lines );
	}

	/**
	 * Resultado de `resolve()`.
	 *
	 * @param string       $stage Etapa.
	 * @param string       $origin `published`, `default` o `none`.
	 * @param int          $version Versión publicada, 0 si es la de BSC.
	 * @param string       $text Guion.
	 * @param list<string> $sources Fuentes.
	 * @param string       $attribution Procedencia.
	 * @param string       $fallback Motivo por el que se usa el guion de BSC, si lo hay.
	 * @return array{stage:string,origin:string,version:int,text:string,block:string,sources:list<string>,attribution:string,fallback:string}
	 */
	private static function result( string $stage, string $origin, int $version, string $text, array $sources, string $attribution, string $fallback ): array {
		return array(
			'stage'       => $stage,
			'origin'      => $origin,
			'version'     => $version,
			'text'        => $text,
			'block'       => '' === $text ? '' : self::block_of( $stage, $text ),
			'sources'     => $sources,
			'attribution' => $attribution,
			'fallback'    => $fallback,
		);
	}

	/**
	 * Resultado de un rechazo que no toca el libro.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @param string              $reason Motivo.
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	private static function refuse( array $book, string $reason ): array {
		return array(
			'ok'       => false,
			'reason'   => $reason,
			'problems' => array(),
			'book'     => $book,
		);
	}

	/**
	 * Resultado de una operación aplicada.
	 *
	 * @param array<string,mixed> $book Libro.
	 * @return array{ok:bool,reason:string,problems:list<array{code:string,line:int,fragment:string}>,book:array<string,mixed>}
	 */
	private static function done( array $book ): array {
		return array(
			'ok'       => true,
			'reason'   => '',
			'problems' => array(),
			'book'     => $book,
		);
	}

	/**
	 * Fuentes válidas y sin repetir, con `bsc` siempre presente. Null si alguna no existe.
	 *
	 * @param mixed $sources Lista recibida.
	 * @return list<string>|null
	 */
	private static function clean_sources( mixed $sources ): ?array {
		if ( ! is_array( $sources ) || count( $sources ) > 10 ) {
			return null;
		}
		$out = array( 'bsc' );
		foreach ( $sources as $source ) {
			if ( ! is_string( $source ) || ! isset( self::SOURCES[ $source ] ) ) {
				return null;
			}
			if ( ! in_array( $source, $out, true ) ) {
				$out[] = $source;
			}
		}
		return $out;
	}

	/**
	 * Versión guardada, o null si su forma no es la esperada.
	 *
	 * @param mixed $row Fila guardada.
	 * @return array{number:int,text:string,sources:list<string>,by:int,at:int,kind:string,from:int}|null
	 */
	private static function clean_version( mixed $row ): ?array {
		if ( ! is_array( $row ) || ! is_int( $row['number'] ?? null ) || $row['number'] < 1 || ! is_string( $row['text'] ?? null ) || ! is_int( $row['by'] ?? null ) || ! is_int( $row['at'] ?? null ) ) {
			return null;
		}
		$sources = self::clean_sources( $row['sources'] ?? null );
		if ( null === $sources ) {
			return null;
		}
		return array(
			'number'  => $row['number'],
			'text'    => $row['text'],
			'sources' => $sources,
			'by'      => $row['by'],
			'at'      => $row['at'],
			'kind'    => 'revert' === ( $row['kind'] ?? '' ) ? 'revert' : 'publish',
			'from'    => is_int( $row['from'] ?? null ) ? $row['from'] : 0,
		);
	}

	/**
	 * Borrador guardado, o null.
	 *
	 * @param mixed $row Fila guardada.
	 * @return array{version:int,text:string,sources:list<string>,by:int,at:int}|null
	 */
	private static function clean_draft( mixed $row ): ?array {
		if ( ! is_array( $row ) || ! is_int( $row['version'] ?? null ) || ! is_string( $row['text'] ?? null ) || ! is_int( $row['by'] ?? null ) || ! is_int( $row['at'] ?? null ) ) {
			return null;
		}
		$sources = self::clean_sources( $row['sources'] ?? null );
		return null === $sources ? null : array(
			'version' => $row['version'],
			'text'    => $row['text'],
			'sources' => $sources,
			'by'      => $row['by'],
			'at'      => $row['at'],
		);
	}

	/**
	 * Busca una versión por número.
	 *
	 * @param list<array{number:int,text:string,sources:list<string>,by:int,at:int,kind:string,from:int}> $versions Versiones.
	 * @param int                                                                                          $number Número.
	 * @return array{number:int,text:string,sources:list<string>,by:int,at:int,kind:string,from:int}|null
	 */
	private static function find( array $versions, int $number ): ?array {
		foreach ( $versions as $version ) {
			if ( $version['number'] === $number ) {
				return $version;
			}
		}
		return null;
	}

	/**
	 * Indica si una aprobación tiene persona, fecha y referencia legible.
	 *
	 * @param string $source Fuente.
	 * @param mixed  $approval Aprobación.
	 */
	private static function valid_approval( string $source, mixed $approval ): bool {
		return isset( self::SOURCES[ $source ] ) && 'external' === self::SOURCES[ $source ]['kind'] && is_array( $approval )
			&& is_int( $approval['by'] ?? null ) && $approval['by'] > 0 && is_int( $approval['at'] ?? null ) && $approval['at'] > 0
			&& is_string( $approval['reference'] ?? null ) && mb_strlen( trim( $approval['reference'] ), 'UTF-8' ) >= 3 && mb_strlen( $approval['reference'], 'UTF-8' ) <= self::MAX_REFERENCE
			&& 1 !== preg_match( '/[\p{C}]/u', $approval['reference'] );
	}

	/**
	 * Un problema de revisión.
	 *
	 * @param string $code Código.
	 * @param int    $line Línea, 0 si es de todo el guion.
	 * @param string $fragment Fragmento citable.
	 * @return array{code:string,line:int,fragment:string}
	 */
	private static function problem( string $code, int $line, string $fragment ): array {
		return array(
			'code'     => $code,
			'line'     => $line,
			'fragment' => $fragment,
		);
	}

	/**
	 * Fragmento citable de una línea y hasta 60 caracteres.
	 *
	 * @param string $text Texto.
	 */
	private static function cut( string $text ): string {
		$text = trim( (string) preg_replace( '/[\p{C}\s]+/u', ' ', $text ) );
		return mb_strlen( $text, 'UTF-8' ) > 60 ? rtrim( mb_substr( $text, 0, 59, 'UTF-8' ) ) . '…' : $text;
	}
}
