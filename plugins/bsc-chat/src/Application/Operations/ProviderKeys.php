<?php
/**
 * Claves de los proveedores: estado, guardado, borrado y generación de la clave de cifrado.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\OperationRejected;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Administra las claves que el servidor guarda en su archivo de entorno.
 *
 * Una clave nunca sale de aquí: ni en el resultado, ni en un error, ni en la auditoría. Solo se informa si existe, de dónde
 * viene, cuándo se cambió y cómo termina (si es lo bastante larga). Una clave que define el servidor (variable de entorno o
 * constante de `wp-config.php`) es de solo lectura: guardar o borrar sobre ella es un conflicto.
 *
 * Los motivos de rechazo son `invalid_request` (proveedor o valor no admitidos), `conflict` (la clave la define el servidor,
 * o la clave de cifrado ya existe) y `unavailable` (el archivo no se puede escribir).
 *
 * El módulo trabaja sin cambios en un proveedor hasta que existe su adaptador. Por eso la lista dice qué proveedores tienen
 * conexión en el chat: una clave guardada sin adaptador no activa nada.
 */
final readonly class ProviderKeys {
	/** Proveedores editables, en el orden en que se muestran. */
	public const PROVIDERS = array( 'deepseek', 'openai', 'anthropic', 'gemini', 'transcriber', 'meta_token', 'meta_app', 'meta_verify', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify' );

	/** Proveedores que ya tienen adaptador en el chat. */
	private const CONNECTED = array( 'deepseek', 'gemini', 'transcriber', 'meta_token', 'meta_app', 'meta_verify', 'meta_ig_token', 'meta_ig_app', 'meta_ig_verify' );

	/**
	 * Recibe lo que necesita sin conocer el archivo ni la base.
	 *
	 * @param Closure      $status   Closure(string $id): array{name:string,configured:bool,source:string,last4:?string,updated_at:?string,usable:bool}.
	 * @param Closure      $location Closure(): array{path:?string,reason:?string,writable:bool}.
	 * @param Closure      $store    Closure(string $id, ?string $value, bool $create_only, ?Closure $before): bool. Verdadero si el archivo cambió.
	 * @param Closure      $audit    Closure(int $actor, string $reason): void. Anota la acción sin valor.
	 * @param Closure|null $random   Closure(int $bytes): string. Por defecto, `random_bytes`.
	 * @param Closure|null $install  Closure(): array{witness:bool,data:bool,match:?bool}. Qué se sabe de la clave de esta
	 *                               instalación: si hubo una (testigo guardado), si hay datos cifrados y si la actual coincide.
	 * @param Closure|null $remember Closure(string $key): void. Guarda el testigo de la clave recién generada.
	 */
	public function __construct( private Closure $status, private Closure $location, private Closure $store, private Closure $audit, private ?Closure $random = null, private ?Closure $install = null, private ?Closure $remember = null ) {}

	/**
	 * Estado de todas las claves.
	 *
	 * @return array{providers:list<array<string,mixed>>,encryption:array<string,mixed>,file:array<string,mixed>}
	 */
	public function status(): array {
		$file      = ( $this->location )();
		$providers = array();
		foreach ( self::PROVIDERS as $id ) {
			$state       = ( $this->status )( $id );
			$providers[] = array(
				'id'         => $id,
				'name'       => $state['name'],
				'configured' => $state['configured'],
				'last4'      => $state['last4'],
				'source'     => $state['source'],
				'updated_at' => $state['updated_at'],
				'writable'   => $file['writable'] && in_array( $state['source'], array( 'file', 'none' ), true ),
				'connected'  => in_array( $id, self::CONNECTED, true ),
			);
		}
		$key      = ( $this->status )( 'encryption' );
		$install  = $this->install_state();
		$lost     = ! $key['configured'] && ( $install['witness'] || $install['data'] );
		$mismatch = $key['configured'] && $key['usable'] && false === $install['match'];
		return array(
			'providers'  => $providers,
			'encryption' => array(
				'name'         => $key['name'],
				'configured'   => $key['configured'],
				'source'       => $key['source'],
				'updated_at'   => $key['updated_at'],
				'usable'       => $key['usable'],
				'lost'         => $lost,
				'mismatch'     => $mismatch,
				'can_generate' => ! $key['configured'] && ! $lost && $file['writable'],
			),
			'file'       => array(
				'path'     => $file['path'],
				'writable' => $file['writable'],
				'reason'   => $file['reason'],
			),
		);
	}

	/**
	 * Guarda o reemplaza la clave de un proveedor.
	 *
	 * Repetir el mismo valor no cambia el archivo ni deja otra auditoría.
	 *
	 * @param int    $actor    Persona que la guarda.
	 * @param string $provider Proveedor de la lista.
	 * @param string $value    Valor nuevo.
	 * @return array{providers:list<array<string,mixed>>,encryption:array<string,mixed>,file:array<string,mixed>} El estado, sin el valor.
	 * @throws OperationRejected Si no se puede.
	 */
	public function save( int $actor, string $provider, #[SensitiveParameter] string $value ): array {
		$this->change( $actor, $provider, $value, 'set' );
		return $this->status();
	}

	/**
	 * Borra la clave de un proveedor del archivo. Si no estaba, no hace nada.
	 *
	 * @param int    $actor    Persona que la borra.
	 * @param string $provider Proveedor de la lista.
	 * @return array{providers:list<array<string,mixed>>,encryption:array<string,mixed>,file:array<string,mixed>} El estado, sin el valor.
	 * @throws OperationRejected Si no se puede.
	 */
	public function delete( int $actor, string $provider ): array {
		$this->change( $actor, $provider, null, 'delete' );
		return $this->status();
	}

	/**
	 * Genera la clave de cifrado del módulo, una sola vez.
	 *
	 * Nunca reemplaza una existente, sea del servidor o del archivo: cambiarla deja ilegibles los datos ya cifrados. La
	 * comprobación definitiva ocurre bajo el cerrojo del archivo, así que dos solicitudes a la vez generan una sola clave.
	 *
	 * @param int $actor Persona que la genera.
	 * @return array{providers:list<array<string,mixed>>,encryption:array<string,mixed>,file:array<string,mixed>} El estado, sin el valor.
	 * @throws OperationRejected `conflict` si ya existe; `unavailable` si el archivo no se puede escribir.
	 */
	public function generate_encryption( int $actor ): array {
		if ( ( $this->status )( 'encryption' )['configured'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$install = $this->install_state();
		if ( $install['witness'] || $install['data'] ) {
			// Esta instalación ya tuvo una clave o tiene datos cifrados con ella: otra los dejaría ilegibles.
			throw new OperationRejected( 'conflict' );
		}
		$this->assert_writable();
		$bytes = null === $this->random ? random_bytes( 32 ) : ( $this->random )( 32 );
		if ( 32 !== strlen( $bytes ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		$key     = base64_encode( $bytes );
		$created = $this->write( 'encryption', $key, true, $actor, 'generate.encryption' );
		if ( ! $created ) {
			// Otra solicitud la creó entre la comprobación y el cerrojo.
			throw new OperationRejected( 'conflict' );
		}
		if ( null !== $this->remember ) {
			// Después de escribir: un testigo sin clave bloquearía la generación para siempre.
			( $this->remember )( $key );
		}
		return $this->status();
	}

	/**
	 * Guarda o borra una clave editable.
	 *
	 * @param int         $actor    Persona.
	 * @param string      $provider Proveedor.
	 * @param string|null $value    Valor; nulo borra.
	 * @param string      $action   `set` o `delete`.
	 * @throws OperationRejected Si no se puede.
	 */
	private function change( int $actor, string $provider, #[SensitiveParameter] ?string $value, string $action ): void {
		if ( ! in_array( $provider, self::PROVIDERS, true ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$state = ( $this->status )( $provider );
		if ( in_array( $state['source'], array( 'env', 'constant' ), true ) ) {
			throw new OperationRejected( 'conflict' );
		}
		if ( 'unreadable' === ( $this->location )()['reason'] ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( 'delete' === $action && 'none' === $state['source'] ) {
			return;
		}
		$this->assert_writable();
		$this->write( $provider, $value, false, $actor, $action . '.' . $provider );
	}

	/**
	 * Escribe con la auditoría tomada antes de tocar el archivo.
	 *
	 * @param string      $id          Identificador.
	 * @param string|null $value       Valor; nulo borra.
	 * @param bool        $create_only Solo si no existe.
	 * @param int         $actor       Persona.
	 * @param string      $reason      Código de la acción.
	 * @return bool Verdadero si el archivo cambió.
	 * @throws OperationRejected Si no se puede.
	 */
	private function write( string $id, #[SensitiveParameter] ?string $value, bool $create_only, int $actor, string $reason ): bool {
		try {
			return ( $this->store )( $id, $value, $create_only, fn() => ( $this->audit )( $actor, $reason ) );
		} catch ( InvalidArgumentException ) {
			throw new OperationRejected( 'invalid_request' );
		} catch ( RuntimeException ) {
			throw new OperationRejected( 'unavailable' );
		} catch ( Throwable ) {
			// SEC02: cualquier otro fallo (la auditoría, la base) es «no disponible»: el archivo conserva la versión anterior
			// porque el cambio se confirma después de la auditoría, y el texto del fallo no sale hacia la respuesta.
			throw new OperationRejected( 'unavailable' );
		}
	}

	/**
	 * Lo que se sabe de la clave de esta instalación.
	 *
	 * @return array{witness:bool,data:bool,match:?bool}
	 */
	private function install_state(): array {
		return null === $this->install ? array(
			'witness' => false,
			'data'    => false,
			'match'   => null,
		) : ( $this->install )();
	}

	/**
	 * Falla si el archivo no se puede escribir.
	 *
	 * @throws OperationRejected `unavailable`.
	 */
	private function assert_writable(): void {
		if ( true !== ( $this->location )()['writable'] ) {
			throw new OperationRejected( 'unavailable' );
		}
	}
}
