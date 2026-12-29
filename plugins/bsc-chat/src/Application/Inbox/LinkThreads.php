<?php
/**
 * Continuidad entre canales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Web\ContinueOnWhatsApp;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\ThreadLink;
use BSC\Chat\Ports\Clock;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Throwable;

/**
 * Enlaza hilos de una misma persona, solo con identidad comprobada, y nunca fusiona datos.
 *
 * Hay dos pruebas y no hay una tercera:
 *
 * 1. **Código de un solo uso** (WEB04), canjeado desde el número de WhatsApp. El canje es atómico en el almacén de
 *    códigos y se gasta aunque falle lo demás. Si la visitante dejó un número en la web y el código llega desde otro,
 *    o si los grupos completos de los dos extremos reúnen más de una clienta comprobada (`mismatch`), no vincula y el
 *    código queda gastado. Un vínculo por código da continuidad de conversación, no reconocimiento de clienta.
 * 2. **Cuenta verificada**: una sesión iniciada de WooCommerce con nonce (WEB03, `customer_signed_in` y `customer_id`
 *    ya comprobados por la ruta) o una identidad verificada (IA12) frente a otra del mismo cliente.
 *
 * Un nombre, un correo o un teléfono escritos en el chat no son una prueba: esta clase no tiene ninguna entrada que los
 * acepte, y el texto de un mensaje solo se mira para buscar la forma de un código.
 *
 * **Canjes fallidos.** Cada remitente puede gastar como máximo {@see self::MAX_FAILURES} conjeturas fallidas por hora. Un
 * mensaje cuenta un intento por candidato que se prueba (hasta tres): si no caben todos, se corta el mensaje entero.
 * El intento se reserva en el almacén antes de canjear (insertar y contar, así dos conexiones a la vez no pasan del tope).
 * Pasado el tope no se llama al canje: el código bueno no se gasta y el remitente no averigua nada. Un canje que
 * vincula perdona solo su propio intento. Los mensajes sin forma de código no cuentan. Los intentos cortados no alargan el castigo.
 *
 * **Deshacer.** Una persona del equipo puede deshacer un vínculo: queda revocado, no borrado, para que ni un código
 * ni la cuenta lo revivan solos. El borrado de OPS02 elimina las filas del hilo. Ambos exigen una persona (`actor`) y
 * dejan una referencia de auditoría sin datos personales. La auditoría de vincular y de deshacer se escribe antes del
 * cambio: si falla, no se cambia nada.
 */
final class LinkThreads {
	/** Segundos que cuenta un canje fallido. */
	public const WINDOW = 3600;

	/** Canjes fallidos que se toleran por remitente dentro de la ventana. */
	public const MAX_FAILURES = 5;

	/** Hilos que puede alcanzar la vista de una persona. */
	private const GROUP_LIMIT = 20;

	/** Hilos de la misma clienta que se enlazan al reconocerla. */
	private const RETURNING_LIMIT = 10;

	/** Tamaño de un lote de purga. */
	private const BATCH = 100;

	/** Forma de un código de WEB04: ocho caracteres del alfabeto sin I, L, O, 0 ni 1, con letra y dígito. */
	private const CODE_SHAPE = '/(?<![A-Z0-9])[ABCDEFGHJKMNPQRSTUVWXYZ2-9]{8}(?![A-Z0-9])/';

	/**
	 * Operaciones del almacén, ya como funciones.
	 *
	 * @var array<string,Closure>
	 */
	private array $store;

	/**
	 * Hilo web de la sesión que canjeó el código.
	 *
	 * @var Closure(string):?string
	 */
	private Closure $thread_of_session;

	/**
	 * Identidad de un hilo.
	 *
	 * @var Closure(string):?Identity
	 */
	private Closure $identity_of;

	/**
	 * Contexto web de un hilo.
	 *
	 * @var Closure(string):?array<string,mixed>
	 */
	private Closure $session_of;

	/**
	 * Hilos verificados de una clienta.
	 *
	 * @var Closure(int):list<array{id:string,channel:string}>
	 */
	private Closure $threads_of_customer;

	/**
	 * Teléfono que la visitante dejó en un hilo web.
	 *
	 * @var Closure(string):?string
	 */
	private Closure $contact_phone;

	/**
	 * Auditoría de referencias.
	 *
	 * @var Closure(string,int,string):void
	 */
	private Closure $audit;

	/**
	 * Recibe el reloj, el canje de WEB04, el almacén y los resolutores.
	 *
	 * Contrato del almacén (todas las operaciones son atómicas):
	 *
	 * - `link( ThreadLink ): string` inserta y devuelve `created`, `exists` (el par ya estaba activo) o `revoked`
	 *   (el par fue deshecho). La clave única del par decide; solo se captura el error 1062.
	 * - `active( thread ): list<ThreadLink>` vínculos activos del hilo, en cualquier extremo.
	 * - `find( id ): ?ThreadLink`.
	 * - `revoke( id, actor, now ): bool` una sola sentencia con `revoked_at IS NULL`; verdadero si cambió una fila.
	 * - `erase( thread ): int` borra todos los vínculos del hilo.
	 * - `reserve( sender, now, window, max ): ?string` inserta el intento, cuenta los de la ventana y lo borra y
	 *   devuelve nulo si superan el tope. Guarda solo la huella con clave del remitente.
	 * - `settle( attempt, ok ): void` con `ok` borra el intento; sin `ok` lo deja como fallido.
	 * - `purge( now, window, limit ): int` borra intentos fuera de la ventana.
	 *
	 * Resolutores:
	 *
	 * - `thread_of_session( sid ): ?string` hilo web de la sesión que canjeó el código.
	 * - `identity_of( thread ): ?Identity` identidad del hilo (IA12 para la verificación).
	 * - `session_of( thread ): ?array` contexto web con `customer_signed_in` y `customer_id`, que solo son
	 *   verdaderos con el nonce válido (WEB03).
	 * - `threads_of_customer( customer ): list<array{id,channel}>` hilos con identidad verificada de esa clienta.
	 * - `contact_phone( thread ): ?string` teléfono `+57…` que la visitante dejó en ese hilo web, si lo hay.
	 * - `audit( action, actor, reference ): void` referencia sin datos personales; lanza si no puede escribir.
	 *
	 * @param Clock                  $clock Reloj.
	 * @param ContinueOnWhatsApp     $codes Canje del código de un solo uso.
	 * @param array<string,callable> $store Operaciones del almacén.
	 * @param callable               $thread_of_session Hilo web de una sesión.
	 * @param callable               $identity_of Identidad de un hilo.
	 * @param callable               $session_of Contexto web de un hilo.
	 * @param callable               $threads_of_customer Hilos verificados de una clienta.
	 * @param callable               $contact_phone Teléfono dejado en un hilo web.
	 * @param callable               $audit Auditoría.
	 * @throws InvalidArgumentException Si falta una operación del almacén.
	 */
	public function __construct(
		private readonly Clock $clock,
		private readonly ContinueOnWhatsApp $codes,
		array $store,
		callable $thread_of_session,
		callable $identity_of,
		callable $session_of,
		callable $threads_of_customer,
		callable $contact_phone,
		callable $audit
	) {
		$ops = array();
		foreach ( array( 'link', 'active', 'find', 'revoke', 'erase', 'reserve', 'settle', 'purge' ) as $name ) {
			if ( ! isset( $store[ $name ] ) || ! is_callable( $store[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_store' );
			}
			$ops[ $name ] = Closure::fromCallable( $store[ $name ] );
		}
		$this->store               = $ops;
		$this->thread_of_session   = Closure::fromCallable( $thread_of_session );
		$this->identity_of         = Closure::fromCallable( $identity_of );
		$this->session_of          = Closure::fromCallable( $session_of );
		$this->threads_of_customer = Closure::fromCallable( $threads_of_customer );
		$this->contact_phone       = Closure::fromCallable( $contact_phone );
		$this->audit               = Closure::fromCallable( $audit );
	}

	/**
	 * Procesa el mensaje de WhatsApp que puede traer un código de la web.
	 *
	 * Resultado: `status` `none` (no había forma de código, nada se cuenta), `linked` o `rejected`; `reason` vacío o
	 * `invalid` (código desconocido, usado, vencido o de otro número, sin distinguir), `mismatch` (los grupos reúnen dos
	 * clientas), `rate_limited`,
	 * `already`, `revoked`, `not_whatsapp`, `unavailable`; `link_id` el vínculo creado, o nulo.
	 *
	 * @param string   $thread Hilo de WhatsApp que recibió el mensaje.
	 * @param Identity $sender Identidad del remitente, ya resuelta por la entrada de Meta.
	 * @param string   $text Texto del mensaje.
	 * @return array{status:string,reason:string,link_id:?string}
	 */
	public function from_whatsapp( string $thread, Identity $sender, string $text ): array {
		if ( 'whatsapp' !== $sender->channel ) {
			return self::result( 'rejected', 'not_whatsapp' );
		}
		if ( ! self::looks_like_code( $text ) ) {
			return self::result( 'none', '' );
		}
		$now        = $this->clock->now();
		$sender_key = $sender->account . ':' . self::canonical( $sender->subject );
		$attempts   = array();
		try {
			for ( $i = 0, $tries = self::candidates( $text ); $i < $tries; ++$i ) {
				$attempt = ( $this->store['reserve'] )( $sender_key, $now, self::WINDOW, self::MAX_FAILURES );
				if ( null === $attempt ) {
					foreach ( $attempts as $held ) {
						( $this->store['settle'] )( $held, true ); // Los intentos de este mensaje no se cobran si no se prueba nada.
					}
					return self::result( 'rejected', 'rate_limited' );
				}
				$attempts[] = $attempt;
			}
		} catch ( Throwable $error ) {
			return self::result( 'rejected', 'unavailable' );
		}
		$spent  = false;
		$result = self::result( 'rejected', 'invalid' );
		try {
			$sid = $this->codes->redeem( $text );
			$web = null === $sid ? null : ( $this->thread_of_session )( $sid );
			if ( is_string( $web ) ) {
				$verdict = $this->proves_code( $web, $thread, $sender, $now );
				if ( '' === $verdict ) {
					$result = $this->persist( $web, $thread, ThreadLink::PROOF_CODE, null, 0, 'link_code' );
					$spent  = 'linked' === $result['status'] || in_array( $result['reason'], array( 'already', 'revoked' ), true );
				} else {
					$result = self::result( 'rejected', $verdict );
				}
			}
		} catch ( Throwable $error ) {
			$result = self::result( 'rejected', 'unavailable' );
		}
		try {
			// El canje que vincula perdona solo su propio intento: las conjeturas falsas del mismo mensaje siguen contando.
			foreach ( $attempts as $position => $held ) {
				( $this->store['settle'] )( $held, $spent && 0 === $position );
			}
		} catch ( Throwable $error ) {
			unset( $error ); // El intento queda contado: el fallo es en el lado seguro.
		}
		return $result;
	}

	/**
	 * Vincula dos hilos de una misma clienta comprobada por cuenta.
	 *
	 * Cada extremo debe tener cliente comprobado: identidad verificada (IA12) o sesión web iniciada con nonce (WEB03).
	 * Resultado: `reason` vacío, `unverified`, `mismatch`, `same_thread`, `already`, `revoked` o `unavailable`.
	 *
	 * @param string $first Un hilo.
	 * @param string $second El otro hilo.
	 * @return array{status:string,reason:string,link_id:?string}
	 */
	public function by_account( string $first, string $second ): array {
		if ( $first === $second ) {
			return self::result( 'rejected', 'same_thread' );
		}
		$one = $this->customer_of( $first );
		$two = $this->customer_of( $second );
		if ( null === $one || null === $two ) {
			return self::result( 'rejected', 'unverified' );
		}
		if ( $one !== $two || $this->customers_of_groups( $first, $second ) !== array( $one ) ) {
			return self::result( 'rejected', 'mismatch' );
		}
		return $this->persist( $first, $second, ThreadLink::PROOF_ACCOUNT, $one, 0, 'link_account' );
	}

	/**
	 * Reconoce a una clienta que vuelve y enlaza sus hilos verificados de cualquier canal.
	 *
	 * @param string $thread Hilo recién abierto.
	 * @return array{linked:int,customer_id:?int}
	 */
	public function recognise_returning( string $thread ): array {
		$customer = $this->customer_of( $thread );
		if ( null === $customer ) {
			return array(
				'linked'      => 0,
				'customer_id' => null,
			);
		}
		try {
			$others = array_slice( ( $this->threads_of_customer )( $customer ), 0, self::RETURNING_LIMIT );
		} catch ( Throwable $error ) {
			$others = array();
		}
		$linked = 0;
		foreach ( $others as $other ) {
			$id = is_array( $other ) && is_string( $other['id'] ?? null ) ? $other['id'] : '';
			if ( '' !== $id && $id !== $thread && 'linked' === $this->by_account( $thread, $id )['status'] ) {
				++$linked;
			}
		}
		return array(
			'linked'      => $linked,
			'customer_id' => $customer,
		);
	}

	/**
	 * Cliente comprobado de un hilo, solo si todo su grupo apunta a una única clienta.
	 *
	 * Un vínculo por código da continuidad de conversación, no identidad: un hilo sin cliente propio comprobado nunca
	 * hereda la clienta de otro hilo, y por eso un tercero con el código de una clienta no queda reconocido como ella
	 * (ARQUITECTURA §7: los datos privados exigen cuenta comprobada). Los vínculos `account` solo existen entre hilos
	 * que ya tienen cliente propio. Si el grupo reúne más de una clienta, no se reconoce a ninguna.
	 *
	 * @param string $thread Hilo.
	 */
	public function recognise( string $thread ): ?int {
		$own = $this->customer_of( $thread );
		return null !== $own && array( $own ) === $this->customers_of_groups( $thread, $thread ) ? $own : null;
	}

	/**
	 * Lo que ve la asesora: el hilo y todos los que son de la misma persona.
	 *
	 * Sigue los vínculos activos en cadena, con un tope de hilos. El hilo consultado va primero. Un vínculo solo se
	 * muestra si sus dos extremos caben bajo el tope; el recorte es conservador y puede ocultar un vínculo que une dos
	 * hilos ya mostrados.
	 *
	 * @param string $thread Hilo abierto.
	 * @return array{threads:list<array{id:string,channel:string}>,links:list<array{id:string,threads:array{0:string,1:string},proof:string,linked_at:string}>}
	 */
	public function view( string $thread ): array {
		$seen     = array( $thread => $this->channel_of( $thread ) );
		$links    = array();
		$frontier = array( $thread );
		$room     = self::GROUP_LIMIT - 1;
		try {
			while ( array() !== $frontier && $room > 0 ) {
				$next = array();
				foreach ( $frontier as $current ) {
					foreach ( ( $this->store['active'] )( $current ) as $link ) {
						$other = $link->other( $current );
						if ( null === $other ) {
							continue;
						}
						if ( ! isset( $seen[ $other ] ) ) {
							if ( $room < 1 ) {
								continue; // El recorte es conservador: un vínculo solo se muestra si sus dos extremos caben.
							}
							--$room;
							$seen[ $other ] = $link->thread_a === $other ? $link->channel_a : $link->channel_b;
							$next[]         = $other;
						}
						$links[ $link->id ] = $link;
						if ( $current === $thread && '' === $seen[ $thread ] ) {
							$seen[ $thread ] = $link->thread_a === $thread ? $link->channel_a : $link->channel_b;
						}
					}
				}
				$frontier = $next;
			}
		} catch ( Throwable $error ) {
			unset( $error ); // Sin almacén se muestra el hilo solo: nunca se inventa un vínculo.
		}
		$threads = array();
		foreach ( $seen as $id => $channel ) {
			$threads[] = array(
				'id'      => (string) $id,
				'channel' => $channel,
			);
		}
		$out = array();
		foreach ( $links as $link ) {
			$out[] = array(
				'id'        => $link->id,
				'threads'   => array( $link->thread_a, $link->thread_b ),
				'proof'     => $link->proof,
				'linked_at' => $link->linked_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d\TH:i:s\Z' ),
			);
		}
		return array(
			'threads' => $threads,
			'links'   => $out,
		);
	}

	/**
	 * Verdadero si los dos hilos son de la misma persona.
	 *
	 * @param string $first Un hilo.
	 * @param string $second El otro hilo.
	 */
	public function same_person( string $first, string $second ): bool {
		return in_array( $second, array_column( $this->view( $first )['threads'], 'id' ), true );
	}

	/**
	 * Deshace un vínculo. Lo hace una persona del equipo.
	 *
	 * @param int    $actor Persona que lo deshace.
	 * @param string $link_id Vínculo.
	 * @return string `unlinked`, `not_found` o `unavailable`.
	 * @throws InvalidArgumentException Con `actor_required` si no hay una persona; no toca nada.
	 */
	public function unlink( int $actor, string $link_id ): string {
		if ( $actor < 1 ) {
			throw new InvalidArgumentException( 'actor_required' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $link_id ) ) {
			return 'not_found';
		}
		try {
			$link = ( $this->store['find'] )( $link_id );
			if ( ! $link instanceof ThreadLink || ! $link->is_active() ) {
				return 'not_found';
			}
			( $this->audit )( 'unlink', $actor, $link_id );
			return true === ( $this->store['revoke'] )( $link_id, $actor, $this->clock->now() ) ? 'unlinked' : 'not_found';
		} catch ( Throwable $error ) {
			return 'unavailable';
		}
	}

	/**
	 * Borra los vínculos de un hilo. Lo invoca el flujo de privacidad (OPS02).
	 *
	 * Audita la intención antes de borrar, también si no hay nada que borrar, con una referencia opaca (huella corta
	 * del hilo, no el hilo). Si la auditoría falla, la excepción sale sin borrar y el flujo puede reintentar.
	 *
	 * @param int    $actor Persona que verificó la identidad de la titular.
	 * @param string $thread Hilo.
	 * @return int Vínculos borrados.
	 * @throws InvalidArgumentException Con `actor_required` si no hay una persona; no toca nada.
	 */
	public function erase_thread( int $actor, string $thread ): int {
		if ( $actor < 1 ) {
			throw new InvalidArgumentException( 'actor_required' );
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9._-]{1,36}$/D', $thread ) ) {
			return 0;
		}
		( $this->audit )( 'erase', $actor, 'thread:' . substr( hash( 'sha256', $thread ), 0, 16 ) );
		return (int) ( $this->store['erase'] )( $thread );
	}

	/**
	 * Borra los intentos vencidos. Lo invoca la tarea periódica.
	 *
	 * @return int Intentos borrados en el lote.
	 */
	public function purge(): int {
		return (int) ( $this->store['purge'] )( $this->clock->now(), self::WINDOW, self::BATCH );
	}

	/**
	 * Verdadero si el texto trae algo con la forma de un código de WEB04. No lo valida: solo decide si el intento cuenta.
	 *
	 * @param string $text Texto del mensaje.
	 */
	private static function looks_like_code( string $text ): bool {
		if ( ! preg_match_all( self::CODE_SHAPE, strtoupper( mb_substr( $text, 0, 600, 'UTF-8' ) ), $found ) ) {
			return false;
		}
		foreach ( $found[0] as $candidate ) {
			if ( 1 === preg_match( '/[2-9]/', $candidate ) && 1 === preg_match( '/[A-Z]/', $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Comprueba lo que el código no puede probar solo: el número y que los dos grupos no reúnan clientas distintas.
	 *
	 * @param string            $web Hilo web del código.
	 * @param string            $thread Hilo de WhatsApp.
	 * @param Identity          $sender Remitente.
	 * @param DateTimeImmutable $now Ahora.
	 * @return string Vacío si todo coincide, `invalid` o `mismatch` (dos clientas distintas en los grupos).
	 */
	private function proves_code( string $web, string $thread, Identity $sender, DateTimeImmutable $now ): string {
		$identity = $this->resolve_identity( $web );
		if ( null === $identity || 'web' !== $identity->channel || $web === $thread ) {
			return 'invalid';
		}
		$left = ( $this->contact_phone )( $web );
		// Falla cerrado: sin un teléfono dejado por la visitante (y guardado por el servidor) el código no prueba el número.
		if ( ! is_string( $left ) || '' === $left || '+' . self::canonical( $sender->subject ) !== $left ) {
			return 'invalid';
		}
		// Los grupos completos de los dos extremos, y el cliente verificado del remitente, no pueden sumar más de una.
		$customers = $this->customers_of_groups( $web, $thread );
		// La caducidad quita permisos de lectura, pero no justifica unir dos cuentas distintas.
		if ( null !== $sender->customer_id && $sender->verified_at <= $now ) {
			$customers[] = $sender->customer_id;
		}
		return count( array_unique( $customers ) ) > 1 ? 'mismatch' : '';
	}

	/**
	 * Clientas distintas que reúnen los grupos completos de dos hilos.
	 *
	 * @param string $first Un hilo.
	 * @param string $second El otro hilo.
	 * @return list<int>
	 */
	private function customers_of_groups( string $first, string $second ): array {
		$customers = array();
		foreach ( array_unique( array( $first, $second ) ) as $root ) {
			foreach ( $this->view( $root )['threads'] as $member ) {
				$customer = $this->customer_of( $member['id'] );
				if ( null !== $customer ) {
					$customers[] = $customer;
				}
			}
		}
		return array_values( array_unique( $customers ) );
	}

	/**
	 * Número canónico de un remitente de WhatsApp: solo dígitos.
	 *
	 * La entrada de Meta debe entregar el `wa_id` canónico como `subject`; esto solo evita que un formato distinto del
	 * mismo número abra un contador nuevo.
	 *
	 * @param string $subject Remitente.
	 */
	private static function canonical( string $subject ): string {
		$digits = preg_replace( '/\D/', '', $subject );
		return '' === $digits || null === $digits ? $subject : $digits;
	}

	/**
	 * Candidatos con forma de código que `ContinueOnWhatsApp::redeem` probaría (hasta tres).
	 *
	 * @param string $text Texto del mensaje.
	 */
	private static function candidates( string $text ): int {
		preg_match_all( self::CODE_SHAPE, strtoupper( mb_substr( $text, 0, 600, 'UTF-8' ) ), $found );
		$count = 0;
		foreach ( $found[0] as $candidate ) {
			if ( 1 === preg_match( '/[2-9]/', $candidate ) && 1 === preg_match( '/[A-Z]/', $candidate ) && ++$count >= 3 ) {
				break;
			}
		}
		return $count;
	}

	/**
	 * Guarda el vínculo tras auditarlo.
	 *
	 * @param string   $first Un hilo.
	 * @param string   $second El otro hilo.
	 * @param string   $proof Prueba.
	 * @param int|null $customer Cliente de la cuenta.
	 * @param int      $actor Persona, o 0 si lo hace el sistema.
	 * @param string   $action Acción de auditoría.
	 * @return array{status:string,reason:string,link_id:?string}
	 */
	private function persist( string $first, string $second, string $proof, ?int $customer, int $actor, string $action ): array {
		try {
			$one = $this->resolve_identity( $first );
			$two = $this->resolve_identity( $second );
			if ( null === $one || null === $two ) {
				return self::result( 'rejected', 'invalid' );
			}
			$link = ThreadLink::between( bin2hex( random_bytes( 16 ) ), $first, $one->channel, $second, $two->channel, $proof, $customer, $this->clock->now() );
			// Una repetición no debe dejar auditoría de más: se comprueba el par antes de auditar.
			foreach ( ( $this->store['active'] )( $first ) as $existing ) {
				if ( $existing->involves( $second ) ) {
					return self::result( 'rejected', 'already' );
				}
			}
			( $this->audit )( $action, $actor, $link->id );
			return match ( ( $this->store['link'] )( $link ) ) {
				'created' => self::result( 'linked', '', $link->id ),
				'exists'  => self::result( 'rejected', 'already' ),
				'revoked' => self::result( 'rejected', 'revoked' ),
				default   => self::result( 'rejected', 'unavailable' ),
			};
		} catch ( Throwable $error ) {
			return self::result( 'rejected', 'unavailable' );
		}
	}

	/**
	 * Cliente comprobado de un hilo: identidad verificada, o sesión web iniciada con nonce.
	 *
	 * @param string $thread Hilo.
	 */
	private function customer_of( string $thread ): ?int {
		$identity = $this->resolve_identity( $thread );
		if ( null === $identity ) {
			return null;
		}
		if ( null !== $identity->customer_id && $identity->is_verified_at( $this->clock->now() ) ) {
			return $identity->customer_id;
		}
		if ( 'web' !== $identity->channel ) {
			return null;
		}
		try {
			$context = ( $this->session_of )( $thread );
		} catch ( Throwable $error ) {
			return null;
		}
		$id = is_array( $context ) ? ( $context['customer_id'] ?? null ) : null;
		return is_array( $context ) && true === ( $context['customer_signed_in'] ?? false ) && is_int( $id ) && $id >= 1 ? $id : null;
	}

	/**
	 * Identidad de un hilo; un error del resolutor equivale a no tenerla.
	 *
	 * @param string $thread Hilo.
	 */
	private function resolve_identity( string $thread ): ?Identity {
		try {
			$identity = ( $this->identity_of )( $thread );
		} catch ( Throwable $error ) {
			return null;
		}
		return $identity instanceof Identity ? $identity : null;
	}

	/**
	 * Canal de un hilo, o vacío si no se conoce.
	 *
	 * @param string $thread Hilo.
	 */
	private function channel_of( string $thread ): string {
		return $this->resolve_identity( $thread )?->channel ?? '';
	}

	/**
	 * Forma única del resultado.
	 *
	 * @param string      $status Estado.
	 * @param string      $reason Motivo.
	 * @param string|null $link_id Vínculo.
	 * @return array{status:string,reason:string,link_id:?string}
	 */
	private static function result( string $status, string $reason, ?string $link_id = null ): array {
		return array(
			'status'  => $status,
			'reason'  => $reason,
			'link_id' => $link_id,
		);
	}
}
