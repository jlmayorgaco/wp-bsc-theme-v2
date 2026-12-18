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
use BSC\Chat\Ports\IntentClassifier;
use Closure;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** Clasifica mediante un transporte compatible con wp_remote_post. */
final class DeepSeekClassifier implements IntentClassifier {
	private const URL        = 'https://api.deepseek.com/chat/completions';
	private const BODY_LIMIT = 32768;

	/**
	 * Último consumo confirmado, sin texto ni datos del cliente.
	 *
	 * @var array{prompt_tokens:int,completion_tokens:int}|null
	 */
	private ?array $usage = null;

	/**
	 * Expone el consumo únicamente para la llamada que acaba de terminar.
	 *
	 * @return array{prompt_tokens:int,completion_tokens:int}|null
	 */
	public function usage(): ?array {
		return $this->usage;
	}

	/**
	 * Recibe el secreto del servidor, la instrucción compilada y el cliente HTTP.
	 *
	 * @param string  $key Clave del servidor.
	 * @param string  $prompt Prompt compilado administrado por el servidor.
	 * @param Closure $post Transporte HTTP inyectado.
	 */
	public function __construct(
		#[SensitiveParameter] private readonly string $key,
		#[SensitiveParameter] private readonly string $prompt,
		private readonly Closure $post
	) {}

	/**
	 * Revalida el contexto antes de enviarlo y valida toda la respuesta.
	 *
	 * @param SafeContext $context Texto autorizado.
	 * @throws RuntimeException Si la clasificación no está disponible.
	 */
	public function classify( #[SensitiveParameter] SafeContext $context ): Intent {
		$this->usage = null;
		try {
			$text   = ( new ContextBuilder() )->build( $context->text )->text;
			$prompt = trim( $this->prompt );
			if ( '' === $this->key || preg_match( '/[\x00-\x20\x7f]/', $this->key ) || '' === $prompt || strlen( $prompt ) >= 16384 || false === stripos( $prompt, 'json' ) ) {
				throw new RuntimeException( 'classifier_unavailable' );
			}
			$payload  = array(
				'model'           => 'deepseek-flash',
				'thinking'        => array( 'type' => 'disabled' ),
				'stream'          => false,
				'max_tokens'      => 96,
				'response_format' => array( 'type' => 'json_object' ),
				'messages'        => array(
					array(
						'role'    => 'system',
						'content' => trim( $prompt ),
					),
					array(
						'role'    => 'user',
						'content' => $text,
					),
				),
			);
			$options  = array(
				'timeout'             => 8,
				'redirection'         => 0,
				'sslverify'           => true,
				'limit_response_size' => self::BODY_LIMIT,
				'headers'             => array(
					'Authorization' => 'Bearer ' . $this->key,
					'Content-Type'  => 'application/json',
				),
				'body'                => wp_json_encode( $payload, JSON_THROW_ON_ERROR ),
			);
			$started  = hrtime( true );
			$response = ( $this->post )( self::URL, $options );
			if ( hrtime( true ) - $started > 8000000000 || ! is_array( $response ) || 200 !== ( $response['response']['code'] ?? null ) ) {
				throw new RuntimeException( 'classifier_unavailable' );
			}
			$body = $response['body'] ?? null;
			if ( ! is_string( $body ) || '' === trim( $body ) || strlen( $body ) >= self::BODY_LIMIT ) {
				throw new RuntimeException( 'classifier_unavailable' );
			}
			$data = json_decode( $body, true, 16, JSON_THROW_ON_ERROR );
			if ( ! is_array( $data['choices'] ?? null ) || array( 0 ) !== array_keys( $data['choices'] ) ) {
				throw new RuntimeException( 'classifier_unavailable' );
			}
			$choice = $data['choices'][0];
			$reply  = $choice['message']['content'] ?? null;
			if ( 'stop' !== ( $choice['finish_reason'] ?? null ) || ! is_string( $reply ) ) {
				throw new RuntimeException( 'classifier_unavailable' );
			}
			$intent = ( new ResponseGuard() )->parse( $reply );
			if ( null === $intent ) {
				throw new RuntimeException( 'classifier_unavailable' );
			}
			$prompt_tokens     = $data['usage']['prompt_tokens'] ?? null;
			$completion_tokens = $data['usage']['completion_tokens'] ?? null;
			if ( is_int( $prompt_tokens ) && $prompt_tokens >= 0 && $prompt_tokens <= 1000000
				&& is_int( $completion_tokens ) && $completion_tokens >= 0 && $completion_tokens <= $payload['max_tokens'] ) {
				$this->usage = array(
					'prompt_tokens'     => $prompt_tokens,
					'completion_tokens' => $completion_tokens,
				);
			}
			return $intent;
		} catch ( Throwable $failure ) {
			// No conservar excepciones del transporte, que pueden contener datos privados.
			throw new RuntimeException( 'classifier_unavailable' );
		}
	}
}
