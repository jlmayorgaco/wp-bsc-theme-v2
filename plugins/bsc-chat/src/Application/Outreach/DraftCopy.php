<?php
/**
 * Redacción asistida del texto de una campaña, con aprobación humana.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Outreach\Campaign;
use Closure;
use InvalidArgumentException;
use Throwable;

/**
 * El modelo (o una persona) propone un texto con marcadores `[[variable]]`; el servidor lo valida, una persona lo aprueba y
 * solo entonces puede registrarse como plantilla ({@see SubmitTemplate}). Nada generado se envía sin esa aprobación.
 *
 *  - **El modelo solo escribe el texto.** Devuelve `{"body":…,"variables":[…]}` (dos claves, nada más). Cualquier otra forma se
 *    descarta y no hay borrador (`unavailable`); la persona puede escribirlo a mano con {@see self::manual()}, que pasa por las
 *    mismas reglas.
 *  - **Los datos los pone el servidor.** El texto solo lleva marcadores de un conjunto cerrado ({@see self::VARIABLES}). Al
 *    enviar, {@see self::render()} los rellena con datos verificados que entrega el servidor; un valor ausente o con forma
 *    inesperada impide el envío a esa persona, nunca se improvisa.
 *  - **Sin afirmaciones de salud ni urgencia falsa.** Léxico rechazado, sin cifras escritas a mano (importes, porcentajes,
 *    fechas), y sin hablar de descuentos si el borrador no declara el cupón. Una fecha límite solo sale con `[[expires]]`.
 *  - **Aprobación sellada.** {@see self::approve()} firma (HMAC) el contenido con quien aprueba. Si el texto cambia después, el
 *    sello deja de ser válido ({@see self::verified()}). El sello no sustituye la capacidad de quien llama a `approve`: la ruta
 *    que lo invoque debe exigir una persona autenticada del equipo.
 *
 * No guarda nada: los borradores son arreglos que el llamador persiste. No llama a Meta ni a ningún proveedor; el modelo es un
 * `Closure( string $prompt, string $input ): string` inyectado.
 */
final class DraftCopy {
	public const PENDING  = 'pending_approval';
	public const APPROVED = 'approved';
	public const REJECTED = 'rejected';

	/** Objetivos admitidos. */
	public const GOALS = array( 'repurchase', 'winback', 'points_expiry', 'restock', 'seasonal' );

	/** Largo máximo del texto con marcadores; deja margen para los valores (Campaign::MAX_BODY). */
	public const MAX_BODY = 600;

	/** Bytes máximos de la salida del modelo. */
	public const MAX_MODEL_BYTES = 2048;

	/**
	 * Variables permitidas: ejemplo para Meta, largo máximo y forma del valor verificado.
	 *
	 * @var array<string,array{example:string,max:int,pattern:string}>
	 */
	public const VARIABLES = array(
		'name'           => array(
			'example' => 'María',
			'max'     => 30,
			'pattern' => '/^\p{L}[\p{L}\' -]*$/uD',
		),
		'product'        => array(
			'example' => 'Sérum hidratante',
			'max'     => 60,
			'pattern' => '/^[\p{L}\p{N}][\p{L}\p{N} .,\'\/&+-]*$/uD',
		),
		'recommendation' => array(
			'example' => 'Crema de noche',
			'max'     => 60,
			'pattern' => '/^[\p{L}\p{N}][\p{L}\p{N} .,\'\/&+-]*$/uD',
		),
		'code'           => array(
			'example' => 'BSC-0123456789AB',
			'max'     => 16,
			'pattern' => '/^BSC-[0-9A-F]{12}$/iD',
		),
		'expires'        => array(
			'example' => '31 de enero',
			'max'     => 30,
			'pattern' => '/^[\p{L}\p{N}][\p{L}\p{N} ,.\/-]*$/uD',
		),
		'url'            => array(
			'example' => 'https://example.test/p/1',
			'max'     => 150,
			'pattern' => '#^https://[A-Za-z0-9.-]+(?::\d+)?(?:/[A-Za-z0-9._~%!$&()*+,;=:@/-]*)?(?:\?[A-Za-z0-9._~%!$&()*+,;=:@/?-]*)?$#D',
		),
	);

	/**
	 * Expresiones rechazadas, sobre el texto en minúsculas y sin tildes.
	 *
	 * @var array<string,string>
	 */
	private const BANNED = array(
		'health'  => '/\b(cur(?:a|as|an|ar|e|es|ativ\w*)|san(?:a|as|an|ar|e|es)|trat(?:a|as|an|ar|e|es|amiento\w*)|terapi\w*|medicin\w*|medicament\w*|enfermedad\w*|dermatolog\w*|dermatitis|clinic\w*|acne\w*|rosacea|eczema|psoriasis|alergi\w*|infeccion\w*|elimin\w*|erradic\w*|desaparec\w*|previen\w*|prevenir|prevenc\w*|garantiz\w*|garantia\w*|sin efectos|milagro\w*|rejuvenec\w*|resultados? (?:comprobad\w*|asegurad\w*|inmediat\w*)|aclar\w*|quita manchas)\b/u',
		'urgency' => '/\b(ultim[oa]s? (?:unidades|horas|dias|oportunidad|cupos|llamada)|solo hoy|solo por hoy|hoy termina|se agota\w*|se acaba\w*|agotandose|corre\b|apurate|apresurate|date prisa|no te lo pierdas|no dejes pasar|ahora o nunca|urgente|ya casi|por tiempo limitado|oferta limitada|cuenta regresiva|queda poco|quedan pocas|pocas unidades|antes de que se)\b/u',
		'contact' => '/(https?:|www\.|@|\.com\b|\.co\b|wa\.me|tel[:.])/u',
		'offer'   => '/\b(descuento\w*|gratis|gratuit\w*|rebaja\w*|promocion\w*|2x1|regalo\w*|ofert\w*|cashback|reembolso\w*)\b/u',
	);

	/**
	 * Modelo opcional: `fn( string $prompt, string $input ): string`.
	 *
	 * @var Closure|null
	 */
	private ?Closure $model;

	/**
	 * Inyecta el prompt, el modelo y el secreto de los sellos.
	 *
	 * @param string        $prompt Contenido de `prompts/campaign-copy.md`.
	 * @param callable|null $model `fn( string $prompt, string $input ): string`; null desactiva la redacción asistida.
	 * @param string        $secret Secreto del servidor para sellar aprobaciones (al menos 32 bytes).
	 * @throws InvalidArgumentException Si el secreto o el prompt no sirven.
	 */
	public function __construct( private readonly string $prompt, ?callable $model, #[\SensitiveParameter] private readonly string $secret ) {
		if ( strlen( $secret ) < 32 || '' === trim( $prompt ) ) {
			throw new InvalidArgumentException( 'invalid_draft_config' );
		}
		$this->model = null === $model ? null : Closure::fromCallable( $model );
	}

	/**
	 * Pide un borrador al modelo. Queda pendiente de aprobación; nunca aprobado.
	 *
	 * @param array{goal:string,variables:list<string>} $request Objetivo y variables que el servidor podrá rellenar.
	 * @param int                                       $now Instante UTC.
	 * @return array{status:string,reason:string,draft:array<string,mixed>|null}
	 */
	public function propose( array $request, int $now ): array {
		$request = $this->request( $request );
		if ( null === $request ) {
			return $this->outcome( 'rejected', 'invalid_request' );
		}
		if ( null === $this->model ) {
			return $this->outcome( 'unavailable', 'model_unavailable' );
		}
		try {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Sin WordPress en las pruebas.
			$raw = ( $this->model )( $this->prompt, (string) json_encode( $request, JSON_UNESCAPED_UNICODE ) );
		} catch ( Throwable ) {
			return $this->outcome( 'unavailable', 'model_unavailable' ); // Sin presupuesto, sin red o error: no hay borrador.
		}
		$parsed = $this->parse_model( $raw );
		if ( null === $parsed ) {
			return $this->outcome( 'unavailable', 'model_invalid' );
		}
		return $this->build( $request, $parsed['body'], $parsed['variables'], 'assistant', $now );
	}

	/**
	 * Registra un texto escrito por una persona, con las mismas reglas.
	 *
	 * @param array{goal:string,variables:list<string>} $request Objetivo y variables permitidas.
	 * @param string                                    $body Texto con marcadores `[[variable]]`.
	 * @param int                                       $now Instante UTC.
	 * @return array{status:string,reason:string,draft:array<string,mixed>|null}
	 */
	public function manual( array $request, string $body, int $now ): array {
		$request = $this->request( $request );
		if ( null === $request ) {
			return $this->outcome( 'rejected', 'invalid_request' );
		}
		return $this->build( $request, $body, self::used( $body ), 'manual', $now );
	}

	/**
	 * Aprueba un borrador pendiente. Solo una persona del equipo (identificador positivo) y solo si el texto sigue siendo válido.
	 *
	 * @param array<string,mixed> $draft Borrador.
	 * @param int                 $approver Persona del equipo que aprueba.
	 * @param int                 $now Instante UTC.
	 * @return array<string,mixed> Borrador aprobado y sellado.
	 * @throws OperationRejected `invalid_request`, `conflict` (no está pendiente) o `draft_invalid`.
	 */
	public function approve( array $draft, int $approver, int $now ): array {
		if ( $approver < 1 || $now < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$draft = $this->shape( $draft );
		if ( null === $draft || self::PENDING !== $draft['status'] || ! $this->intact( $draft ) ) {
			throw new OperationRejected( null !== $draft && self::PENDING !== $draft['status'] ? 'conflict' : 'draft_invalid' );
		}
		if ( null !== $this->violation( $draft['body'], $draft['variables'] ) ) {
			throw new OperationRejected( 'draft_invalid' );
		}
		$draft['status']      = self::APPROVED;
		$draft['approved_by'] = $approver;
		$draft['approved_at'] = $now;
		$draft['seal']        = $this->seal( $draft );
		return $draft;
	}

	/**
	 * Descarta un borrador pendiente.
	 *
	 * @param array<string,mixed> $draft Borrador.
	 * @param int                 $approver Persona del equipo.
	 * @param int                 $now Instante UTC.
	 * @return array<string,mixed> Borrador rechazado.
	 * @throws OperationRejected `invalid_request`, `conflict` o `draft_invalid`.
	 */
	public function reject( array $draft, int $approver, int $now ): array {
		if ( $approver < 1 || $now < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$draft = $this->shape( $draft );
		if ( null === $draft || self::PENDING !== $draft['status'] || ! $this->intact( $draft ) ) {
			throw new OperationRejected( null !== $draft && self::PENDING !== $draft['status'] ? 'conflict' : 'draft_invalid' );
		}
		$draft['status']      = self::REJECTED;
		$draft['approved_by'] = null;
		$draft['approved_at'] = null;
		$draft['seal']        = null;
		return $draft;
	}

	/**
	 * Si el borrador está aprobado y no cambió desde que una persona lo aprobó.
	 *
	 * @param array<string,mixed> $draft Borrador.
	 */
	public function verified( array $draft ): bool {
		$draft = $this->shape( $draft );
		return null !== $draft && self::APPROVED === $draft['status'] && is_int( $draft['approved_by'] ) && $draft['approved_by'] > 0
			&& is_string( $draft['seal'] ) && hash_equals( $this->seal( $draft ), $draft['seal'] )
			&& null === $this->violation( $draft['body'], $draft['variables'] );
	}

	/**
	 * Texto final para una persona, con datos verificados del servidor. Solo de un borrador aprobado y sin cambios.
	 *
	 * @param array<string,mixed> $draft Borrador aprobado.
	 * @param callable            $resolve `fn( string $variable ): ?string` con el dato verificado, o null si no se tiene.
	 * @return array{text:string|null,error:string|null} `error`: `not_approved`, `missing:<variable>`, `invalid:<variable>` o `too_long`.
	 */
	public function render( array $draft, callable $resolve ): array {
		if ( ! $this->verified( $draft ) ) {
			return array(
				'text'  => null,
				'error' => 'not_approved',
			);
		}
		$values = array();
		foreach ( $draft['variables'] as $variable ) {
			try {
				$value = $resolve( $variable );
			} catch ( Throwable ) {
				$value = null;
			}
			if ( null === $value || ! is_string( $value ) || '' === $value ) {
				return array(
					'text'  => null,
					'error' => 'missing:' . $variable,
				);
			}
			if ( ! self::valid_value( $variable, $value ) ) {
				return array(
					'text'  => null,
					'error' => 'invalid:' . $variable,
				);
			}
			$values[ '[[' . $variable . ']]' ] = $value;
		}
		$text = strtr( $draft['body'], $values );
		if ( mb_strlen( $text ) > Campaign::MAX_BODY || str_contains( $text, '[[' ) ) {
			return array(
				'text'  => null,
				'error' => 'too_long',
			);
		}
		return array(
			'text'  => $text,
			'error' => null,
		);
	}

	/**
	 * Texto con parámetros posicionales de Meta (`{{1}}`…) y un ejemplo por parámetro. Solo de un borrador aprobado.
	 *
	 * @param array<string,mixed> $draft Borrador aprobado.
	 * @return array{text:string,examples:list<string>}|null Null si el borrador no está aprobado y sin cambios.
	 */
	public function meta_text( array $draft ): ?array {
		if ( ! $this->verified( $draft ) ) {
			return null;
		}
		$text     = $draft['body'];
		$examples = array();
		foreach ( $draft['variables'] as $index => $variable ) {
			$text       = str_replace( '[[' . $variable . ']]', '{{' . ( $index + 1 ) . '}}', $text );
			$examples[] = self::VARIABLES[ $variable ]['example'];
		}
		return array(
			'text'     => $text,
			'examples' => $examples,
		);
	}

	/**
	 * Si un valor tiene la forma permitida para su variable.
	 *
	 * @param string $variable Nombre de la variable.
	 * @param string $value Valor verificado por el servidor.
	 */
	public static function valid_value( string $variable, string $value ): bool {
		$spec = self::VARIABLES[ $variable ] ?? null;
		if ( null === $spec || mb_strlen( $value ) > $spec['max'] || 1 !== preg_match( $spec['pattern'], $value ) ) {
			return false;
		}
		return 'url' !== $variable || ( false !== filter_var( $value, FILTER_VALIDATE_URL ) && ! str_contains( $value, '@' ) );
	}

	/**
	 * Motivo por el que un texto no puede ser plantilla, o null si cumple.
	 *
	 * @param string   $body Texto con marcadores.
	 * @param string[] $variables Variables declaradas.
	 */
	public function violation( string $body, array $variables ): ?string {
		if ( '' === trim( $body ) || mb_strlen( $body ) > self::MAX_BODY || 1 !== preg_match( '//u', $body )
			|| 1 === preg_match( '/[\x00-\x09\x0B-\x1F\x7F]|\n{3,}/', $body ) || 1 === preg_match( '/[{}]/', $body ) ) {
			return 'body_form';
		}
		$used = self::used( $body );
		if ( count( $used ) !== substr_count( $body, '[[' ) || count( $used ) !== substr_count( $body, ']]' ) ) {
			return 'placeholder_form';
		}
		if ( array_values( array_unique( $used ) ) !== $used ) {
			return 'placeholder_repeated';
		}
		foreach ( $used as $name ) {
			if ( ! isset( self::VARIABLES[ $name ] ) ) {
				return 'placeholder_unknown';
			}
		}
		if ( $used !== $variables ) {
			return 'variables_mismatch';
		}
		if ( 1 === preg_match( '/^\s*\[\[|\]\]\s*$|\]\]\s*\[\[/u', $body ) ) {
			return 'placeholder_position';
		}
		if ( 1 !== preg_match( '/(?<![\p{L}\p{N}])BAJA(?![\p{L}\p{N}])/iu', $body ) ) {
			return 'opt_out_missing';
		}
		$plain = self::fold( (string) preg_replace( '/\[\[[a-z_]+\]\]/', ' ', $body ) );
		if ( 1 === preg_match( '/[0-9$%]/', $plain ) ) {
			return 'literal_figure';
		}
		foreach ( self::BANNED as $kind => $pattern ) {
			if ( 1 !== preg_match( $pattern, $plain ) ) {
				continue;
			}
			// Hablar de beneficios exige que el borrador declare el cupón; si no, no hay oferta que respalde el dicho.
			if ( 'offer' === $kind && in_array( 'code', $used, true ) ) {
				continue;
			}
			return 'banned_' . $kind;
		}
		return null;
	}

	/**
	 * Valida el encargo.
	 *
	 * @param array<string,mixed> $request Encargo recibido.
	 * @return array{goal:string,variables:list<string>}|null
	 */
	private function request( array $request ): ?array {
		$goal      = $request['goal'] ?? null;
		$variables = $request['variables'] ?? null;
		if ( ! is_string( $goal ) || ! in_array( $goal, self::GOALS, true ) || ! is_array( $variables ) || ! array_is_list( $variables ) || array() === $variables ) {
			return null;
		}
		foreach ( $variables as $variable ) {
			if ( ! is_string( $variable ) || ! isset( self::VARIABLES[ $variable ] ) ) {
				return null;
			}
		}
		if ( count( array_unique( $variables ) ) !== count( $variables ) ) {
			return null;
		}
		return array(
			'goal'      => $goal,
			'variables' => $variables,
		);
	}

	/**
	 * Lee la salida del modelo con una sola forma permitida.
	 *
	 * @param mixed $raw Lo que devolvió el modelo.
	 * @return array{body:string,variables:list<string>}|null
	 */
	private function parse_model( mixed $raw ): ?array {
		if ( ! is_string( $raw ) || strlen( $raw ) > self::MAX_MODEL_BYTES ) {
			return null;
		}
		$data = json_decode( $raw, true, 4 );
		if ( ! is_array( $data ) || 2 !== count( $data ) || ! isset( $data['body'], $data['variables'] ) || ! is_string( $data['body'] )
			|| ! is_array( $data['variables'] ) || ! array_is_list( $data['variables'] ) ) {
			return null;
		}
		foreach ( $data['variables'] as $variable ) {
			if ( ! is_string( $variable ) ) {
				return null;
			}
		}
		return array(
			'body'      => $data['body'],
			'variables' => $data['variables'],
		);
	}

	/**
	 * Construye el borrador pendiente si el texto cumple.
	 *
	 * @param array{goal:string,variables:list<string>} $request Encargo.
	 * @param string                                    $body Texto.
	 * @param string[]                                  $declared Variables declaradas.
	 * @param string                                    $source `assistant` o `manual`.
	 * @param int                                       $now Instante UTC.
	 * @return array{status:string,reason:string,draft:array<string,mixed>|null}
	 */
	private function build( array $request, string $body, array $declared, string $source, int $now ): array {
		$body = trim( $body );
		// Solo se admiten las variables que el servidor dijo que sabe rellenar para este encargo.
		foreach ( self::used( $body ) as $name ) {
			if ( ! in_array( $name, $request['variables'], true ) ) {
				return $this->outcome( 'rejected', 'variable_not_allowed' );
			}
		}
		$reason = $this->violation( $body, $declared );
		if ( null !== $reason ) {
			return $this->outcome( 'rejected', $reason );
		}
		$draft = array(
			'id'          => 'dc_' . substr( hash( 'sha256', $request['goal'] . "\n" . $body ), 0, 16 ),
			'goal'        => $request['goal'],
			'body'        => $body,
			'variables'   => $declared,
			'source'      => $source,
			'status'      => self::PENDING,
			'created_at'  => $now,
			'approved_by' => null,
			'approved_at' => null,
			'seal'        => null,
		);
		return array(
			'status' => self::PENDING,
			'reason' => 'ok',
			'draft'  => $draft,
		);
	}

	/**
	 * Marcadores usados, en orden de aparición.
	 *
	 * @param string $body Texto.
	 * @return list<string>
	 */
	private static function used( string $body ): array {
		preg_match_all( '/\[\[([a-z_]+)\]\]/', $body, $found );
		return $found[1];
	}

	/**
	 * Minúsculas sin tildes, para comparar con el léxico.
	 *
	 * @param string $text Texto.
	 */
	private static function fold( string $text ): string {
		return strtr(
			mb_strtolower( $text, 'UTF-8' ),
			array(
				'á' => 'a',
				'é' => 'e',
				'í' => 'i',
				'ó' => 'o',
				'ú' => 'u',
				'ü' => 'u',
				'ñ' => 'n',
			)
		);
	}

	/**
	 * Firma el contenido aprobado.
	 *
	 * @param array<string,mixed> $draft Borrador.
	 */
	private function seal( array $draft ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Sin WordPress en las pruebas.
		$payload = (string) json_encode(
			array( $draft['id'], $draft['goal'], $draft['body'], $draft['variables'], $draft['approved_by'], $draft['approved_at'] ),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		);
		return hash_hmac( 'sha256', $payload, $this->secret );
	}

	/**
	 * Si el identificador corresponde al contenido (no se cambió el texto de un pendiente).
	 *
	 * @param array<string,mixed> $draft Borrador con forma válida.
	 */
	private function intact( array $draft ): bool {
		return hash_equals( 'dc_' . substr( hash( 'sha256', $draft['goal'] . "\n" . $draft['body'] ), 0, 16 ), $draft['id'] );
	}

	/**
	 * Comprueba la forma de un borrador recibido.
	 *
	 * @param array<string,mixed> $draft Borrador.
	 * @return array<string,mixed>|null
	 */
	private function shape( array $draft ): ?array {
		$keys = array( 'id', 'goal', 'body', 'variables', 'source', 'status', 'created_at', 'approved_by', 'approved_at', 'seal' );
		$have = array_keys( $draft );
		sort( $have );
		$want = $keys;
		sort( $want );
		if ( $have !== $want || ! is_string( $draft['id'] ) || ! is_string( $draft['goal'] ) || ! in_array( $draft['goal'], self::GOALS, true )
			|| ! is_string( $draft['body'] ) || ! is_array( $draft['variables'] ) || ! array_is_list( $draft['variables'] )
			|| ! in_array( $draft['status'], array( self::PENDING, self::APPROVED, self::REJECTED ), true )
			|| ! in_array( $draft['source'], array( 'assistant', 'manual' ), true ) || ! is_int( $draft['created_at'] ) ) {
			return null;
		}
		foreach ( $draft['variables'] as $variable ) {
			if ( ! is_string( $variable ) ) {
				return null;
			}
		}
		return $draft;
	}

	/**
	 * Resultado sin borrador.
	 *
	 * @param string $status Estado.
	 * @param string $reason Motivo.
	 * @return array{status:string,reason:string,draft:null}
	 */
	private function outcome( string $status, string $reason ): array {
		return array(
			'status' => $status,
			'reason' => $reason,
			'draft'  => null,
		);
	}
}
