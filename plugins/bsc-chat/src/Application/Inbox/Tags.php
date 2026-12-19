<?php
/**
 * Etiquetas de conversación y filtros guardados de la bandeja.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\Data\CommandInput;
use BSC\Chat\Application\OperationRejected;
use Closure;

/**
 * Etiquetas libres por hilo (clave plegada y texto visible) y filtros que cada persona guarda con nombre.
 *
 * Las etiquetas y los filtros solo contienen texto corto validado por lista permitida:
 * nunca mensajes ni datos de clientas.
 */
final readonly class Tags {
	/** Etiquetas por conversación. */
	public const MAX_PER_THREAD = 8;

	/** Filtros guardados por persona. */
	public const MAX_FILTERS = 20;

	/** Bytes máximos del filtro serializado: cabe en `saved_filters.filter_json` (VARCHAR 600). */
	public const MAX_FILTER_BYTES = 600;

	/** Letras con tilde que se pliegan a su letra base, igual que las colaciones `_ci` de MySQL. Sin intl es la única fuente. */
	private const FOLD = array(
		'á' => 'a', 'à' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a', 'ā' => 'a', 'ă' => 'a', 'ą' => 'a',
		'ç' => 'c', 'ć' => 'c', 'č' => 'c', 'ď' => 'd', 'đ' => 'd',
		'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'ē' => 'e', 'ė' => 'e', 'ę' => 'e', 'ě' => 'e',
		'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ĩ' => 'i', 'ī' => 'i', 'į' => 'i',
		'ñ' => 'n', 'ń' => 'n', 'ň' => 'n', 'ł' => 'l',
		'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o', 'ø' => 'o', 'ō' => 'o', 'ő' => 'o',
		'ř' => 'r', 'š' => 's', 'ś' => 's', 'ş' => 's', 'ť' => 't',
		'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ũ' => 'u', 'ū' => 'u', 'ů' => 'u', 'ű' => 'u', 'ų' => 'u',
		'ý' => 'y', 'ÿ' => 'y', 'ž' => 'z', 'ź' => 'z', 'ż' => 'z',
	);

	/** Estados que un filtro puede pedir. */
	private const STATES = array( 'bot', 'waiting', 'human', 'resolved' );

	/**
	 * Recibe los cierres del almacén.
	 *
	 * @param Closure $allows Política de acceso al hilo, igual que en AddNote.
	 * @param Closure $scope Hilo del equipo: devuelve su responsable o null si no existe en el equipo.
	 * @param Closure $tags Etiquetas del hilo.
	 * @param Closure $put_tags Reemplaza las etiquetas del hilo.
	 * @param Closure $catalog Etiquetas en uso en el equipo.
	 * @param Closure $filters Filtros de una persona.
	 * @param Closure $put_filters Reemplaza los filtros de una persona.
	 * @phpstan-param Closure(int,string,int,int,string,?int):bool $allows Persona, capacidad, cuenta, equipo, canal y responsable.
	 * @phpstan-param Closure(string,int):?array{owner:?int} $scope Hilo y equipo.
	 * @phpstan-param Closure(string,int):list<array{tag:string,label:string}> $tags Hilo y equipo. `tag` es la clave plegada y `label` el texto visible.
	 * @phpstan-param Closure(string,int,list<array{tag:string,label:string}>):void $put_tags Hilo, equipo y etiquetas.
	 * @phpstan-param Closure(int):list<array{tag:string,label:string}> $catalog Equipo.
	 * @phpstan-param Closure(int,int):list<array{name:string,filter:array<string,mixed>}> $filters Equipo y persona.
	 * @phpstan-param Closure(int,int,list<array{name:string,filter:array<string,mixed>}>):void $put_filters Equipo, persona y filtros.
	 */
	public function __construct(
		private Closure $allows,
		private Closure $scope,
		private Closure $tags,
		private Closure $put_tags,
		private Closure $catalog,
		private Closure $filters,
		private Closure $put_filters
	) {}

	/**
	 * Añade una etiqueta al hilo. Repetirla no cambia nada.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $thread Hilo.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 * @param string $tag Etiqueta escrita por la persona.
	 * @return list<array{tag:string,label:string}> Etiquetas del hilo.
	 * @throws OperationRejected Si la etiqueta, el hilo o el permiso no son válidos, o se alcanzó el límite.
	 */
	public function add( Actor $actor, string $thread, int $account, string $channel, string $tag ): array {
		$label = self::normalize( $tag );
		$key   = self::tag_key( $label );
		$this->authorize( $actor, $thread, $account, $channel );
		$current = ( $this->tags )( $thread, $actor->team_id );
		if ( in_array( $key, array_column( $current, 'tag' ), true ) ) {
			return $current;
		}
		if ( count( $current ) >= self::MAX_PER_THREAD ) {
			throw new OperationRejected( 'limit_reached' );
		}
		$current[] = array(
			'tag'   => $key,
			'label' => $label,
		);
		( $this->put_tags )( $thread, $actor->team_id, $current );
		return $current;
	}

	/**
	 * Quita una etiqueta del hilo.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $thread Hilo.
	 * @param int    $account Cuenta verificada por el servidor.
	 * @param string $channel Canal verificado por el servidor.
	 * @param string $tag Etiqueta.
	 * @return list<array{tag:string,label:string}> Etiquetas del hilo.
	 * @throws OperationRejected Si la etiqueta, el hilo o el permiso no son válidos.
	 */
	public function remove( Actor $actor, string $thread, int $account, string $channel, string $tag ): array {
		$key = self::tag_key( self::normalize( $tag ) );
		$this->authorize( $actor, $thread, $account, $channel );
		$current = ( $this->tags )( $thread, $actor->team_id );
		$kept    = array_values( array_filter( $current, static fn( array $item ): bool => $item['tag'] !== $key ) );
		if ( count( $kept ) !== count( $current ) ) {
			( $this->put_tags )( $thread, $actor->team_id, $kept );
		}
		return $kept;
	}

	/**
	 * Etiquetas de un hilo del equipo.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $thread Hilo.
	 * @return list<array{tag:string,label:string}>
	 * @throws OperationRejected Si el hilo no es válido o falta permiso de lectura.
	 */
	public function for_thread( Actor $actor, string $thread ): array {
		$this->readable( $actor );
		if ( ! CommandInput::uuid( $thread ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		if ( null === ( $this->scope )( $thread, $actor->team_id ) ) {
			throw new OperationRejected( 'thread_not_found' );
		}
		return ( $this->tags )( $thread, $actor->team_id );
	}

	/**
	 * Etiquetas en uso en el equipo, para sugerirlas al escribir.
	 *
	 * @param Actor $actor Persona autenticada.
	 * @return list<array{tag:string,label:string}> Ordenadas por clave.
	 * @throws OperationRejected Si falta permiso de lectura.
	 */
	public function catalog( Actor $actor ): array {
		$this->readable( $actor );
		$names = ( $this->catalog )( $actor->team_id );
		usort( $names, static fn( array $a, array $b ): int => strcmp( $a['tag'], $b['tag'] ) );
		return $names;
	}

	/**
	 * Filtros guardados de la persona.
	 *
	 * @param Actor $actor Persona autenticada.
	 * @return list<array{name:string,filter:array<string,mixed>,tag_label?:string}> `tag_label` es el texto visible de la etiqueta del filtro, si existe en el equipo.
	 * @throws OperationRejected Si falta permiso de lectura.
	 */
	public function filters( Actor $actor ): array {
		$this->readable( $actor );
		$labels = array_column( ( $this->catalog )( $actor->team_id ), 'label', 'tag' );
		$items  = array();
		foreach ( ( $this->filters )( $actor->team_id, $actor->id ) as $item ) {
			$tag = $item['filter']['tag'] ?? null;
			if ( is_string( $tag ) && isset( $labels[ $tag ] ) ) {
				$item['tag_label'] = $labels[ $tag ];
			}
			$items[] = $item;
		}
		return $items;
	}

	/**
	 * Guarda un filtro con nombre. Un nombre igual, sin distinguir mayúsculas, lo reemplaza.
	 *
	 * @param Actor               $actor Persona autenticada.
	 * @param string              $name Nombre del filtro.
	 * @param array<string,mixed> $filter Criterios: `state`, `tag`, `mine` y `query`.
	 * @return list<array{name:string,filter:array<string,mixed>}> Filtros de la persona.
	 * @throws OperationRejected Si el nombre o los criterios no son válidos, o se alcanzó el límite.
	 */
	public function save_filter( Actor $actor, string $name, array $filter ): array {
		$this->readable( $actor );
		$name = trim( $name );
		if ( 1 !== preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} _-]{0,39}$/uD', $name ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$key = self::key( $name );
		$clean = self::clean_filter( $filter );
		$list  = array_values( array_filter( ( $this->filters )( $actor->team_id, $actor->id ), static fn( array $item ): bool => self::fold( $item['name'] ) !== $key ) );
		if ( count( $list ) >= self::MAX_FILTERS ) {
			throw new OperationRejected( 'limit_reached' );
		}
		$list[] = array(
			'name'   => $name,
			'filter' => $clean,
		);
		( $this->put_filters )( $actor->team_id, $actor->id, $list );
		return $list;
	}

	/**
	 * Borra un filtro guardado.
	 *
	 * @param Actor  $actor Persona autenticada.
	 * @param string $name Nombre del filtro.
	 * @return bool Verdadero si existía.
	 * @throws OperationRejected Si falta permiso de lectura.
	 */
	public function delete_filter( Actor $actor, string $name ): bool {
		$this->readable( $actor );
		$key  = self::fold( $name );
		$list = ( $this->filters )( $actor->team_id, $actor->id );
		$kept = array_values( array_filter( $list, static fn( array $item ): bool => self::fold( $item['name'] ) !== $key ) );
		if ( count( $kept ) === count( $list ) ) {
			return false;
		}
		( $this->put_filters )( $actor->team_id, $actor->id, $kept );
		return true;
	}

	/**
	 * Valida el texto visible de una etiqueta: sin espacios sobrantes, letras y números, hasta 24 caracteres.
	 *
	 * Conserva mayúsculas y tildes («Envío tardío»). La unicidad usa tag_key(), no este texto.
	 *
	 * @param string $tag Texto escrito.
	 * @throws OperationRejected Si no es una etiqueta válida.
	 */
	public static function normalize( string $tag ): string {
		$label = trim( preg_replace( '/\s+/u', ' ', $tag ) ?? '' );
		if ( 1 !== preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} _-]{0,23}$/uD', $label ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $label;
	}

	/**
	 * Clave de unicidad de una etiqueta: minúsculas y sin tildes.
	 *
	 * Los índices de MySQL usan la colación del sitio, que ya iguala `cafe` y `café`. Si la regla los
	 * distinguiera, el segundo daría `Duplicate entry`; por eso la clave se pliega y el texto visible va
	 * aparte (`label`).
	 *
	 * @param string $label Texto visible ya validado.
	 * @throws OperationRejected Si no produce una clave válida.
	 */
	public static function tag_key( string $label ): string {
		$key = self::fold( $label );
		if ( '' === $key || mb_strlen( $key ) > 24 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $key;
	}

	/**
	 * Clave de unicidad del nombre de un filtro: el mismo pliegue. El nombre visible se conserva tal cual.
	 *
	 * @param string $name Nombre mostrado.
	 * @throws OperationRejected Si el nombre no es válido.
	 */
	public static function key( string $name ): string {
		$key = self::fold( $name );
		if ( '' === $key || mb_strlen( $key ) > 40 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $key;
	}

	/**
	 * Serializa un filtro ya validado, para guardarlo y medir su tamaño.
	 *
	 * @param array<string,mixed> $filter Criterios validados.
	 * @throws OperationRejected Si supera el tamaño de la columna.
	 */
	public static function encode_filter( array $filter ): string {
		$json = json_encode( $filter, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json || strlen( $json ) > self::MAX_FILTER_BYTES ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return $json;
	}

	/**
	 * Minúsculas, tildes plegadas y espacios colapsados. No valida el alfabeto.
	 *
	 * @param string $text Texto escrito.
	 */
	private static function fold( string $text ): string {
		$text = mb_strtolower( preg_replace( '/\s+/u', ' ', trim( $text ) ) ?? '' );
		if ( class_exists( 'Normalizer' ) ) {
			// Con intl se quitan todas las marcas combinadas, no solo las de la tabla.
			$text = preg_replace( '/\p{Mn}+/u', '', \Normalizer::normalize( $text, \Normalizer::FORM_D ) ?: $text ) ?? $text;
		}
		return strtr( $text, self::FOLD );
	}

	/**
	 * Valida los criterios de un filtro con lista permitida.
	 *
	 * @param array<string,mixed> $filter Criterios recibidos.
	 * @return array<string,mixed>
	 * @throws OperationRejected Si hay una clave o un valor fuera del contrato, o ninguno.
	 */
	private static function clean_filter( array $filter ): array {
		$clean = array();
		foreach ( $filter as $key => $value ) {
			if ( 'state' === $key && is_string( $value ) && in_array( $value, self::STATES, true ) ) {
				$clean['state'] = $value;
			} elseif ( 'tag' === $key && is_string( $value ) ) {
				$clean['tag'] = self::tag_key( self::normalize( $value ) );
			} elseif ( 'mine' === $key && is_bool( $value ) ) {
				$clean['mine'] = $value;
			} elseif ( 'query' === $key && is_string( $value ) && 1 === preg_match( '/^[^\x00-\x1F\x7F]{1,80}$/uD', $value ) ) {
				$clean['query'] = $value;
			} else {
				throw new OperationRejected( 'invalid_request' );
			}
		}
		if ( array() === $clean ) {
			throw new OperationRejected( 'invalid_request' );
		}
		self::encode_filter( $clean );
		return $clean;
	}

	/**
	 * Exige permiso para leer la bandeja del equipo.
	 *
	 * @param Actor $actor Persona.
	 * @throws OperationRejected Si no lo tiene.
	 */
	private function readable( Actor $actor ): void {
		if ( ! in_array( 'bsc_chat_reply', $actor->capabilities, true ) && ! in_array( 'bsc_chat_read', $actor->capabilities, true ) ) {
			throw new OperationRejected( 'forbidden' );
		}
	}

	/**
	 * Comprueba hilo, equipo y permiso de responder.
	 *
	 * @param Actor  $actor Persona.
	 * @param string $thread Hilo.
	 * @param int    $account Cuenta.
	 * @param string $channel Canal.
	 * @throws OperationRejected Si no es válido.
	 */
	private function authorize( Actor $actor, string $thread, int $account, string $channel ): void {
		if ( ! CommandInput::uuid( $thread ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$found = ( $this->scope )( $thread, $actor->team_id );
		if ( null === $found ) {
			throw new OperationRejected( 'thread_not_found' );
		}
		if ( ! ( $this->allows )( $actor->id, 'bsc_chat_reply', $account, $actor->team_id, $channel, $found['owner'] ) ) {
			throw new OperationRejected( 'forbidden' );
		}
	}
}
