<?php
/**
 * Entrada aprobada de la base de conocimiento.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Knowledge;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Una respuesta aprobada con su fuente, su vigencia y su estado.
 *
 * Solo una entrada publicada y vigente puede usarse para responder. La vigencia son días completos de
 * America/Bogota: `valid_from` es el inicio del primer día y `valid_until` el inicio del día siguiente al último
 * (exclusivo), ambos en segundos Unix UTC; cero significa sin límite. El texto es siempre texto plano.
 * Dominio puro: no depende de WordPress ni de la base de datos.
 */
final readonly class Entry {
	/** Temas aprobados. */
	public const TOPICS = array( 'envios', 'devoluciones', 'bubble_points', 'pagos', 'talleres', 'producto' );

	/** Tema aparte de los pares de productos aprobados por una persona (IA30). Nunca responde preguntas: lo lee `ApprovedPairs`. */
	public const PAIR_TOPIC = 'compatibilidad';

	/** Estados de una entrada. */
	public const STATUSES = array( 'draft', 'published' );

	public const MAX_TITLE  = 120;
	public const MAX_BODY   = 1200;
	public const MAX_SOURCE = 200;

	/** Zona horaria con la que se cuenta la vigencia. */
	public const ZONE = 'America/Bogota';

	/**
	 * Valida el conjunto completo; una entrada inválida no existe.
	 *
	 * @param int    $id Identificador; cero antes de guardar.
	 * @param int    $team_id Equipo propietario.
	 * @param string $topic Tema aprobado.
	 * @param string $title Título en texto plano.
	 * @param string $body Respuesta en texto plano.
	 * @param string $source Fuente de la respuesta.
	 * @param string $status Borrador o publicada.
	 * @param int    $valid_from Inicio de vigencia (UTC) o cero.
	 * @param int    $valid_until Fin exclusivo de vigencia (UTC) o cero.
	 * @param int    $version Versión para el control de ediciones simultáneas.
	 * @param int    $updated_by Persona que guardó.
	 * @param int    $updated_at Momento del guardado (UTC).
	 * @throws InvalidArgumentException Con un código estable si algún campo no es válido.
	 */
	public function __construct(
		public int $id,
		public int $team_id,
		public string $topic,
		public string $title,
		public string $body,
		public string $source,
		public string $status,
		public int $valid_from,
		public int $valid_until,
		public int $version,
		public int $updated_by,
		public int $updated_at
	) {
		if ( $id < 0 || $team_id < 1 || $version < 1 || $updated_by < 0 || $updated_at < 0 ) {
			throw new InvalidArgumentException( 'invalid_scope' );
		}
		if ( ! in_array( $topic, self::TOPICS, true ) && self::PAIR_TOPIC !== $topic ) {
			throw new InvalidArgumentException( 'invalid_topic' );
		}
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			throw new InvalidArgumentException( 'invalid_status' );
		}
		if ( '' === $title || mb_strlen( $title, 'UTF-8' ) > self::MAX_TITLE ) {
			throw new InvalidArgumentException( 'invalid_title' );
		}
		if ( '' === $body || mb_strlen( $body, 'UTF-8' ) > self::MAX_BODY ) {
			throw new InvalidArgumentException( 'invalid_body' );
		}
		if ( mb_strlen( $source, 'UTF-8' ) > self::MAX_SOURCE || ( 'published' === $status && '' === $source ) ) {
			throw new InvalidArgumentException( 'invalid_source' );
		}
		if ( $valid_from < 0 || $valid_until < 0 || ( $valid_from > 0 && $valid_until > 0 && $valid_until <= $valid_from ) ) {
			throw new InvalidArgumentException( 'invalid_window' );
		}
	}

	/**
	 * Valida un texto como texto plano y lo normaliza.
	 *
	 * Rechaza cualquier marca (`<` seguido de letra, `/`, `!` o `?`: etiquetas, comentarios, instrucciones de
	 * proceso) en lugar de repararla, para no recortar texto legítimo. Un `<` o `>` suelto (`<24h`, `<5 kg`, `<3`,
	 * `>$150.000`) se conserva tal cual. Quita los caracteres de control y de formato (también los invisibles) y
	 * unifica los espacios. Las entidades como `&lt;` no se decodifican. Una instrucción escrita en el texto sigue
	 * siendo texto: quien lo use debe escaparlo al mostrarlo y tratarlo como dato ante un modelo.
	 *
	 * @param string $text Texto recibido.
	 * @param bool   $single_line Si es verdadero, también une los saltos de línea.
	 * @return string Texto plano; vacío si no era UTF-8 válido.
	 * @throws InvalidArgumentException Con `markup_not_allowed` si trae marcas.
	 */
	public static function plain( string $text, bool $single_line = false ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return '';
		}
		$text = preg_replace( '/[^\P{C}\n\r\t]/u', '', $text ) ?? '';
		if ( 1 === preg_match( '/<[a-zA-Z\/!?]/', $text ) ) {
			throw new InvalidArgumentException( 'markup_not_allowed' );
		}
		$text = str_replace( array( "\r\n", "\r" ), "\n", $text );
		if ( $single_line ) {
			return trim( preg_replace( '/\s+/u', ' ', $text ) ?? '' );
		}
		$text = preg_replace( '/[ \t]+/u', ' ', $text ) ?? '';
		$text = preg_replace( '/ ?\n ?/u', "\n", $text ) ?? '';
		$text = preg_replace( '/\n{3,}/u', "\n\n", $text ) ?? '';
		return trim( $text );
	}

	/**
	 * Inicio de un día de Bogotá, en segundos Unix UTC.
	 *
	 * @param string $date Fecha AAAA-MM-DD entre 2000 y 2100.
	 * @throws InvalidArgumentException Con `invalid_date` si no es una fecha real.
	 */
	public static function day_start( string $date ): int {
		$zone = new DateTimeZone( self::ZONE );
		$day  = 1 === preg_match( '/^(20[0-9]{2}|2100)-[0-9]{2}-[0-9]{2}$/D', $date ) ? DateTimeImmutable::createFromFormat( '!Y-m-d', $date, $zone ) : false;
		if ( false === $day || $day->format( 'Y-m-d' ) !== $date ) {
			throw new InvalidArgumentException( 'invalid_date' );
		}
		return $day->getTimestamp();
	}

	/**
	 * Inicio del día siguiente a una fecha de Bogotá: el fin exclusivo de ese día.
	 *
	 * @param string $date Fecha AAAA-MM-DD.
	 * @throws InvalidArgumentException Con `invalid_date` si no es una fecha real.
	 */
	public static function day_end( string $date ): int {
		self::day_start( $date );
		$day = DateTimeImmutable::createFromFormat( '!Y-m-d', $date, new DateTimeZone( self::ZONE ) );
		return false === $day ? 0 : $day->modify( '+1 day' )->getTimestamp();
	}

	/**
	 * Fecha de Bogotá de un momento.
	 *
	 * @param int $moment Segundos Unix UTC.
	 */
	public static function day_label( int $moment ): string {
		return ( new DateTimeImmutable( '@' . $moment ) )->setTimezone( new DateTimeZone( self::ZONE ) )->format( 'Y-m-d' );
	}

	/**
	 * Momento en ISO 8601 con la hora de Bogotá.
	 *
	 * @param int $moment Segundos Unix UTC.
	 */
	public static function moment( int $moment ): string {
		return ( new DateTimeImmutable( '@' . $moment ) )->setTimezone( new DateTimeZone( self::ZONE ) )->format( 'c' );
	}

	/**
	 * Si puede usarse para responder en un momento dado: publicada y dentro de su vigencia.
	 *
	 * @param int $now Segundos Unix UTC.
	 */
	public function live_at( int $now ): bool {
		return 'published' === $this->status
			&& ( 0 === $this->valid_from || $now >= $this->valid_from )
			&& ( 0 === $this->valid_until || $now < $this->valid_until );
	}

	/**
	 * Lista explícita de campos públicos de la entrada.
	 *
	 * @return array{id:int,topic:string,title:string,body:string,format:string,source:string,status:string,valid_from:?string,valid_until:?string,version:int,updated_at:string}
	 */
	public function to_array(): array {
		return array(
			'id'          => $this->id,
			'topic'       => $this->topic,
			'title'       => $this->title,
			'body'        => $this->body,
			'format'      => 'plain',
			'source'      => $this->source,
			'status'      => $this->status,
			'valid_from'  => $this->valid_from > 0 ? self::day_label( $this->valid_from ) : null,
			'valid_until' => $this->valid_until > 0 ? self::day_label( $this->valid_until - 1 ) : null,
			'version'     => $this->version,
			'updated_at'  => self::moment( $this->updated_at ),
		);
	}
}
