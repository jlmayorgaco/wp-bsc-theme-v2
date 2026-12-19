<?php
/**
 * Adaptador HTTP del redactor de respuestas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\ReplyWriter;
use Closure;
use InvalidArgumentException;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Pide un paso al modelo con un transporte compatible con `wp_remote_post`.
 *
 * El proveedor es configurable (punto de entrada HTTPS, modelo y tiempo). Un éxito HTTP no basta: el contenido
 * debe ser un JSON con exactamente una forma válida. Las excepciones llevan un código estable y nunca el cuerpo ni
 * el texto de la clienta.
 */
final class ModelReplyWriter implements ReplyWriter {
	private const BODY_LIMIT = 32768;

	/** Largo máximo del texto devuelto por el modelo. */
	private const MAX_TEXT = 700;

	/** Largo máximo del nombre de una herramienta pedida. */
	private const MAX_TOOL = 32;

	/**
	 * Último consumo confirmado.
	 *
	 * @var array{prompt_tokens:int,completion_tokens:int}|null
	 */
	private ?array $usage = null;

	/**
	 * Recibe el secreto, el prompt compilado, el proveedor y el transporte.
	 *
	 * @param string  $key Clave del servidor.
	 * @param string  $prompt Prompt compilado de `prompts/reply.md`.
	 * @param Closure $post Transporte HTTP inyectado.
	 * @param string  $url Punto de entrada HTTPS de `chat/completions`.
	 * @param string  $model Modelo configurado.
	 * @param float   $timeout Segundos máximos por llamada.
	 * @throws InvalidArgumentException Si el punto de entrada no es HTTPS limpio o el tiempo es inválido.
	 */
	public function __construct(
		#[SensitiveParameter] private readonly string $key,
		private readonly string $prompt,
		private readonly Closure $post,
		private readonly string $url = 'https://api.deepseek.com/chat/completions',
		private readonly string $model = 'deepseek-flash',
		private readonly float $timeout = 10.0
	) {
		if ( ! str_starts_with( $url, 'https://' ) || false === filter_var( $url, FILTER_VALIDATE_URL )
			|| 1 === preg_match( '~^https://[^/?#]*@|[\\\\\s?#]~', $url ) || $timeout <= 0 || $timeout > 30 || 1 !== preg_match( '/^[\w.:-]{1,64}$/D', $model ) ) {
			throw new InvalidArgumentException( 'invalid_writer_config' );
		}
	}

	/**
	 * Consumo de la última llamada, o nulo si el proveedor no lo informó de forma válida.
	 *
	 * @return array{prompt_tokens:int,completion_tokens:int}|null
	 */
	public function usage(): ?array {
		return $this->usage;
	}

	/**
	 * Envía la conversación, las observaciones y la guía, y valida todo lo que vuelve.
	 *
	 * @param SafeContext                                                                   $context Conversación minimizada.
	 * @param list<array{tool:string,args:array<string,string>,result:array<string,mixed>}> $observations Resultados de herramientas.
	 * @param string                                                                        $guidance Guía de estilo saneada.
	 * @return array{kind:string,tool?:string,args?:array<string,string>,text?:string}
	 * @throws RuntimeException Con un código estable.
	 */
	public function write( #[SensitiveParameter] SafeContext $context, array $observations, string $guidance = '' ): array {
		$this->usage = null;
		$prompt      = trim( $this->prompt );
		if ( '' === $this->key || 1 === preg_match( '/[\x00-\x20\x7f]/', $this->key ) || '' === $prompt || strlen( $prompt ) >= 16384 || false === stripos( $prompt, 'json' ) ) {
			throw new RuntimeException( 'writer_unavailable' );
		}
		try {
			$payload = array(
				'model'           => $this->model,
				'thinking'        => array( 'type' => 'disabled' ),
				'stream'          => false,
				'max_tokens'      => 400,
				'response_format' => array( 'type' => 'json_object' ),
				'messages'        => array(
					array(
						'role'    => 'system',
						'content' => $prompt,
					),
					array(
						'role'    => 'user',
						// Todo lo variable viaja como datos JSON, nunca mezclado con las reglas.
						'content' => wp_json_encode(
							array(
								'conversation' => $context->text,
								'style'        => $guidance,
								'observations' => $observations,
							),
							JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
						),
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
				'body'                => wp_json_encode( $payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ),
			);
		} catch ( Throwable $error ) {
			throw new RuntimeException( 'writer_unavailable' );
		}
		$started  = hrtime( true );
		$response = ( $this->post )( $this->url, $options );
		if ( hrtime( true ) - $started > (int) ( $this->timeout * 1000000000 ) ) {
			throw new RuntimeException( 'writer_timeout' );
		}
		if ( ! is_array( $response ) ) {
			throw new RuntimeException( 'writer_unavailable' );
		}
		$code = $response['response']['code'] ?? null;
		if ( 401 === $code || 403 === $code ) {
			throw new RuntimeException( 'writer_auth' );
		}
		if ( 429 === $code ) {
			throw new RuntimeException( 'writer_busy' );
		}
		if ( 200 !== $code ) {
			throw new RuntimeException( 'writer_unavailable' );
		}
		$step = $this->parse( $response['body'] ?? null );
		$data = json_decode( (string) $response['body'], true );
		$in   = $data['usage']['prompt_tokens'] ?? null;
		$out  = $data['usage']['completion_tokens'] ?? null;
		if ( is_int( $in ) && $in >= 0 && $in <= 1000000 && is_int( $out ) && $out >= 0 && $out <= $payload['max_tokens'] ) {
			$this->usage = array(
				'prompt_tokens'     => $in,
				'completion_tokens' => $out,
			);
		}
		return $step;
	}

	/**
	 * Valida el sobre del proveedor y la forma del paso.
	 *
	 * @param mixed $body Cuerpo de la respuesta HTTP.
	 * @return array{kind:string,tool?:string,args?:array<string,string>,text?:string}
	 * @throws RuntimeException `writer_invalid` ante cualquier forma inesperada.
	 */
	private function parse( mixed $body ): array {
		try {
			if ( ! is_string( $body ) || '' === trim( $body ) || strlen( $body ) >= self::BODY_LIMIT ) {
				throw new RuntimeException( 'writer_invalid' );
			}
			$data = json_decode( $body, true, 16, JSON_THROW_ON_ERROR );
			if ( ! is_array( $data['choices'] ?? null ) || array( 0 ) !== array_keys( $data['choices'] ) ) {
				throw new RuntimeException( 'writer_invalid' );
			}
			$choice  = $data['choices'][0];
			$content = $choice['message']['content'] ?? null;
			if ( 'stop' !== ( $choice['finish_reason'] ?? null ) || ! is_string( $content ) ) {
				throw new RuntimeException( 'writer_invalid' );
			}
			$step = json_decode( $content, true, 8, JSON_THROW_ON_ERROR );
			if ( ! is_array( $step ) || 1 !== count( array_intersect( array( 'tool', 'reply' ), array_keys( $step ) ) ) ) {
				throw new RuntimeException( 'writer_invalid' );
			}
			if ( isset( $step['reply'] ) ) {
				$text = $step['reply'];
				if ( array( 'reply' ) !== array_keys( $step ) || ! is_string( $text ) || '' === trim( $text ) || mb_strlen( $text, 'UTF-8' ) > self::MAX_TEXT ) {
					throw new RuntimeException( 'writer_invalid' );
				}
				return array(
					'kind' => 'reply',
					'text' => trim( $text ),
				);
			}
			$tool = $step['tool'] ?? null;
			$args = $step['args'] ?? array();
			if ( ! is_string( $tool ) || 1 !== preg_match( '/^[a-z_]{1,' . self::MAX_TOOL . '}$/D', $tool ) || ! is_array( $args ) || count( $args ) > 4 || array() !== array_diff( array_keys( $step ), array( 'tool', 'args' ) ) ) {
				throw new RuntimeException( 'writer_invalid' );
			}
			foreach ( $args as $name => $value ) {
				if ( ! is_string( $name ) || ! is_string( $value ) ) {
					throw new RuntimeException( 'writer_invalid' );
				}
			}
			return array(
				'kind' => 'tool',
				'tool' => $tool,
				'args' => $args,
			);
		} catch ( Throwable $failure ) {
			// No conservar el cuerpo del proveedor, que puede contener texto de la clienta.
			throw new RuntimeException( 'writer_invalid' );
		}
	}
}
