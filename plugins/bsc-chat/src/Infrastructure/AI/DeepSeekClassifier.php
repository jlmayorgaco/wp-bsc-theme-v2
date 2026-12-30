<?php
/**
 * Adaptador del clasificador DeepSeek.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\ContextBuilder as ContextBuilderPort;
use BSC\Chat\Ports\IntentClassifier;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Clasifica mediante un transporte compatible con wp_remote_post.
 *
 * Solo el transporte inyectado habla con la red: ninguna prueba llama al proveedor. La salida del modelo se acepta
 * únicamente si es un objeto con la clave `intent` y una etiqueta del vocabulario cerrado; cualquier otro texto
 * se trata como no disponible y el turno sigue con reglas locales o una asesora.
 */
final class DeepSeekClassifier implements IntentClassifier {
	/** Punto de entrada de fábrica. */
	public const URL = 'https://api.deepseek.com/chat/completions';

	/** Modelo de fábrica. */
	public const MODEL = 'deepseek-flash';

	/** Pausas antes de cada reintento, en milisegundos. */
	private const BACKOFF_MS = array( 250, 750 );

	private const BODY_LIMIT = 32768;

	private const MAX_TOKENS = 96;

	/**
	 * Último consumo confirmado, sin texto ni datos del cliente.
	 *
	 * @var array{prompt_tokens:int,completion_tokens:int}|null
	 */
	private ?array $usage = null;

	/**
	 * Reintentos tras un primer fallo.
	 *
	 * @var int
	 */
	private readonly int $retries;

	/**
	 * Pausa entre reintentos, inyectable para las pruebas.
	 *
	 * @var Closure
	 */
	private readonly Closure $sleep;

	/**
	 * Expone el consumo únicamente para la llamada que acaba de terminar.
	 *
	 * Con reintentos suma todos los intentos que se pudieron facturar. Es nulo si algún dato del consumo final no es
	 * verificable: quien concilia debe conservar entonces la reserva completa.
	 *
	 * @return array{prompt_tokens:int,completion_tokens:int}|null
	 */
	public function usage(): ?array {
		return $this->usage;
	}

	/**
	 * Recibe el secreto del servidor, la instrucción compilada y el cliente HTTP.
	 *
	 * @param string       $key Clave del servidor.
	 * @param string       $prompt Prompt compilado administrado por el servidor.
	 * @param Closure      $post Transporte HTTP inyectado.
	 * @param string       $model Modelo configurado por el servidor.
	 * @param string       $url Punto de entrada HTTPS de `chat/completions`, nunca dictado por una persona usuaria.
	 * @param int|float    $timeout Segundos máximos por intento.
	 * @param int          $retries Reintentos tras un fallo (0 a 2).
	 * @param Closure|null $sleep Pausa en milisegundos entre intentos.
	 * @param ContextBuilderPort|null $validator Depuración con la que se revalida el texto antes de enviarlo. Sin ella, el vocabulario cerrado de `ContextBuilder`; el módulo inyecta `HistoryContext`.
	 * @throws InvalidArgumentException Si el destino, el modelo, el tiempo o los reintentos no son válidos.
	 */
	public function __construct(
		#[SensitiveParameter] private readonly string $key,
		#[SensitiveParameter] private readonly string $prompt,
		private readonly Closure $post,
		private readonly string $model = self::MODEL,
		private readonly string $url = self::URL,
		private readonly int|float $timeout = 8,
		int $retries = 2,
		?Closure $sleep = null,
		private readonly ?ContextBuilderPort $validator = null
	) {
		if ( ! self::valid_target( $url, $model ) || $timeout <= 0 || $timeout > 30 || $retries < 0 || $retries > 2 ) {
			throw new InvalidArgumentException( 'invalid_classifier_config' );
		}
		$this->retries = $retries;
		$this->sleep   = $sleep ?? static function ( int $milliseconds ): void {
			usleep( $milliseconds * 1000 );
		};
	}

	/**
	 * Revalida el contexto antes de enviarlo y valida toda la respuesta.
	 *
	 * @param SafeContext $context Texto autorizado.
	 * @throws RuntimeException Si la clasificación no está disponible.
	 */
	public function classify( #[SensitiveParameter] SafeContext $context ): Intent {
		$this->usage = null;
		try {
			$text   = $this->revalidate( $context->text );
			$prompt = trim( $this->prompt );
			if ( '' === $this->key || preg_match( '/[\x00-\x20\x7f]/', $this->key ) || '' === $prompt || strlen( $prompt ) >= 16384 || false === stripos( $prompt, 'json' ) ) {
				throw new RuntimeException( 'classifier_unavailable' );
			}
			$payload = array(
				'model'           => $this->model,
				'thinking'        => array( 'type' => 'disabled' ),
				'stream'          => false,
				'max_tokens'      => self::MAX_TOKENS,
				'response_format' => array( 'type' => 'json_object' ),
				'messages'        => array(
					array(
						'role'    => 'system',
						'content' => $prompt,
					),
					array(
						'role'    => 'user',
						'content' => $text,
					),
				),
			);
			$options = array(
				'timeout'             => $this->timeout,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => self::BODY_LIMIT,
				'headers'             => array(
					'Authorization' => 'Bearer ' . $this->key,
					'Content-Type'  => 'application/json',
				),
				'body'                => wp_json_encode( $payload, JSON_THROW_ON_ERROR ),
			);
			$guard   = new ResponseGuard();
			$result  = self::exchange(
				$this->post,
				$this->url,
				$options,
				self::MAX_TOKENS,
				(float) $this->timeout,
				static function ( string $content ) use ( $guard ): Intent {
					return $guard->parse( $content ) ?? throw new RuntimeException( 'invalid' );
				},
				array(
					'auth'        => 'classifier_unavailable',
					'busy'        => 'classifier_unavailable',
					'timeout'     => 'classifier_unavailable',
					'unavailable' => 'classifier_unavailable',
					'invalid'     => 'classifier_unavailable',
				),
				$this->retries,
				$this->sleep,
				20.0
			);
			$this->usage = $result['usage'];
			return $result['value'];
		} catch ( Throwable $failure ) {
			// No conservar excepciones del transporte, que pueden contener datos privados.
			throw new RuntimeException( 'classifier_unavailable' );
		}
	}

	/**
	 * Vuelve a depurar el texto con la minimización configurada, sin deshacer las marcas que ya lleva.
	 *
	 * `HistoryContext` escribe `[correo]`, `[dato]`, etc. y quita todo corchete del texto que recibe. Una segunda pasada
	 * sobre un texto ya depurado borraría esas marcas y dejaría palabras sueltas, así que se protegen durante la revisión y
	 * se restauran después. Lo que la segunda pasada todavía encuentre (un tema sensible, un dato) sí se redacta o se rechaza.
	 *
	 * @param string $text Texto de un `SafeContext`.
	 * @throws InvalidArgumentException Si el texto es sensible o no queda contenido.
	 */
	private function revalidate( #[SensitiveParameter] string $text ): string {
		$labels = array( 'correo', 'número', 'enlace', 'usuario', 'dirección', 'nombre', 'salud', 'dato', 'fecha', 'instrucción' );
		$sealed = (string) preg_replace_callback(
			'/\[(' . implode( '|', $labels ) . ')\]/u',
			static fn( array $found ): string => ' zzmark' . chr( 97 + (int) array_search( $found[1], $labels, true ) ) . 'zz ',
			$text
		);
		$clean = ( $this->validator ?? new ContextBuilder() )->build( $sealed )->text;
		$clean = (string) preg_replace_callback(
			'/\s*zzmark([a-j])zz\s*/u',
			static fn( array $found ): string => ' [' . ( $labels[ ord( $found[1] ) - 97 ] ?? 'dato' ) . '] ',
			$clean
		);
		return trim( (string) preg_replace( '/\s+/u', ' ', $clean ) );
	}

	/**
	 * Comprueba que el modelo y el destino salgan de la configuración del servidor y sean seguros.
	 *
	 * @param string $url Punto de entrada.
	 * @param string $model Modelo.
	 */
	public static function valid_target( string $url, string $model ): bool {
		return str_starts_with( $url, 'https://' ) && false !== filter_var( $url, FILTER_VALIDATE_URL )
			&& 1 !== preg_match( '~^https://[^/?#]*@|[\\\\\s?#]~', $url ) && 1 === preg_match( '/^[\w.:-]{1,64}$/D', $model );
	}

	/**
	 * Envía una solicitud con reintentos acotados y devuelve el valor validado y el consumo total.
	 *
	 * Reglas:
	 * - 401 y 403 no se reintentan. 429, 5xx, un fallo de transporte, un tiempo agotado del transporte y un contenido
	 *   inválido sí, hasta `$retries` veces y dentro de `$deadline` segundos en total.
	 * - Todos los intentos viven bajo la misma reserva del llamador. Tras un intento que pudo facturarse (tiempo
	 *   agotado, respuesta ilegible o con contenido rechazado) solo se permite un intento más.
	 * - El consumo es la suma de lo informado por cada intento, más una cota conservadora de los intentos que se
	 *   pudieron facturar sin informar. Si el consumo del intento final no es verificable, es nulo.
	 * - Una respuesta que llega después del tiempo máximo no se reintenta.
	 * - Si todos los intentos fallan, el llamador conserva la reserva completa: el costo de un fallo es incierto.
	 *
	 * @param Closure              $post Transporte.
	 * @param string               $url Destino.
	 * @param array<string,mixed>  $options Argumentos del transporte, con `body`.
	 * @param int                  $max_tokens Tope de tokens de salida por intento.
	 * @param float                $timeout Segundos máximos por intento.
	 * @param Closure              $accept Valida el texto del modelo: devuelve el valor o lanza.
	 * @param array<string,string> $codes Códigos de excepción: auth, busy, timeout, unavailable e invalid.
	 * @param int                  $retries Reintentos tras un fallo.
	 * @param Closure              $sleep Pausa en milisegundos.
	 * @param float                $deadline Segundos totales máximos.
	 * @return array{value:mixed,usage:array{prompt_tokens:int,completion_tokens:int}|null}
	 * @throws RuntimeException Con un código estable de `$codes` y sin el cuerpo del proveedor.
	 */
	public static function exchange( Closure $post, string $url, array $options, int $max_tokens, float $timeout, Closure $accept, array $codes, int $retries, Closure $sleep, float $deadline ): array {
		$begin    = hrtime( true );
		$input    = 0;
		$output   = 0;
		$billable = 0;
		$kind     = 'unavailable';
		$first    = null;
		$size     = strlen( (string) ( $options['body'] ?? '' ) );
		for ( $attempt = 0; $attempt <= $retries; $attempt++ ) {
			if ( $attempt > 0 ) {
				$wait = self::BACKOFF_MS[ min( $attempt - 1, count( self::BACKOFF_MS ) - 1 ) ];
				if ( ( hrtime( true ) - $begin ) / 1000000000 + $wait / 1000 + $timeout > $deadline ) {
					break;
				}
				$sleep( $wait );
			}
			$step = self::attempt( $post, $url, $options, $max_tokens, $timeout, $accept );
			$kind = $step['kind'];
			if ( 'ok' === $kind ) {
				$usage = $step['usage'];
				if ( null !== $usage ) {
					$usage = array(
						'prompt_tokens'     => $usage['prompt_tokens'] + $input,
						'completion_tokens' => $usage['completion_tokens'] + $output,
					);
				}
				return array(
					'value' => $step['value'],
					'usage' => $usage,
				);
			}
			if ( 'known' === $step['billing'] ) {
				$input  += $step['usage']['prompt_tokens'] ?? 0;
				$output += $step['usage']['completion_tokens'] ?? 0;
				++$billable;
			} elseif ( 'unknown' === $step['billing'] ) {
				// Cota conservadora de lo que pudo cobrarse: un token por cada dos bytes enviados y la salida completa.
				$input  += (int) ceil( $size / 2 );
				$output += $max_tokens;
				++$billable;
			}
			// Informa el primer fallo: un reintento que falla distinto no cambia la causa que vio la persona operadora.
			$first ??= $kind;
			if ( ! $step['retry'] || $billable >= 2 ) {
				break;
			}
		}
		throw new RuntimeException( $codes[ $first ?? $kind ] ?? $codes['unavailable'] );
	}

	/**
	 * Un solo intento: clasifica el resultado del transporte, valida el sobre y el contenido.
	 *
	 * @param Closure             $post Transporte.
	 * @param string              $url Destino.
	 * @param array<string,mixed> $options Argumentos.
	 * @param int                 $max_tokens Tope de salida.
	 * @param float               $timeout Segundos máximos.
	 * @param Closure             $accept Validador del contenido.
	 * @return array{kind:string,billing:string,retry:bool,value:mixed,usage:array{prompt_tokens:int,completion_tokens:int}|null}
	 */
	private static function attempt( Closure $post, string $url, array $options, int $max_tokens, float $timeout, Closure $accept ): array {
		$fail    = static fn( string $kind, string $billing, bool $retry, ?array $usage = null ): array => array(
			'kind'    => $kind,
			'billing' => $billing,
			'retry'   => $retry,
			'value'   => null,
			'usage'   => $usage,
		);
		$started = hrtime( true );
		try {
			$response = $post( $url, $options );
		} catch ( Throwable $failure ) {
			return $fail( 'unavailable', 'unknown', true );
		}
		if ( ! is_array( $response ) ) {
			// Un WP_Error (red, DNS, curl 28) o cualquier otra forma: pudo salir la solicitud, el costo es incierto.
			return $fail( 'unavailable', 'unknown', true );
		}
		if ( ( hrtime( true ) - $started ) / 1000000000 > $timeout ) {
			return $fail( 'timeout', 'unknown', false );
		}
		$code = $response['response']['code'] ?? null;
		if ( 401 === $code || 403 === $code ) {
			return $fail( 'auth', 'none', false );
		}
		if ( 429 === $code ) {
			return $fail( 'busy', 'none', true );
		}
		if ( 408 === $code || 504 === $code ) {
			return $fail( 'timeout', 'unknown', true );
		}
		if ( is_int( $code ) && $code >= 500 && $code <= 599 ) {
			// Un error del servidor no garantiza que la inferencia haya sido gratuita.
			return $fail( 'unavailable', 'unknown', true );
		}
		if ( 200 !== $code ) {
			return $fail( 'unavailable', 'none', false );
		}
		$body = $response['body'] ?? null;
		if ( ! is_string( $body ) || '' === trim( $body ) || strlen( $body ) >= self::BODY_LIMIT ) {
			return $fail( 'invalid', 'unknown', true );
		}
		try {
			$data = json_decode( $body, true, 16, JSON_THROW_ON_ERROR );
		} catch ( Throwable $failure ) {
			return $fail( 'invalid', 'unknown', true );
		}
		$usage  = null;
		$input  = is_array( $data ) ? ( $data['usage']['prompt_tokens'] ?? null ) : null;
		$output = is_array( $data ) ? ( $data['usage']['completion_tokens'] ?? null ) : null;
		if ( is_int( $input ) && $input >= 0 && $input <= 1000000 && is_int( $output ) && $output >= 0 && $output <= $max_tokens ) {
			$usage = array(
				'prompt_tokens'     => $input,
				'completion_tokens' => $output,
			);
		}
		$billing = null === $usage ? 'unknown' : 'known';
		if ( ! is_array( $data ) || ! is_array( $data['choices'] ?? null ) || array( 0 ) !== array_keys( $data['choices'] ) ) {
			return $fail( 'invalid', $billing, true, $usage );
		}
		$choice  = $data['choices'][0];
		$content = is_array( $choice ) ? ( $choice['message']['content'] ?? null ) : null;
		if ( ! is_array( $choice ) || 'stop' !== ( $choice['finish_reason'] ?? null ) || ! is_string( $content ) ) {
			// Salida cortada o filtrada: repetirla repite el costo y el resultado.
			return $fail( 'invalid', $billing, false, $usage );
		}
		try {
			$value = $accept( $content );
		} catch ( Throwable $failure ) {
			return $fail( 'invalid', $billing, true, $usage );
		}
		return array(
			'kind'    => 'ok',
			'billing' => $billing,
			'retry'   => false,
			'value'   => $value,
			'usage'   => $usage,
		);
	}
}
