<?php
/**
 * Continuidad del chat web en WhatsApp.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Web;

use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\ReplyComposer;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * Arma el enlace `wa.me` con el número oficial y un texto prellenado.
 *
 * El enlace solo lleva el número del negocio y el texto aprobado: ningún dato de la visitante, ni su teléfono, ni su
 * nombre, ni el hilo ni la sesión. Si hace falta reconocer después la conversación, el texto incluye un código corto
 * de un solo uso (ocho caracteres al azar, con letras y dígitos sin ambigüedad) que vence en una hora. El código no
 * se deriva de nada: el almacén guarda su huella y la sesión a la que apunta, y lo entrega una sola vez.
 *
 * **Resumen mínimo (CAN04).** Quien sigue por WhatsApp no repite lo que ya eligió: al emitir el código se guarda, junto a
 * él y con la misma vida, un resumen con el asunto de la página y las líneas de la bolsa (producto, cantidad y nombre).
 * El resumen no viaja en el enlace y no admite notas, dirección, teléfono, correo ni token de pago: se copia por lista
 * blanca. Se entrega solo si el código se canjea y el vínculo se comprueba (`claim_summary` exige el resultado
 * `linked` de `LinkThreads`); un código reutilizado, vencido o canjeado por otro número no entrega nada. Esta clase no
 * envía mensajes: abrir la conversación es un acto de la clienta, que escribe primero y abre la ventana de 24 h.
 *
 * El enlace no depende del horario: seguir por WhatsApp es válido a cualquier hora. Con el canal web apagado no se
 * lee ni se escribe nada.
 */
final class ContinueOnWhatsApp {
	/** Caracteres del código: sin I, L, O, 0 ni 1. */
	private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

	/** Longitud del código. */
	private const CODE_LENGTH = 8;

	/** Segundos que vive un código. */
	public const CODE_TTL = 3600;

	/** Candidatos que se prueban por mensaje entrante: sirve para reconocer un código, no para adivinarlo. */
	private const CANDIDATES = 3;

	/** Tamaño máximo de un lote de purga. */
	private const BATCH = 100;

	/** Líneas máximas del resumen. */
	public const SUMMARY_ITEMS = 20;

	/** Caracteres máximos del asunto y de cada nombre de producto. */
	public const SUMMARY_TEXT = 80;

	/**
	 * Operaciones del almacén de códigos, ya como funciones.
	 *
	 * @var array{issue:Closure,redeem:Closure,erase_session:Closure,purge:Closure}
	 */
	private array $codes;

	/**
	 * Guarda y entrega el resumen; nulos si el almacén no lo ofrece.
	 *
	 * @var array{keep:?Closure,take:?Closure}
	 */
	private array $summary_ops;

	/**
	 * Resumen canjeado por el último código, a la espera de que el vínculo se compruebe.
	 *
	 * @var array{sid:string,summary:?array<string,mixed>}|null
	 */
	private ?array $held = null;

	/**
	 * Interruptor del canal web.
	 *
	 * @var Closure():bool
	 */
	private Closure $enabled;

	/**
	 * Número oficial de WhatsApp configurado.
	 *
	 * @var Closure():?string
	 */
	private Closure $number;

	/**
	 * Comprueba que la sesión sigue viva.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $alive;

	/**
	 * Consume un intento de la sesión.
	 *
	 * @var Closure(string):bool
	 */
	private Closure $allow;

	/**
	 * Recibe los puertos y los resolutores.
	 *
	 * El almacén de códigos llega como un arreglo de funciones. Contrato: solo se guarda la huella con clave del
	 * código, nunca el código; emitir uno nuevo para una sesión reemplaza el anterior; canjear es una sola sentencia
	 * atómica que marca el código como usado y falla si ya estaba usado o vencido.
	 *
	 * - `issue( sid, code, expires ): void` guarda la huella y borra el código anterior de esa sesión.
	 * - `redeem( code, now ): ?string` gasta el código y devuelve la sesión a la que apunta, o nulo.
	 * - `erase_session( sid ): int`.
	 * - `purge( now, limit ): int` borra los códigos usados o vencidos.
	 * - Opcionales, del resumen: `keep( sid, json, expires ): void` guarda el resumen de la sesión (reemplaza el
	 *   anterior) y `take( sid, now ): ?string` lo entrega una sola vez si no venció. `erase_session` y `purge` también
	 *   borran los resúmenes. Sin ellas el traspaso conserva la conversación y no el resumen.
	 *
	 * @param Clock                  $clock Reloj.
	 * @param ReplyComposer          $replies Catálogo de textos aprobados.
	 * @param array<string,callable> $codes Operaciones del almacén de códigos.
	 * @param callable():bool        $enabled Verdadero si el canal web está encendido.
	 * @param callable():?string     $number Número oficial configurado, o nulo si no lo hay.
	 * @param callable(string):bool  $alive Verdadero si la sesión (`sid`) sigue viva.
	 * @param callable(string):bool  $allow Consume un intento de la sesión; falso si superó el límite.
	 * @throws InvalidArgumentException Si falta una operación del almacén.
	 */
	public function __construct(
		private readonly Clock $clock,
		private readonly ReplyComposer $replies,
		array $codes,
		callable $enabled,
		callable $number,
		callable $alive,
		callable $allow
	) {
		$ops = array();
		foreach ( array( 'issue', 'redeem', 'erase_session', 'purge' ) as $name ) {
			if ( ! isset( $codes[ $name ] ) || ! is_callable( $codes[ $name ] ) ) {
				throw new InvalidArgumentException( 'invalid_vault' );
			}
			$ops[ $name ] = Closure::fromCallable( $codes[ $name ] );
		}
		$this->codes   = $ops;
		$this->summary_ops = array(
			'keep' => isset( $codes['keep'] ) && is_callable( $codes['keep'] ) ? Closure::fromCallable( $codes['keep'] ) : null,
			'take' => isset( $codes['take'] ) && is_callable( $codes['take'] ) ? Closure::fromCallable( $codes['take'] ) : null,
		);
		$this->enabled = Closure::fromCallable( $enabled );
		$this->number  = Closure::fromCallable( $number );
		$this->alive   = Closure::fromCallable( $alive );
		$this->allow   = Closure::fromCallable( $allow );
	}

	/**
	 * Si seguir por WhatsApp se puede ofrecer: canal encendido, número oficial válido y sesión viva. No emite código, no consume
	 * intentos y no escribe nada: solo decide si el widget muestra el botón.
	 *
	 * @param string $sid Sesión de la visitante, ya verificada por la ruta.
	 */
	public function available( string $sid ): bool {
		return $this->on() && null !== $this->official_number() && 1 === preg_match( '/^[0-9a-f]{32}$/D', $sid ) && $this->session_alive( $sid );
	}

	/**
	 * Arma el enlace de WhatsApp.
	 *
	 * Resultado: `status` `ok` o `rejected`; `reason` vacío o `disabled`, `no_number`, `no_session`, `rate_limited`,
	 * `unavailable`; `message` el texto del botón o del rechazo; `url` el enlace, o nulo; `expires_in` los segundos
	 * que vale el código, o nulo si no hay código.
	 *
	 * @param string                           $sid Sesión de la visitante, ya verificada por la ruta.
	 * @param bool                             $with_code Si se enlaza la conversación con un código de un solo uso.
	 * @param array<int,array<string,mixed>>|null $cart Líneas de la bolsa (`WooSessionCart::handoff_lines`); solo con código.
	 * @param string|null                      $subject Asunto de la página (etiqueta de producto o categoría); solo con código.
	 * @return array{status:string,reason:string,message:string,url:?string,expires_in:?int}
	 */
	public function link( string $sid, bool $with_code = false, ?array $cart = null, ?string $subject = null ): array {
		if ( ! $this->on() ) {
			return self::result( 'rejected', 'disabled', '', null, null );
		}
		try {
			$words = $this->sections();
		} catch ( Throwable $error ) {
			return self::result( 'rejected', 'unavailable', '', null, null );
		}
		$number = $this->official_number();
		if ( null === $number ) {
			return self::result( 'rejected', 'no_number', $words['no_number'] ?? '', null, null );
		}
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) || ! $this->session_alive( $sid ) ) {
			return self::result( 'rejected', 'no_session', $words['session_expired'] ?? '', null, null );
		}
		if ( ! $this->permitted( $sid ) ) {
			return self::result( 'rejected', 'rate_limited', $words['rate_limited'] ?? '', null, null );
		}
		$code = null;
		$text = $words['whatsapp_text_plain'] ?? '';
		if ( $with_code ) {
			$code = self::new_code();
			try {
				$text = $this->replies->render( 'web-offline', array( 'code' => $code ) );
				$text = self::section( $text, 'whatsapp_text' );
				$expires = $this->clock->now()->modify( '+' . self::CODE_TTL . ' seconds' );
				( $this->codes['issue'] )( $sid, $code, $expires );
				$summary = self::summarize( $cart ?? array(), $subject );
				if ( null !== $this->summary_ops['keep'] ) {
					try {
						// Siempre se reemplaza el resumen anterior de la sesión: un código nuevo no hereda el viejo.
						( $this->summary_ops['keep'] )( $sid, null === $summary ? '' : (string) json_encode( $summary, JSON_UNESCAPED_UNICODE ), $expires );
					} catch ( Throwable $error ) {
						$this->forget( $sid );
						throw $error;
					}
				}
			} catch ( Throwable $error ) {
				return self::result( 'rejected', 'unavailable', $words['unavailable'] ?? '', null, null );
			}
		}
		if ( '' === $text ) {
			return self::result( 'rejected', 'unavailable', $words['unavailable'] ?? '', null, null );
		}
		return self::result( 'ok', '', $words['whatsapp_offer'] ?? '', 'https://wa.me/' . $number . '?text=' . rawurlencode( $text ), null === $code ? null : self::CODE_TTL );
	}

	/**
	 * Reconoce un código de referencia en el mensaje que llega por WhatsApp y lo gasta.
	 *
	 * Devuelve la sesión web a la que apunta, o nulo si no hay código, ya se usó, venció o no existe. Prueba solo los
	 * primeros candidatos del mensaje. No depende del interruptor del canal: un código emitido sigue siendo de un solo
	 * uso aunque se apague el canal, y gastarlo no escribe nada más.
	 *
	 * @param string $text Texto del mensaje entrante.
	 * @return string|null Sesión web enlazada.
	 */
	public function redeem( string $text ): ?string {
		$this->held = null;
		$text = strtoupper( mb_substr( $text, 0, 600, 'UTF-8' ) );
		if ( false === preg_match_all( '/(?<![A-Z0-9])[' . self::ALPHABET . ']{' . self::CODE_LENGTH . '}(?![A-Z0-9])/', $text, $found ) ) {
			return null;
		}
		$tried = 0;
		foreach ( $found[0] as $candidate ) {
			if ( 1 !== preg_match( '/[2-9]/', $candidate ) || 1 !== preg_match( '/[A-Z]/', $candidate ) ) {
				continue;
			}
			if ( ++$tried > self::CANDIDATES ) {
				break;
			}
			$sid = ( $this->codes['redeem'] )( $candidate, $this->clock->now() );
			if ( null !== $sid ) {
				$this->held = array(
					'sid'     => $sid,
					'summary' => $this->take_summary( $sid ),
				);
				return $sid;
			}
		}
		return null;
	}

	/**
	 * Entrega el resumen del último código canjeado, y solo si el vínculo quedó comprobado.
	 *
	 * Se llama con el resultado de `LinkThreads::from_whatsapp`. Cualquier resultado que no sea `linked` (código de otro
	 * número, dos clientas distintas, límite, vínculo ya hecho o deshecho) descarta el resumen sin entregarlo. Se entrega
	 * una sola vez.
	 *
	 * @param array<string,mixed> $result Resultado de `from_whatsapp`.
	 * @return array{sid:string,summary:array<string,mixed>}|null Sesión web y resumen limpio, o nulo.
	 */
	public function claim_summary( array $result ): ?array {
		$held       = $this->held;
		$this->held = null;
		if ( null === $held || null === $held['summary'] || 'linked' !== ( $result['status'] ?? null ) ) {
			return null;
		}
		return array(
			'sid'     => $held['sid'],
			'summary' => $held['summary'],
		);
	}

	/**
	 * Resumen mínimo de un traspaso: asunto y líneas de la bolsa, copiados por lista blanca.
	 *
	 * Cada línea conserva solo producto, cantidad y nombre. Notas, dirección, teléfono, correo, token de pago, variación o
	 * cualquier otra clave se descartan; también el texto que parezca marcado, un enlace, un correo o un teléfono.
	 *
	 * @param array<int,mixed> $cart Líneas de la bolsa.
	 * @param string|null      $subject Asunto de la página.
	 * @return array{v:int,subject:?string,items:list<array{id:int,qty:int,label:string}>}|null Nulo si no queda nada.
	 */
	public static function summarize( array $cart, ?string $subject ): ?array {
		$items = array();
		foreach ( $cart as $line ) {
			if ( count( $items ) >= self::SUMMARY_ITEMS ) {
				break;
			}
			if ( ! is_array( $line ) ) {
				continue;
			}
			$id  = $line['product_id'] ?? ( $line['id'] ?? null );
			$qty = $line['quantity'] ?? ( $line['qty'] ?? null );
			if ( ! is_int( $id ) || $id < 1 || ! is_int( $qty ) || $qty < 1 ) {
				continue;
			}
			$label  = $line['label'] ?? '';
			$items[] = array(
				'id'    => $id,
				'qty'   => min( $qty, 99 ),
				'label' => is_string( $label ) ? self::plain( $label ) : '',
			);
		}
		$subject = null === $subject ? '' : self::plain( $subject );
		if ( array() === $items && '' === $subject ) {
			return null;
		}
		return array(
			'v'       => 1,
			'subject' => '' === $subject ? null : $subject,
			'items'   => $items,
		);
	}

	/**
	 * Texto corto y plano, o vacío si parece marcado, un enlace, un correo o un teléfono.
	 *
	 * @param string $text Texto.
	 */
	private static function plain( string $text ): string {
		$text = trim( (string) preg_replace( '/[\p{Cc}\p{Cf}\x{2028}\x{2029}\s]+/u', ' ', $text ) );
		$text = mb_substr( $text, 0, self::SUMMARY_TEXT, 'UTF-8' );
		if ( 1 === preg_match( '/<[A-Za-z\/!?]|:\/\/|www\.|@|\d[\d .()-]{6,}\d/u', $text ) ) {
			return '';
		}
		return $text;
	}

	/**
	 * Lee el resumen de una sesión una sola vez y lo limpia otra vez; un fallo no impide el traspaso.
	 *
	 * @param string $sid Sesión.
	 * @return array<string,mixed>|null
	 */
	private function take_summary( string $sid ): ?array {
		if ( null === $this->summary_ops['take'] ) {
			return null;
		}
		try {
			$json = ( $this->summary_ops['take'] )( $sid, $this->clock->now() );
			$data = is_string( $json ) && '' !== $json && strlen( $json ) <= 8192 ? json_decode( $json, true ) : null;
		} catch ( Throwable $error ) {
			return null;
		}
		if ( ! is_array( $data ) || 1 !== ( $data['v'] ?? null ) || ! is_array( $data['items'] ?? null ) ) {
			return null;
		}
		return self::summarize( $data['items'], is_string( $data['subject'] ?? null ) ? $data['subject'] : null );
	}

	/**
	 * Borra los códigos y resúmenes de una sesión sin dejar que un error escape.
	 *
	 * @param string $sid Sesión.
	 */
	private function forget( string $sid ): void {
		try {
			( $this->codes['erase_session'] )( $sid );
		} catch ( Throwable $error ) {
			unset( $error ); // Lo que quede vence solo y la purga lo borra.
		}
	}

	/**
	 * Borra los códigos de una sesión.
	 *
	 * @param string $sid Sesión.
	 * @return int Códigos borrados.
	 */
	public function erase_session( string $sid ): int {
		return 1 === preg_match( '/^[0-9a-f]{32}$/D', $sid ) ? ( $this->codes['erase_session'] )( $sid ) : 0;
	}

	/**
	 * Borra los códigos usados o vencidos. Lo invoca la tarea periódica.
	 *
	 * @return int Códigos borrados en el lote.
	 */
	public function purge(): int {
		return ( $this->codes['purge'] )( $this->clock->now(), self::BATCH );
	}

	/** Número oficial sin signos (`57…`), o nulo si falta o no es un celular colombiano. */
	private function official_number(): ?string {
		try {
			$raw = ( $this->number )();
		} catch ( Throwable $error ) {
			return null;
		}
		$normal = is_string( $raw ) ? LeaveContact::normalize_phone( $raw ) : null;
		return null !== $normal && str_starts_with( $normal, '+573' ) ? substr( $normal, 1 ) : null;
	}

	/** Verdadero si el canal web está encendido. */
	private function on(): bool {
		try {
			return true === ( $this->enabled )();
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

	/**
	 * Código al azar con al menos una letra y un dígito.
	 *
	 * @throws \Random\RandomException Si el sistema no tiene fuente de azar.
	 */
	private static function new_code(): string {
		do {
			$code = '';
			for ( $i = 0; $i < self::CODE_LENGTH; ++$i ) {
				$code .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
			}
		} while ( 1 !== preg_match( '/[2-9]/', $code ) || 1 !== preg_match( '/[A-Z]/', $code ) );
		return $code;
	}

	/**
	 * Secciones de `web-offline` sin código.
	 *
	 * @return array<string,string>
	 */
	private function sections(): array {
		return self::parse( $this->replies->render( 'web-offline', array( 'code' => '' ) ) );
	}

	/**
	 * Una sección del catálogo ya compuesto.
	 *
	 * @param string $text Catálogo compuesto.
	 * @param string $name Sección.
	 */
	private static function section( string $text, string $name ): string {
		return self::parse( $text )[ $name ] ?? '';
	}

	/**
	 * Separa el catálogo en sus secciones `## nombre`.
	 *
	 * @param string $text Catálogo compuesto.
	 * @return array<string,string>
	 */
	private static function parse( string $text ): array {
		$parts = preg_split( '/^##[ \t]+([a-z_]+)[ \t]*\r?$/m', $text, -1, PREG_SPLIT_DELIM_CAPTURE );
		$out   = array();
		for ( $i = 1, $n = is_array( $parts ) ? count( $parts ) : 0; $i + 1 < $n; $i += 2 ) {
			$out[ $parts[ $i ] ] = trim( $parts[ $i + 1 ] );
		}
		return $out;
	}

	/**
	 * Forma única del resultado.
	 *
	 * @param string      $status Estado.
	 * @param string      $reason Código del rechazo.
	 * @param string      $message Texto.
	 * @param string|null $url Enlace.
	 * @param int|null    $expires_in Vida del código.
	 * @return array{status:string,reason:string,message:string,url:?string,expires_in:?int}
	 */
	private static function result( string $status, string $reason, string $message, ?string $url, ?int $expires_in ): array {
		return array(
			'status'     => $status,
			'reason'     => $reason,
			'message'    => $message,
			'url'        => $url,
			'expires_in' => $expires_in,
		);
	}
}
