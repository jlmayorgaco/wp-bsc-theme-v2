<?php
/**
 * Contacto que deja la visitante del chat web fuera del horario de atención.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use BSC\Chat\Application\Assistant\BusinessHours;
use BSC\Chat\Application\Assistant\ColombianHolidays;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Ports\UnitOfWork;
use Closure;
use DomainException;
use InvalidArgumentException;
use SensitiveParameter;
use Throwable;

/**
 * Guarda un teléfono para que una asesora llame o escriba cuando se retome la atención.
 *
 * Reglas, todas locales y sin modelo:
 *
 * - Solo fuera del horario. Sin horario configurado no se afirma que esté cerrado.
 * - Solo con la autorización marcada de forma explícita (`true`, no un texto) para esta finalidad y con la versión
 *   vigente del texto. La finalidad es de servicio: no abre ningún permiso de publicidad.
 * - Solo un teléfono colombiano (celular o fijo con indicativo). Un número extranjero se rechaza.
 * - Un contacto por sesión y por teléfono. La misma sesión que repite el mismo número ve «ya lo dejaste»; si deja otro
 *   número, la fila se actualiza. Un teléfono ya registrado por otra sesión recibe la misma respuesta de éxito que
 *   cualquier otro y el mismo estado de hilo y aviso (rotulado «no verificado; ya estaba registrado desde otra sesión»),
 *   sin crear otra fila de contacto ni revelar que existía: así nadie puede averiguar qué números hay guardados.
 * - El teléfono no se verifica (no hay SMS): se guarda como no verificado y la bandeja lo rotula así.
 * - El cliente envía la huella del texto de autorización que vio. Si no coincide con la vigente (o falta el texto en el
 *   catálogo) no se guarda nada.
 * - Exportar y borrar exigen una persona del equipo (`actor_id` > 0) que haya verificado la identidad de la titular
 *   por su cuenta, y quedan auditados. No existe ni existirá una ruta pública que las exponga.
 * - Retención de {@see self::RETENTION_DAYS} días. El almacén cifra el teléfono y el nombre y busca por huella.
 *
 * El contacto y la espera se confirman juntos: si el aviso al equipo falla, no queda un contacto huérfano. Los textos
 * salen de `web-offline.md`. La capa no conoce la base: todo lo que no es el hilo llega por un contrato o una función.
 */
final class LeaveContact {
	/** Motivo de espera que ve la asesora al abrir la bandeja. */
	public const REASON = 'offline_contact';

	/** Versión del texto de autorización de `web-offline.md`. Si el texto cambia, esta versión sube. */
	public const CONSENT_VERSION = 'web-offline-1';

	/** Días que se conserva el contacto. El texto de autorización lo declara. */
	public const RETENTION_DAYS = 30;

	/** Tamaño máximo de un lote de exportación, borrado o purga. */
	private const BATCH = 50;

	/** Intentos si otra ruta cambia el hilo entre la lectura y la escritura. */
	private const ATTEMPTS = 2;

	/** Longitud máxima del nombre. */
	private const NAME_MAX = 60;

	/**
	 * Operaciones del almacén de contactos, ya como funciones.
	 *
	 * @var array{save:Closure,for_thread:Closure,withdraw:Closure,export:Closure,erase:Closure,purge:Closure}
	 */
	private array $vault;

	/**
	 * Interruptor del canal web.
	 *
	 * @var Closure():bool
	 */
	private Closure $enabled;

	/**
	 * Horario de atención vigente.
	 *
	 * @var Closure():?BusinessHours
	 */
	private Closure $hours;

	/**
	 * Comprueba que la sesión de la visitante sigue viva.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $alive;

	/**
	 * Consume un intento de la sesión. Falso si se agotó.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $allow;

	/**
	 * Persiste el aviso al equipo.
	 *
	 * @var Closure(Conversation,string):void
	 */
	private Closure $notify;

	/**
	 * Primera línea del widget fuera de horario: cuándo se retoma la atención.
	 *
	 * @var Closure():string
	 */
	private Closure $opening;

	/**
	 * Registra las operaciones de privacidad.
	 *
	 * @var Closure(string,int,int):void
	 */
	private Closure $audit;

	/**
	 * Recibe los puertos y los resolutores.
	 *
	 * El almacén de contactos llega como un arreglo de funciones con estos nombres y firmas. La capa de infraestructura
	 * lo implementa con la misma conexión que la unidad de trabajo, para que el contacto y la espera se confirmen
	 * juntos. Contrato: el teléfono y el nombre se guardan cifrados; la búsqueda por teléfono es por huella con clave;
	 * un contacto por sesión y por teléfono lo hacen cumplir claves únicas (así decide también entre dos conexiones);
	 * la finalidad guardada es siempre de servicio.
	 *
	 * - `save( sid, thread_id, phone, name, preference, consent_version, consent_hash, at, expires ): string`, con
	 *   `created`, `updated` (la sesión cambió su número), `unchanged` (la sesión repitió el mismo número) o `taken`
	 *   (el teléfono es de otra sesión). `phone` va normalizado (`+57…`); `name` puede ser nulo. Guarda `verified=0`.
	 *   El cifrado se ata al identificador de la fila (`web_contact:<id>`; la huella si aún no existe). Solo la clave
	 *   duplicada del teléfono es `taken`: cualquier otro error del almacén se lanza. El almacén real debe hacer lo
	 *   mismo y tener una prueba de contrato.
	 * - `for_thread( thread_id ): ?array{phone:string,name:?string,preference:string,left_at:string}`.
	 * - `withdraw( sid ): int` borra los contactos de la sesión.
	 * - `export( phone, limit ): list<array{id:string,label:string,value:string}>` con la forma de OPS02.
	 * - `erase( phone, limit ): int`.
	 * - `purge( now, limit ): int` borra lo vencido.
	 *
	 * @param ConversationStore                  $store Historial condicional por versión.
	 * @param UnitOfWork                         $work Transacción compartida con el almacén de contactos.
	 * @param Clock                              $clock Reloj.
	 * @param ReplyComposer                      $replies Catálogo de textos aprobados.
	 * @param array<string,callable>             $vault Operaciones del almacén de contactos.
	 * @param callable():bool                    $enabled Verdadero si el canal web está encendido.
	 * @param callable():?BusinessHours          $hours Horario vigente, o nulo si no está configurado.
	 * @param callable(string):bool              $alive Verdadero si la sesión (`sid`) sigue viva.
	 * @param callable(string):bool              $allow Consume un intento de la sesión; falso si superó el límite.
	 * @param callable(Conversation,string):void $1$notify Persiste el aviso al equipo con su rótulo (corre dentro de la transacción).
	 * @param callable():string                  $opening Primera línea fuera de horario (por ejemplo la estimación de la espera).
	 * @param callable(string,int,int):void      $audit Registra una operación de privacidad: acción, actor y cantidad. Sin datos personales.
	 * @param string                             $account Cuenta del canal web.
	 * @throws InvalidArgumentException Si falta una operación del almacén.
	 */
	public function __construct(
		private readonly ConversationStore $store,
		private readonly UnitOfWork $work,
		private readonly Clock $clock,
		private readonly ReplyComposer $replies,
		array $vault,
		callable $enabled,
		callable $hours,
		callable $alive,
		callable $allow,
		callable $notify,
		callable $opening,
		callable $audit,
		private readonly string $account = 'bsc-web'
	) {
		$ops = array();
		foreach ( array( 'save', 'for_thread', 'withdraw', 'export', 'erase', 'purge' ) as $name ) {
			if ( ! isset( $vault[ $name ] ) || ! is_callable( $vault[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_vault' );
			}
			$ops[ $name ] = Closure::fromCallable( $vault[ $name ] );
		}
		$this->vault   = $ops;
		$this->enabled = Closure::fromCallable( $enabled );
		$this->hours   = Closure::fromCallable( $hours );
		$this->alive   = Closure::fromCallable( $alive );
		$this->allow   = Closure::fromCallable( $allow );
		$this->notify  = Closure::fromCallable( $notify );
		$this->opening = Closure::fromCallable( $opening );
		$this->audit   = Closure::fromCallable( $audit );
	}

	/**
	 * Normaliza un teléfono colombiano a `+57` y diez dígitos, o devuelve nulo.
	 *
	 * Acepta celulares (`3[0-5]x`) y fijos con indicativo (`60[1-8]`), con o sin `+57`, `57` o `0057`, y con espacios,
	 * puntos, guiones o paréntesis. Rechaza cualquier otro país, letras, diez dígitos iguales y cualquier resto.
	 *
	 * @param string $raw Texto escrito por la visitante.
	 */
	public static function normalize_phone( #[SensitiveParameter] string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw || strlen( $raw ) > 32 || 1 !== preg_match( '/^\+?[0-9 ().\-]+$/D', $raw ) ) {
			return null;
		}
		$digits  = (string) preg_replace( '/\D/', '', $raw );
		$foreign = str_starts_with( $raw, '+' );
		if ( str_starts_with( $digits, '00' ) ) {
			$digits  = substr( $digits, 2 );
			$foreign = true;
		}
		if ( $foreign ) {
			if ( ! str_starts_with( $digits, '57' ) ) {
				return null;
			}
			$digits = substr( $digits, 2 );
		} elseif ( 12 === strlen( $digits ) && str_starts_with( $digits, '57' ) ) {
			$digits = substr( $digits, 2 );
		}
		if ( 1 !== preg_match( '/^(?:3[0-5][0-9]{8}|60[1-8][0-9]{7})$/D', $digits ) || 1 === preg_match( '/^(\d)\1{9}$/D', $digits ) ) {
			return null;
		}
		return '+57' . $digits;
	}

	/**
	 * Lo que muestra el widget: si hay que ofrecer dejar el contacto y qué texto mostrar.
	 *
	 * Dentro del horario, sin horario configurado, sin el texto de autorización en el catálogo o con el canal apagado
	 * devuelve `offline` falso y todo vacío. El cliente devuelve `consent_hash` al enviar el contacto.
	 *
	 * @return array{offline:bool,text:string,consent:string,consent_version:string,consent_hash:string}
	 */
	public function offer(): array {
		$none = array(
			'offline'         => false,
			'text'            => '',
			'consent'         => '',
			'consent_version' => '',
			'consent_hash'    => '',
		);
		if ( ! $this->on() || ! $this->closed() ) {
			return $none;
		}
		try {
			$words   = $this->sections();
			$opening = trim( $this->read_opening() );
			$opening = '' === $opening ? ( $words['closed'] ?? '' ) : $opening;
			$text    = trim( $opening . ' ' . ( $words['offer'] ?? '' ) );
			$consent = $words['consent'] ?? '';
		} catch ( Throwable $error ) {
			return $none;
		}
		if ( '' === $text || '' === $consent ) {
			return $none;
		}
		return array(
			'offline'         => true,
			'text'            => $text,
			'consent'         => $consent,
			'consent_version' => self::CONSENT_VERSION,
			'consent_hash'    => hash( 'sha256', $consent ),
		);
	}

	/**
	 * Guarda el contacto y deja el hilo en espera con motivo.
	 *
	 * Entrada: `phone`, `preference` (`call` o `whatsapp`), `consent` (exactamente `true`), `consent_version`,
	 * `consent_hash` (la huella del texto que `offer()` devolvió y la visitante vio) y, si quiere, `name`. Resultado:
	 * `status` `saved`, `duplicate` o `rejected`; `reason` vacío o el código del rechazo (`disabled`, `no_session`,
	 * `rate_limited`, `not_offline`, `consent_required`, `consent_stale`, `invalid_phone`, `invalid_data`,
	 * `unavailable`, `busy`); `message` es el texto aprobado. Con `consent_stale` el resultado trae además `consent` y
	 * `consent_hash` con el texto vigente. `saved` también se devuelve cuando el teléfono ya era de otra sesión.
	 *
	 * @param string              $sid Sesión de la visitante, ya verificada por la ruta.
	 * @param int                 $team Equipo que atiende el canal web.
	 * @param array<string,mixed> $input Campos del formulario.
	 * @return array{status:string,reason:string,message:string,consent?:string,consent_hash?:string}
	 */
	public function handle( string $sid, int $team, #[SensitiveParameter] array $input ): array {
		if ( ! $this->on() ) {
			return self::result( 'rejected', 'disabled', '' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || ! $this->session_alive( $sid ) ) {
			return $this->reject( 'no_session', 'session_expired' );
		}
		if ( ! $this->permitted( $sid ) ) {
			return $this->reject( 'rate_limited', 'rate_limited' );
		}
		if ( ! $this->closed() ) {
			return $this->reject( 'not_offline', 'not_offline' );
		}
		if ( true !== ( $input['consent'] ?? null ) ) {
			return $this->reject( 'consent_required', 'consent_required' );
		}
		try {
			$words = $this->sections();
		} catch ( Throwable $error ) {
			return self::result( 'rejected', 'unavailable', '' );
		}
		$consent = $words['consent'] ?? '';
		if ( '' === $consent ) {
			return self::result( 'rejected', 'unavailable', $words['unavailable'] ?? '' );
		}
		$current = hash( 'sha256', $consent );
		$sent    = $input['consent_hash'] ?? null;
		if ( self::CONSENT_VERSION !== ( $input['consent_version'] ?? null ) || ! is_string( $sent ) || ! hash_equals( $current, $sent ) ) {
			return array(
				'status'       => 'rejected',
				'reason'       => 'consent_stale',
				'message'      => $words['consent_stale'] ?? '',
				'consent'      => $consent,
				'consent_hash' => $current,
			);
		}
		$phone = is_string( $input['phone'] ?? null ) ? self::normalize_phone( $input['phone'] ) : null;
		if ( null === $phone ) {
			return $this->reject( 'invalid_phone', 'invalid_phone' );
		}
		$name       = self::clean_name( $input['name'] ?? null );
		$preference = $input['preference'] ?? null;
		if ( false === $name || ! in_array( $preference, array( 'call', 'whatsapp' ), true ) ) {
			return $this->reject( 'invalid_data', 'invalid_data' );
		}
		// La versión y la huella que se compararon quedan como evidencia de lo que la visitante aceptó.
		$hash = $current;
		for ( $attempt = 1; $attempt <= self::ATTEMPTS; ++$attempt ) {
			try {
				$outcome = $this->work->run( fn(): string => $this->persist( $sid, $team, $phone, $name, (string) $preference, $hash ) );
				// Un teléfono de otra sesión recibe el mismo éxito: no se revela qué números hay guardados.
				return 'unchanged' === $outcome ? self::result( 'duplicate', '', $words['duplicate'] ?? '' ) : self::result( 'saved', '', $words['saved'] ?? '' );
			} catch ( DomainException $error ) {
				// Otra ruta cambió el hilo entre la lectura y la escritura: se reintenta con el hilo actual.
				continue;
			} catch ( Throwable $error ) {
				break;
			}
		}
		return self::result( 'rejected', 'busy', $words['busy'] ?? '' );
	}

	/**
	 * Borra el contacto que dejó esta sesión. No exige horario: retirar siempre se puede mientras el canal esté encendido.
	 *
	 * @param string $sid Sesión de la visitante, ya verificada por la ruta.
	 * @return array{status:string,reason:string,message:string} `withdrawn` o `rejected` con `nothing_to_withdraw`.
	 */
	public function withdraw( string $sid ): array {
		if ( ! $this->on() ) {
			return self::result( 'rejected', 'disabled', '' );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || ! $this->session_alive( $sid ) ) {
			return $this->reject( 'no_session', 'session_expired' );
		}
		$removed = $this->work->run( fn(): int => ( $this->vault['withdraw'] )( $sid ) );
		return $removed > 0 ? $this->say( 'withdrawn', 'withdrawn' ) : $this->reject( 'nothing_to_withdraw', 'withdraw_none' );
	}

	/**
	 * Lee el contacto de un hilo para la asesora. Exige que el hilo sea del equipo que consulta.
	 *
	 * El permiso de la persona sobre el equipo lo comprueba la ruta; aquí solo se evita leer un hilo ajeno.
	 *
	 * @param string $thread_id Hilo.
	 * @param int    $team Equipo autorizado.
	 * @return array{phone:string,name:?string,preference:string,left_at:string,verified:bool,notice:string}|null
	 *         `verified` es siempre falso: la bandeja debe mostrar `notice` («Número no verificado por la clienta»).
	 */
	public function contact_for_thread( string $thread_id, int $team ): ?array {
		if ( null === $this->store->get( $thread_id, $team ) ) {
			return null;
		}
		$contact = ( $this->vault['for_thread'] )( $thread_id );
		if ( null === $contact ) {
			return null;
		}
		try {
			$notice = $this->sections()['unverified'] ?? '';
		} catch ( Throwable $error ) {
			$notice = '';
		}
		return $contact + array(
			'verified' => false,
			'notice'   => $notice,
		);
	}

	/**
	 * Exporta lo guardado de un teléfono con la forma de la exportación de privacidad (OPS02).
	 *
	 * Solo para una persona del equipo que verificó la identidad de la titular por su cuenta; nunca tendrá una ruta
	 * pública, porque el teléfono no está verificado. Queda auditada (acción, actor y cantidad, sin el teléfono). Si la
	 * auditoría falla no se entrega nada. No depende del interruptor: los datos dejados existen aunque se apague el canal.
	 *
	 * @param string $phone Teléfono como lo escribió la titular.
	 * @param int    $actor_id Persona del equipo que atiende la solicitud.
	 * @return list<array{id:string,label:string,value:string}>
	 * @throws InvalidArgumentException Con `actor_required` si no hay actor; el almacén no se toca.
	 */
	public function export( #[SensitiveParameter] string $phone, int $actor_id ): array {
		self::require_actor( $actor_id );
		$normal = self::normalize_phone( $phone );
		$rows   = null === $normal ? array() : ( $this->vault['export'] )( $normal, self::BATCH );
		( $this->audit )( 'web_contact.export', $actor_id, count( $rows ) );
		return $rows;
	}

	/**
	 * Borra lo guardado de un teléfono (OPS02). Mismas condiciones que {@see self::export()}.
	 *
	 * @param string $phone Teléfono como lo escribió la titular.
	 * @param int    $actor_id Persona del equipo que atiende la solicitud.
	 * @return int Contactos borrados.
	 * @throws InvalidArgumentException Con `actor_required` si no hay actor; el almacén no se toca.
	 */
	public function erase( #[SensitiveParameter] string $phone, int $actor_id ): int {
		self::require_actor( $actor_id );
		$normal = self::normalize_phone( $phone );
		$erased = null === $normal ? 0 : (int) ( $this->vault['erase'] )( $normal, self::BATCH );
		( $this->audit )( 'web_contact.erase', $actor_id, $erased );
		return $erased;
	}

	/**
	 * Exige una persona del equipo.
	 *
	 * @param int $actor_id Actor.
	 * @throws InvalidArgumentException Si no es una persona válida.
	 */
	private static function require_actor( int $actor_id ): void {
		if ( $actor_id < 1 ) {
			throw new InvalidArgumentException( 'actor_required' );
		}
	}

	/**
	 * Borra los contactos vencidos. Lo invoca la tarea periódica; no depende del interruptor para no dejar datos viejos.
	 *
	 * @return int Contactos borrados en el lote.
	 */
	public function purge(): int {
		return ( $this->vault['purge'] )( $this->clock->now(), self::BATCH );
	}

	/**
	 * Escribe el contacto y la espera dentro de la transacción.
	 *
	 * @param string      $sid Sesión.
	 * @param int         $team Equipo.
	 * @param string      $phone Teléfono normalizado.
	 * @param string|null $name Nombre opcional.
	 * @param string      $preference `call` o `whatsapp`.
	 * @param string      $hash Huella del texto de autorización mostrado.
	 * @return string `created`, `updated`, `unchanged` o `taken` (el teléfono es de otra sesión: no hay fila nueva, pero el hilo y el aviso son los mismos).
	 * @throws DomainException Si el hilo cambió por otra causa.
	 */
	private function persist( string $sid, int $team, #[SensitiveParameter] string $phone, #[SensitiveParameter] ?string $name, string $preference, string $hash ): string {
		$identity = $this->store->identity( new Identity( 'web', $this->account, $sid ) );
		$thread   = $this->store->thread( (string) $identity->id, $team );
		$now      = $this->clock->now();
		$outcome  = ( $this->vault['save'] )( $sid, $thread->id, $phone, $name, $preference, self::CONSENT_VERSION, $hash, $now, $now->modify( '+' . self::RETENTION_DAYS . ' days' ) );
		// El resultado del almacén no decide el hilo: la espera y el aviso son los mismos con `taken` que con `created`.
		if ( 'unchanged' !== $outcome && ConversationState::Bot === $thread->state ) {
			$next = $thread->request_human( self::REASON, $now );
			$this->store->save( $next, $thread->version );
			( $this->notify )( $next, $this->note( 'taken' === $outcome ? 'taken_notice' : 'unverified' ) );
		}
		return 'created' === $outcome || 'updated' === $outcome || 'unchanged' === $outcome ? $outcome : 'taken';
	}

	/**
	 * Rótulo del aviso al equipo, o vacío si el catálogo falla.
	 *
	 * @param string $section Sección de `web-offline`.
	 */
	private function note( string $section ): string {
		try {
			return $this->sections()[ $section ] ?? '';
		} catch ( Throwable $error ) {
			return '';
		}
	}

	/** Verdadero si el canal web está encendido. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** Verdadero solo si hay horario configurado y ahora está cerrado o es festivo. */
	private function closed(): bool {
		try {
			$hours = ( $this->hours )();
			$now   = $this->clock->now();
			return null !== $hours && ( ! $hours->is_open( $now ) || ColombianHolidays::is_holiday( $now ) );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Comprueba la sesión sin dejar que un error la dé por viva.
	 *
	 * @param string $sid Sesión.
	 */
	private function session_alive( string $sid ): bool {
		try {
			return true === ( $this->alive )( $sid );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Consume un intento. Si el contador falla, se niega.
	 *
	 * @param string $sid Sesión.
	 */
	private function permitted( string $sid ): bool {
		try {
			return true === ( $this->allow )( $sid );
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/** Primera línea del widget, o vacío si no se puede calcular. */
	private function read_opening(): string {
		try {
			return ( $this->opening )();
		} catch ( Throwable $error ) {
			return '';
		}
	}

	/**
	 * Valida el nombre opcional.
	 *
	 * @param mixed $value Valor recibido.
	 * @return string|null|false Nombre limpio, nulo si no hay, falso si es inválido.
	 */
	private static function clean_name( #[SensitiveParameter] mixed $value ): string|null|false {
		if ( null === $value ) {
			return null;
		}
		if ( ! is_string( $value ) ) {
			return false;
		}
		$name = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		if ( '' === $name ) {
			return null;
		}
		return 1 === preg_match( '/^\p{L}[\p{L} .\'-]{0,' . ( self::NAME_MAX - 1 ) . '}$/uD', $name ) ? $name : false;
	}

	/**
	 * Rechazo con el texto aprobado.
	 *
	 * @param string $reason Código estable.
	 * @param string $section Sección de `web-offline`.
	 * @return array{status:string,reason:string,message:string}
	 */
	private function reject( string $reason, string $section ): array {
		return $this->say( 'rejected', $section, $reason );
	}

	/**
	 * Resultado con el texto de una sección, o vacío si el catálogo falla.
	 *
	 * @param string $status Estado.
	 * @param string $section Sección de `web-offline`.
	 * @param string $reason Código del rechazo.
	 * @return array{status:string,reason:string,message:string}
	 */
	private function say( string $status, string $section, string $reason = '' ): array {
		try {
			$words = $this->sections();
		} catch ( Throwable $error ) {
			$words = array();
		}
		return self::result( $status, $reason, $words[ $section ] ?? '' );
	}

	/**
	 * Forma única del resultado.
	 *
	 * @param string $status Estado.
	 * @param string $reason Código del rechazo.
	 * @param string $message Texto para la visitante.
	 * @return array{status:string,reason:string,message:string}
	 */
	private static function result( string $status, string $reason, string $message ): array {
		return array(
			'status'  => $status,
			'reason'  => $reason,
			'message' => $message,
		);
	}

	/**
	 * Compone `web-offline` y lo separa en sus secciones `## nombre`.
	 *
	 * @return array<string,string>
	 */
	private function sections(): array {
		$text  = $this->replies->render( 'web-offline', array( 'code' => '' ) );
		$parts = preg_split( '/^##[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		return $out;
	}
}
