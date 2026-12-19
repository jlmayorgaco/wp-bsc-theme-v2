<?php
/**
 * IA23: transcripción de notas de voz con transporte simulado, datos sintéticos y sin red.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Application\Assistant\TranscribeVoice;
use BSC\Chat\Infrastructure\AI\SpeechTranscriber;
use BSC\Chat\Infrastructure\Meta\MediaFetcher;
use BSC\Chat\Ports\AudioClip;
use BSC\Chat\Ports\AudioSource;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\Transcriber;
use BSC\Chat\Ports\Transcription;
use BSC\Chat\Ports\TranscriptionFailure as Fail;
use BSC\Chat\Ports\TranscriptionResult;
use BSC\Chat\Ports\UsageStore;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $name ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) ) {
			$file = dirname( __DIR__, 2 ) . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

/** Doble mínimo de WP_Error con un mensaje que filtraría datos si alguien lo propagara. */
final class WP_Error {
	public function __construct( private string $code = '', private string $message = '' ) {}
	public function get_error_message(): string {
		return $this->message;
	}
}

define( 'ARRAY_A', 'ARRAY_A' );
function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
	return json_encode( $data, $flags, $depth );
}

/** Conexión CLI mínima compatible con wpdb para el UsageStore real. */
final class IA23Connection {
	public string $last_error = '';
	public function __construct( public mysqli $connection, public string $prefix ) {}
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
	}
	public function get_results( string $sql, string $format = ARRAY_A ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}
	public function get_row( string $sql, string $format = ARRAY_A ): ?array {
		return $this->get_results( $sql )[0] ?? null;
	}
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}
class_alias( IA23Connection::class, 'wpdb' );

const IA23_KEY    = 'sk-test-SYNTHETIC-KEY-0001';
const IA23_SIGNED = 'https://lookaside.fbsbx.com/whatsapp_business/attachments/?mid=555&ext=9999&hash=SIGNEDHASH';
const IA23_TEXT   = 'quiero un serum para manchas';
const IA23_AUDIO  = 'OggSSYNTHETIC-AUDIO-BYTES';
const IA23_TOKEN  = 'EAAG-SYNTHETIC-META-TOKEN';

$ia23_log = tempnam( sys_get_temp_dir(), 'ia23' );
ini_set( 'error_log', $ia23_log );
ini_set( 'log_errors', '1' );

function ia23_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'IA23: ' . $message );
	}
}

/** Todo lo que un registro o una respuesta podría mostrar de un valor. */
function ia23_dump( mixed $value ): string {
	return print_r( $value, true ) . var_export( $value, true ) . (string) json_encode( $value );
}

function ia23_clean( mixed $value, string $label, bool $text_allowed = false ): void {
	$dump = ia23_dump( $value );
	foreach ( array( IA23_KEY, IA23_TOKEN, 'SIGNEDHASH', 'SYNTHETIC-AUDIO-BYTES', 'lookaside.fbsbx.com/whatsapp' ) as $secret ) {
		ia23_check( ! str_contains( $dump, $secret ), "{$label}: filtra {$secret}" );
	}
	if ( ! $text_allowed ) {
		ia23_check( ! str_contains( $dump, IA23_TEXT ), "{$label}: filtra el texto" );
	}
}

function ia23_resp( int $code, string $body = '', array $headers = array() ): array {
	return array(
		'response' => array( 'code' => $code ),
		'body'     => $body,
		'headers'  => $headers,
	);
}

function ia23_json( array $data ): string {
	return (string) json_encode( $data );
}

/** Respuesta verbose_json válida. */
function ia23_ok( string $text = IA23_TEXT, float $seconds = 7.5, float $logprob = -0.1 ): string {
	return ia23_json(
		array(
			'text'     => $text,
			'language' => 'spanish',
			'duration' => $seconds,
			'segments' => array( array( 'avg_logprob' => $logprob, 'no_speech_prob' => 0.01 ) ),
		)
	);
}

final class IA23Clock implements Clock {
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( '2026-12-19T15:00:00Z' );
	}
}

/** Almacén secuencial en memoria del contrato de IA05. */
final class IA23Usage implements UsageStore {
	/** @var array<string,array<string,mixed>> */
	public array $rows = array();
	public bool $allow = true;
	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		$key = $thread . ':' . $request;
		if ( ! $this->allow || isset( $this->rows[ $key ] ) || $amount > $daily || $amount > $limit ) {
			return false;
		}
		$this->rows[ $key ] = array( 'amount' => $amount, 'settled' => false );
		return true;
	}
	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		$this->rows[ $thread . ':' . $request ] += array( 'cost' => $cost, 'input' => $input, 'failed' => $failed, 'model' => $model );
		$this->rows[ $thread . ':' . $request ]['settled'] = true;
	}
}

final class IA23Source implements AudioSource {
	public int $calls = 0;
	public AudioClip|Fail $result;
	public function __construct() {
		$this->result = new AudioClip( IA23_AUDIO, 'audio/ogg' );
	}
	public function fetch( string $channel, string $ref ): AudioClip|Fail {
		++$this->calls;
		return $this->result;
	}
}

final class IA23Speech implements Transcriber {
	public int $calls = 0;
	public TranscriptionResult|Throwable $result;
	public function __construct() {
		$this->result = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'es', 7.5, 0.93 ) );
	}
	public function transcribe( AudioClip $clip ): TranscriptionResult {
		++$this->calls;
		if ( $this->result instanceof Throwable ) {
			throw $this->result;
		}
		return $this->result;
	}
}

try {
	$budget = new GuardBudget( 100000, 100000, 1000, 1000, 1000, 3, new DateTimeZone( 'UTC' ) );
	$build  = static function ( IA23Source $source, IA23Speech $speech, IA23Usage $usage, bool $on = true, ?GuardBudget $limits = null ) use ( $budget ): TranscribeVoice {
		return new TranscribeVoice( $source, $speech, $usage, new IA23Clock(), $limits ?? $budget, static fn( string $channel ): bool => $on && 'whatsapp' === $channel, 100, 90, 1048576, 0.5, 'whisper-test', 'ia23' );
	};
	$fresh = static fn(): array => array( new IA23Source(), new IA23Speech(), new IA23Usage() );

	// ---- Caso de uso: camino normal.
	[ $source, $speech, $usage ] = $fresh();
	$out = $build( $source, $speech, $usage )->handle( 't1', 'r1', 'whatsapp', '555' );
	ia23_check( $out->is_text() && IA23_TEXT === $out->transcription?->text, 'camino normal devuelve texto' );
	ia23_check( true === $out->automatic && 'auto_transcript' === $out->marker(), 'marcada como automática' );
	ia23_check( 1 === $source->calls && 1 === $speech->calls && 1 === count( $usage->rows ), 'una descarga, una transcripción, una reserva' );
	$row = $usage->rows['t1:voice:r1'];
	ia23_check( 9000 === $row['amount'] && true === $row['settled'] && 750 === $row['cost'] && false === $row['failed'] && 8 === $row['input'], 'reserva 90 s a 100 y cobro real de 7.5 s = 750, entrada 8 s' );
	ia23_check( 'whisper-test' === $row['model'], 'modelo contabilizado' );
	ia23_clean( $out, 'resultado', true );
	ia23_check( ! str_contains( print_r( $out, true ) . print_r( $out->transcription, true ), IA23_TEXT ), 'un volcado de depuración no muestra el texto' );
	ia23_clean( $usage->rows, 'uso' );

	// ---- Interruptor apagado: sin descarga, sin proveedor, sin reserva.
	[ $source, $speech, $usage ] = $fresh();
	$out = $build( $source, $speech, $usage, false )->handle( 't1', 'r1', 'whatsapp', '555' );
	ia23_check( ! $out->is_text() && Fail::Disabled === $out->failure && 0 === $source->calls && 0 === $speech->calls && array() === $usage->rows, 'interruptor apagado' );
	$out = $build( $source, $speech, $usage )->handle( 't1', 'r1', 'instagram', 'https://x' );
	ia23_check( Fail::Disabled === $out->failure && 0 === $source->calls, 'interruptor por canal' );

	[ $source, $speech, $usage ] = $fresh();
	$throwing                    = new TranscribeVoice( $source, $speech, $usage, new IA23Clock(), $budget, static function (): bool {
		throw new RuntimeException( IA23_KEY );
	}, 100, 90, 1048576, 0.5, 'whisper-test', 'ia23' );
	$out                         = $throwing->handle( 't1', 'thr', 'whatsapp', '555' );
	ia23_check( Fail::Disabled === $out->failure && 0 === $source->calls && array() === $usage->rows, 'un interruptor que lanza se registra como disabled, no como no_budget' );
	ia23_clean( $out, 'interruptor que lanza', false );

	// ---- Sin presupuesto.
	[ $source, $speech, $usage ] = $fresh();
	$usage->allow = false;
	$out          = $build( $source, $speech, $usage )->handle( 't1', 'r1', 'whatsapp', '555' );
	ia23_check( Fail::NoBudget === $out->failure && 0 === $source->calls && 0 === $speech->calls, 'sin presupuesto no descarga ni transcribe' );
	$off = new GuardBudget( 0, 0, 0, 1, 1, 3, new DateTimeZone( 'UTC' ) );
	$out = $build( $source, $speech, new IA23Usage(), true, $off )->handle( 't1', 'r2', 'whatsapp', '555' );
	ia23_check( Fail::NoBudget === $out->failure && 0 === $source->calls, 'presupuesto sin configurar' );
	[ $source, $speech, $usage ] = $fresh();
	$build( $source, $speech, $usage )->handle( 't1', 'dup', 'whatsapp', '555' );
	$out = $build( $source, $speech, $usage )->handle( 't1', 'dup', 'whatsapp', '555' );
	ia23_check( Fail::NoBudget === $out->failure && 1 === $speech->calls, 'el mismo intento no se cobra dos veces' );
	$tight = new GuardBudget( 500, 500, 500, 1, 1, 3, new DateTimeZone( 'UTC' ) );
	$out   = $build( $source, $speech, new IA23Usage(), true, $tight )->handle( 't9', 'x', 'whatsapp', '555' );
	ia23_check( Fail::NoBudget === $out->failure, 'la reserva máxima (90 s) excede el tope' );

	// ---- Duración.
	[ $source, $speech, $usage ] = $fresh();
	$out = $build( $source, $speech, $usage )->handle( 't1', 'long', 'whatsapp', '555', 600.0 );
	ia23_check( Fail::TooLong === $out->failure && 0 === $source->calls && array() === $usage->rows, 'duración declarada excedida: nada se descarga ni se reserva' );
	$speech->result = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'es', 240.0, 0.9 ) );
	$out            = $build( $source, $speech, $usage )->handle( 't1', 'long2', 'whatsapp', '555' );
	ia23_check( Fail::TooLong === $out->failure && null === $out->transcription, 'duración medida por el proveedor excedida: se descarta el texto' );
	ia23_clean( $out, 'audio largo', false );
	ia23_check( true === $usage->rows['t1:voice:long2']['settled'], 'el consumo real se concilia aunque se descarte' );

	// ---- Duración declarada: solo vale si es finita y positiva; la reserva es siempre max_seconds.
	foreach ( array( 'NAN' => NAN, 'negativo' => -100.0, 'cero' => 0.0, 'INF' => INF, 'menor que la real' => 5.0, 'normal' => 7.5 ) as $label => $hint ) {
		[ $source, $speech, $usage ] = $fresh();
		$speech->result              = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'es', 80.0, 0.9, 0.01 ) );
		$out                         = $build( $source, $speech, $usage )->handle( 't1', 'h', 'whatsapp', '555', $hint );
		ia23_check( $out->is_text() && 1 === $source->calls, "duración declarada {$label}: se ignora o se acepta, nunca rompe" );
		ia23_check( 9000 === $usage->rows['t1:voice:h']['amount'] && 8000 === $usage->rows['t1:voice:h']['cost'], "duración declarada {$label}: reserva siempre max_seconds y cobra lo medido" );
	}
	[ $source, $speech, $usage ] = $fresh();
	$out = $build( $source, $speech, $usage )->handle( 't1', 'h2', 'whatsapp', '555', 90.5 );
	ia23_check( Fail::TooLong === $out->failure && 0 === $source->calls, 'duración declarada finita sobre el máximo' );

	// ---- Fallos de la descarga.
	foreach ( array( Fail::BadFormat, Fail::BadHost, Fail::Redirect, Fail::TooLarge, Fail::FetchFailed, Fail::Timeout, Fail::Unauthorized, Fail::RateLimited ) as $failure ) {
		[ $source, $speech, $usage ] = $fresh();
		$source->result              = $failure;
		$out                         = $build( $source, $speech, $usage )->handle( 't1', 'f', 'whatsapp', '555' );
		ia23_check( $failure === $out->failure && ! $out->is_text() && 0 === $speech->calls, "descarga {$failure->value} cae a IA16" );
		$row = $usage->rows['t1:voice:f'];
		ia23_check( true === $row['settled'] && 0 === $row['cost'] && false === $row['failed'], "descarga {$failure->value} no consume proveedor" );
	}
	[ $source, $speech, $usage ] = $fresh();
	$source->result              = new AudioClip( str_repeat( 'a', 1048577 ), 'audio/ogg' );
	$out                         = $build( $source, $speech, $usage )->handle( 't1', 'big', 'whatsapp', '555' );
	ia23_check( Fail::TooLarge === $out->failure && 0 === $speech->calls, 'clip mayor que el tope no llega al proveedor' );
	$source->result = new AudioClip( IA23_AUDIO, 'audio/wav' );
	$out            = $build( $source, $speech, $usage )->handle( 't1', 'wav', 'whatsapp', '555' );
	ia23_check( Fail::BadFormat === $out->failure && 0 === $speech->calls, 'formato no permitido se revalida en el caso de uso' );

	// ---- Fallos del proveedor, uno por uno.
	foreach ( array( Fail::Unauthorized, Fail::TooLarge, Fail::RateLimited, Fail::Timeout, Fail::ProviderError, Fail::BadResponse ) as $failure ) {
		[ $source, $speech, $usage ] = $fresh();
		$speech->result              = TranscriptionResult::fail( $failure );
		$out                         = $build( $source, $speech, $usage )->handle( 't1', 'p', 'whatsapp', '555' );
		ia23_check( $failure === $out->failure && ! $out->is_text() && null === $out->transcription, "proveedor {$failure->value} cae a IA16" );
		$row = $usage->rows['t1:voice:p'];
		if ( in_array( $failure, array( Fail::Unauthorized, Fail::TooLarge, Fail::RateLimited ), true ) ) {
			ia23_check( false === $row['failed'] && 0 === $row['cost'], "proveedor {$failure->value}: rechazo inequívoco concilia en cero, no incierto" );
		} else {
			ia23_check( true === $row['failed'] && null === $row['cost'], "proveedor {$failure->value}: costo incierto conserva la reserva completa" );
		}
	}
	[ $source, $speech, $usage ] = $fresh();
	$speech->result              = new RuntimeException( IA23_KEY . ' ' . IA23_SIGNED . ' ' . IA23_TEXT );
	$out                         = $build( $source, $speech, $usage )->handle( 't1', 'boom', 'whatsapp', '555' );
	ia23_check( Fail::ProviderError === $out->failure, 'una excepción del proveedor cae a IA16' );
	ia23_clean( $out, 'excepción', false );

	// ---- Transcripción vacía o dudosa.
	foreach ( array( '', "  \n\t " ) as $blank ) {
		[ $source, $speech, $usage ] = $fresh();
		$speech->result              = TranscriptionResult::ok( new Transcription( $blank, 'es', 3.0, 0.9 ) );
		$out                         = $build( $source, $speech, $usage )->handle( 't1', 'e', 'whatsapp', '555' );
		ia23_check( Fail::Empty === $out->failure && ! $out->is_text(), 'transcripción vacía cae a IA16' );
	}
	$speech->result = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'es', 3.0, 0.2 ) );
	$out            = $build( $source, $speech, $usage )->handle( 't1', 'low', 'whatsapp', '555' );
	ia23_check( Fail::LowConfidence === $out->failure && null === $out->transcription, 'baja confianza cae a IA16 sin texto' );
	ia23_clean( $out, 'baja confianza', false );
	// Sin señales (proveedor no whisper): se exige longitud mínima y que no sea una frase típica de alucinación.
	$speech->result = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'es', 3.0, null ) );
	$out            = $build( $source, $speech, $usage )->handle( 't1', 'noconf', 'whatsapp', '555' );
	ia23_check( $out->is_text(), 'sin señales, un texto suficientemente largo y normal se acepta' );
	foreach ( array( 'hola', 'ok gracias', 'Subtítulos realizados por la comunidad de Amara.org', 'Gracias por ver el video.', '¡Suscríbete!', 'Thanks for watching!', '...' ) as $dubious ) {
		$speech->result = TranscriptionResult::ok( new Transcription( $dubious, 'es', 3.0, null ) );
		$out            = $build( $source, $speech, $usage )->handle( 't1', 'dub' . md5( $dubious ), 'whatsapp', '555' );
		ia23_check( Fail::LowConfidence === $out->failure && null === $out->transcription, 'sin señales, texto corto o típico de silencio cae a IA16' );
	}
	// Con señales buenas pero una frase típica de alucinación sobre silencio también cae.
	$speech->result = TranscriptionResult::ok( new Transcription( 'Gracias por ver el video', 'es', 3.0, 0.9, 0.05, 0.1 ) );
	$out            = $build( $source, $speech, $usage )->handle( 't1', 'hallu', 'whatsapp', '555' );
	ia23_check( Fail::LowConfidence === $out->failure, 'frase de alucinación cae aunque las señales sean buenas' );
	// Habla ausente: no_speech_prob alto en promedio o en un segmento.
	foreach ( array( array( 0.7, 0.8 ), array( 0.2, 0.95 ) ) as $i => [ $mean, $peak ] ) {
		$speech->result = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'es', 3.0, 0.9, $mean, $peak ) );
		$out            = $build( $source, $speech, $usage )->handle( 't1', 'ns' . $i, 'whatsapp', '555' );
		ia23_check( Fail::LowConfidence === $out->failure && null === $out->transcription, 'no_speech alto cae a IA16' );
	}
	$speech->result = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'es', 3.0, 0.9, 0.1, 0.3 ) );
	ia23_check( $build( $source, $speech, $usage )->handle( 't1', 'nsok', 'whatsapp', '555' )->is_text(), 'no_speech bajo se acepta' );
	// Idioma distinto de es: no se reescribe, cae a IA16.
	$speech->result = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'ru', 3.0, 0.9, 0.01, 0.01 ) );
	$out            = $build( $source, $speech, $usage )->handle( 't1', 'lang', 'whatsapp', '555' );
	ia23_check( Fail::LanguageMismatch === $out->failure && null === $out->transcription, 'idioma distinto del esperado cae a IA16' );
	// Duración desconocida (modelos json): se concilia con la reserva completa, sin fallo.
	$speech->result = TranscriptionResult::ok( new Transcription( IA23_TEXT, 'es', null, 0.9, 0.01, 0.01 ) );
	$out            = $build( $source, $speech, $usage )->handle( 't1', 'nosec', 'whatsapp', '555' );
	$row            = $usage->rows['t1:voice:nosec'];
	ia23_check( $out->is_text() && null === $row['cost'] && false === $row['failed'] && true === $row['settled'], 'sin duración medida el costo queda en la reserva y no es incierto' );

	// ---- SpeechTranscriber.
	$calls = array();
	$mode  = 'ok';
	$clock = 0;
	$post  = static function ( string $url, array $options ) use ( &$calls, &$mode, &$clock ): array|WP_Error {
		$calls[] = array( $url, $options );
		$clock  += 'slow' === $mode ? 25000000000 : 1000000;
		return match ( $mode ) {
			'ok', 'slow' => ia23_resp( 200, ia23_ok() ),
			'401' => ia23_resp( 401, '{"error":{"message":"bad key ' . IA23_KEY . '"}}' ),
			'403' => ia23_resp( 403, '{}' ),
			'413' => ia23_resp( 413, 'too big ' . IA23_AUDIO ),
			'429' => ia23_resp( 429, '{}' ),
			'500' => ia23_resp( 500, 'boom ' . IA23_TEXT ),
			'503' => ia23_resp( 503, '' ),
			'wp_error' => new WP_Error( 'http_request_failed', 'cURL error 6 for ' . IA23_SIGNED . ' key ' . IA23_KEY ),
			'wp_timeout' => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out ' . IA23_KEY ),
			'throw' => throw new RuntimeException( IA23_KEY . IA23_SIGNED . IA23_AUDIO ),
			'empty' => ia23_resp( 200, '' ),
			'broken' => ia23_resp( 200, '{"text":"' . IA23_TEXT ),
			'scalar' => ia23_resp( 200, '"' . IA23_TEXT . '"' ),
			'no_text' => ia23_resp( 200, ia23_json( array( 'duration' => 3.0, 'language' => 'spanish' ) ) ),
			'text_array' => ia23_resp( 200, ia23_json( array( 'text' => array( IA23_TEXT ), 'duration' => 3.0 ) ) ),
			'no_duration' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT ) ) ),
			'blank' => ia23_resp( 200, ia23_ok( '   ' ) ),
			'low' => ia23_resp( 200, ia23_ok( IA23_TEXT, 4.0, -3.0 ) ),
			'lang_ru' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'language' => 'russian', 'duration' => 2.0, 'segments' => array( array( 'avg_logprob' => -0.1, 'no_speech_prob' => 0.01 ) ) ) ) ),
			'lang_weird' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'language' => 'Klingon!!', 'duration' => 2.0, 'segments' => array( array( 'avg_logprob' => -0.1, 'no_speech_prob' => 0.01 ) ) ) ) ),
			'no_ns' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'language' => 'es', 'duration' => 2.0, 'segments' => array( array( 'avg_logprob' => -0.1 ) ) ) ) ),
			'conf2' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'language' => 'es', 'duration' => 2.0, 'confidence' => 2, 'segments' => array( array( 'avg_logprob' => -0.1, 'no_speech_prob' => 0.01 ) ) ) ) ),
			'ns_mix' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'duration' => 2.0, 'segments' => array( array( 'avg_logprob' => -0.1, 'no_speech_prob' => 0.1 ), array( 'avg_logprob' => -0.1, 'no_speech_prob' => 0.9 ) ) ) ) ),
			'json_plain' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT ) ) ),
			'json_usage' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'usage' => array( 'type' => 'duration', 'seconds' => 12 ) ) ) ),
			'json_tokens' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'usage' => array( 'type' => 'tokens', 'total_tokens' => 50 ) ) ) ),
			'json_badsec' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'duration' => 'x' ) ) ),
			'no_segments' => ia23_resp( 200, ia23_json( array( 'text' => IA23_TEXT, 'duration' => 2.0, 'language' => 'es' ) ) ),
			default => ia23_resp( 418, '' ),
		};
	};
	$speech_adapter = new SpeechTranscriber( IA23_KEY, 'https://api.example.test', 'whisper-test', $post, 1048576, 20, 'es', static function () use ( &$clock ): int {
		return $clock;
	} );
	$clip = new AudioClip( IA23_AUDIO, 'audio/ogg; codecs=opus' );

	$result = $speech_adapter->transcribe( $clip );
	ia23_check( $result->transcription instanceof Transcription && null === $result->failure, 'adaptador: camino normal' );
	ia23_check( IA23_TEXT === $result->transcription->text && 7.5 === $result->transcription->seconds && 'es' === $result->transcription->language, 'adaptador: texto, duración e idioma normalizado' );
	ia23_check( null !== $result->transcription->confidence && $result->transcription->confidence > 0.89 && $result->transcription->confidence < 0.91, 'adaptador: confianza desde avg_logprob' );
	[ $url, $options ] = $calls[0];
	ia23_check( 'https://api.example.test/v1/audio/transcriptions' === $url, 'adaptador: URL del endpoint' );
	ia23_check( 'Bearer ' . IA23_KEY === $options['headers']['Authorization'] && str_starts_with( $options['headers']['Content-Type'], 'multipart/form-data; boundary=' ), 'adaptador: credencial y multipart' );
	ia23_check( 0 === $options['redirection'] && true === $options['sslverify'] && $options['timeout'] <= 20 && $options['limit_response_size'] <= 65536, 'adaptador: sin redirecciones, TLS, tope de respuesta' );
	$body = $options['body'];
	ia23_check( 1 === preg_match( '/name="model"\r\n\r\nwhisper-test\r\n/', $body ) && 1 === preg_match( '/name="language"\r\n\r\nes\r\n/', $body ), 'adaptador: model y language=es' );
	ia23_check( str_contains( $body, 'name="file"; filename="audio.ogg"' ) && str_contains( $body, 'Content-Type: audio/ogg' ) && str_contains( $body, IA23_AUDIO ), 'adaptador: parte de archivo con el tipo del audio' );
	ia23_check( str_contains( $body, 'verbose_json' ), 'adaptador: pide duración y segmentos' );

	$expect = array(
		'401'         => Fail::Unauthorized,
		'403'         => Fail::Unauthorized,
		'413'         => Fail::TooLarge,
		'429'         => Fail::RateLimited,
		'500'         => Fail::ProviderError,
		'503'         => Fail::ProviderError,
		'418'         => Fail::ProviderError,
		'wp_error'    => Fail::ProviderError,
		'wp_timeout'  => Fail::Timeout,
		'throw'       => Fail::ProviderError,
		'slow'        => Fail::Timeout,
		'empty'       => Fail::BadResponse,
		'broken'      => Fail::BadResponse,
		'scalar'      => Fail::BadResponse,
		'no_text'     => Fail::BadResponse,
		'text_array'  => Fail::BadResponse,
		'no_duration' => Fail::BadResponse,
	);
	foreach ( $expect as $scenario => $failure ) {
		$mode   = (string) $scenario;
		$result = $speech_adapter->transcribe( $clip );
		ia23_check( $failure === $result->failure && null === $result->transcription, "adaptador {$scenario}: {$failure->value}" );
		ia23_clean( $result, "adaptador {$scenario}", false );
	}
	$mode   = 'blank';
	$result = $speech_adapter->transcribe( $clip );
	ia23_check( $result->transcription instanceof Transcription && '' === $result->transcription->text, 'adaptador: texto en blanco llega vacío para que el caso de uso decida' );
	$mode   = 'low';
	$result = $speech_adapter->transcribe( $clip );
	ia23_check( null !== $result->transcription && $result->transcription->confidence < 0.1, 'adaptador: confianza baja visible' );
	// Con whisper las señales (avg_logprob y no_speech_prob) son obligatorias: sin ellas falla cerrado.
	foreach ( array( 'no_segments', 'no_ns' ) as $mode ) {
		$result = $speech_adapter->transcribe( $clip );
		ia23_check( Fail::BadResponse === $result->failure, "adaptador whisper {$mode}: sin señales obligatorias falla cerrado" );
	}
	$mode   = 'ok';
	$result = $speech_adapter->transcribe( $clip );
	ia23_check( 0.009 < $result->transcription->no_speech && 0.011 > $result->transcription->no_speech && 0.009 < $result->transcription->no_speech_peak, 'adaptador: no_speech_prob promedio y máximo' );
	$mode   = 'ns_mix';
	$result = $speech_adapter->transcribe( $clip );
	ia23_check( abs( $result->transcription->no_speech - 0.5 ) < 1e-9 && abs( $result->transcription->no_speech_peak - 0.9 ) < 1e-9, 'adaptador: promedio 0.5 y máximo 0.9 con un segmento sin voz' );
	$mode   = 'conf2';
	$result = $speech_adapter->transcribe( $clip );
	ia23_check( null !== $result->transcription && $result->transcription->confidence < 1 && $result->transcription->confidence > 0.9, 'adaptador: confianza explícita fuera de rango se ignora y se usan los segmentos' );
	$mode   = 'lang_ru';
	$result = $speech_adapter->transcribe( $clip );
	ia23_check( 'ru' === $result->transcription?->language, 'adaptador: un idioma distinto de es no se reescribe como es' );
	$mode   = 'lang_weird';
	$result = $speech_adapter->transcribe( $clip );
	ia23_check( 'und' === $result->transcription?->language, 'adaptador: idioma ilegible queda indeterminado, no es' );

	// Modelos que solo admiten json (gpt-4o-transcribe y gpt-4o-mini-transcribe): sin duración ni señales obligatorias.
	$gpt   = new SpeechTranscriber( IA23_KEY, 'https://api.example.test', 'gpt-4o-mini-transcribe', $post, 1048576, 20, 'es', static function () use ( &$clock ): int {
		return $clock;
	} );
	$calls = array();
	$mode  = 'json_plain';
	$result = $gpt->transcribe( $clip );
	ia23_check( null !== $result->transcription && IA23_TEXT === $result->transcription->text && null === $result->transcription->seconds && null === $result->transcription->confidence && 'es' === $result->transcription->language, 'adaptador json: acepta respuesta sin duración ni señales' );
	ia23_check( 1 === preg_match( '/name="response_format"\r\n\r\njson\r\n/', $calls[0][1]['body'] ) && ! str_contains( $calls[0][1]['body'], 'verbose_json' ), 'adaptador json: pide json y no verbose_json' );
	$mode   = 'json_usage';
	$result = $gpt->transcribe( $clip );
	ia23_check( 12.0 === $result->transcription?->seconds, 'adaptador json: usa usage.seconds si existe' );
	foreach ( array( 'json_tokens', 'json_badsec' ) as $mode ) {
		$result = $gpt->transcribe( $clip );
		ia23_check( null !== $result->transcription && null === $result->transcription->seconds, "adaptador json {$mode}: sin duración utilizable concilia con la reserva" );
	}
	$mode   = 'broken';
	ia23_check( Fail::BadResponse === $gpt->transcribe( $clip )->failure, 'adaptador json: JSON roto sigue fallando' );
	$mode   = 'ok';

	$before = count( $calls );
	$mode   = 'ok';
	$result = $speech_adapter->transcribe( new AudioClip( str_repeat( 'a', 1048577 ), 'audio/ogg' ) );
	ia23_check( Fail::TooLarge === $result->failure && count( $calls ) === $before, 'adaptador: clip sobre el tope no sale al proveedor' );
	$result = $speech_adapter->transcribe( new AudioClip( IA23_AUDIO, 'audio/wav' ) );
	ia23_check( Fail::BadFormat === $result->failure && count( $calls ) === $before, 'adaptador: formato no permitido no sale al proveedor' );
	$result = ( new SpeechTranscriber( '', 'https://api.example.test', 'whisper-test', $post ) )->transcribe( $clip );
	ia23_check( Fail::Unauthorized === $result->failure && count( $calls ) === $before, 'adaptador: sin credencial no hay solicitud' );
	$result = ( new SpeechTranscriber( "bad key\n", 'https://api.example.test', 'whisper-test', $post ) )->transcribe( $clip );
	ia23_check( Fail::Unauthorized === $result->failure && count( $calls ) === $before, 'adaptador: credencial con espacios o saltos no sale' );
	foreach ( array( 'http://api.example.test', 'https://user:pw@api.example.test', 'ftp://x', 'https://api.example.test/?a=1', '' ) as $bad ) {
		try {
			new SpeechTranscriber( IA23_KEY, $bad, 'whisper-test', $post );
			ia23_check( false, 'URL base inválida aceptada' );
		} catch ( InvalidArgumentException $error ) {
			ia23_check( 'invalid_configuration' === $error->getMessage() && ! str_contains( $error->getMessage(), 'api.example' ), 'URL inválida sin eco' );
		}
	}
	try {
		new SpeechTranscriber( IA23_KEY, 'https://api.example.test', 'bad model', $post );
		ia23_check( false, 'modelo inválido aceptado' );
	} catch ( InvalidArgumentException $error ) {
		ia23_check( 'invalid_configuration' === $error->getMessage(), 'modelo inválido' );
	}
	// Una base con ruta propia se conserva.
	$mode  = 'ok';
	$calls = array();
	( new SpeechTranscriber( IA23_KEY, 'https://gateway.example.test/openai/', 'whisper-test', $post ) )->transcribe( $clip );
	ia23_check( 'https://gateway.example.test/openai/v1/audio/transcriptions' === $calls[0][0], 'adaptador: base con ruta' );

	// ---- MediaFetcher.
	$requests = array();
	$scene    = 'ok';
	$audio_ct = array( 'content-type' => 'audio/ogg; codecs=opus' );
	$max      = 1048576;
	$get      = static function ( string $url, array $options ) use ( &$requests, &$scene, $audio_ct, $max ): array|WP_Error {
		$requests[] = array( $url, $options );
		$is_meta    = str_starts_with( $url, 'https://graph.facebook.com/' );
		if ( $is_meta && str_starts_with( $scene, 'fs:' ) ) {
			return ia23_resp( 200, ia23_json( array( 'url' => IA23_SIGNED, 'mime_type' => 'audio/ogg', 'file_size' => json_decode( substr( $scene, 3 ), true ) ) ) );
		}
		if ( $is_meta && 'redirect_graph' === $scene ) {
			return ia23_resp( 200, ia23_json( array( 'url' => IA23_SIGNED, 'mime_type' => 'audio/ogg', 'file_size' => 4 ) ) );
		}
		if ( $is_meta ) {
			return match ( $scene ) {
				'meta_401' => ia23_resp( 401, '{"error":"x ' . IA23_TOKEN . '"}' ),
				'meta_404' => ia23_resp( 404, '{}' ),
				'meta_429' => ia23_resp( 429, '{}' ),
				'meta_err' => new WP_Error( 'http_request_failed', IA23_TOKEN . IA23_SIGNED ),
				'meta_broken' => ia23_resp( 200, '{"url":' ),
				'meta_nourl' => ia23_resp( 200, ia23_json( array( 'mime_type' => 'audio/ogg' ) ) ),
				'evil_host' => ia23_resp( 200, ia23_json( array( 'url' => 'https://evil.example.com/a.ogg?x=1', 'mime_type' => 'audio/ogg', 'file_size' => 100 ) ) ),
				'http_url' => ia23_resp( 200, ia23_json( array( 'url' => 'http://lookaside.fbsbx.com/a', 'mime_type' => 'audio/ogg', 'file_size' => 100 ) ) ),
				'userinfo' => ia23_resp( 200, ia23_json( array( 'url' => 'https://lookaside.fbsbx.com@evil.example.com/a', 'mime_type' => 'audio/ogg', 'file_size' => 100 ) ) ),
				'suffix' => ia23_resp( 200, ia23_json( array( 'url' => 'https://fbcdn.net.evil.example.com/a', 'mime_type' => 'audio/ogg', 'file_size' => 100 ) ) ),
				'sibling' => ia23_resp( 200, ia23_json( array( 'url' => 'https://evilfbcdn.net/a', 'mime_type' => 'audio/ogg', 'file_size' => 100 ) ) ),
				'ip_host' => ia23_resp( 200, ia23_json( array( 'url' => 'https://127.0.0.1/a', 'mime_type' => 'audio/ogg', 'file_size' => 100 ) ) ),
				'port' => ia23_resp( 200, ia23_json( array( 'url' => 'https://lookaside.fbsbx.com:8443/a', 'mime_type' => 'audio/ogg', 'file_size' => 100 ) ) ),
				'image_meta' => ia23_resp( 200, ia23_json( array( 'url' => IA23_SIGNED, 'mime_type' => 'image/jpeg', 'file_size' => 100 ) ) ),
				'wav_meta' => ia23_resp( 200, ia23_json( array( 'url' => IA23_SIGNED, 'mime_type' => 'audio/wav', 'file_size' => 100 ) ) ),
				'declared_big' => ia23_resp( 200, ia23_json( array( 'url' => IA23_SIGNED, 'mime_type' => 'audio/ogg', 'file_size' => $max + 1 ) ) ),
				default => ia23_resp( 200, ia23_json( array( 'url' => IA23_SIGNED, 'mime_type' => 'audio/ogg; codecs=opus', 'file_size' => strlen( IA23_AUDIO ), 'id' => '555', 'messaging_product' => 'whatsapp' ) ) ),
			};
		}
		if ( 'redirect_graph' === $scene ) {
			return str_contains( $url, 'lookaside' ) ? ia23_resp( 302, '', array( 'location' => 'https://graph.facebook.com/v21.0/me/messages?x=1' ) ) : ia23_resp( 200, IA23_AUDIO, $audio_ct );
		}
		if ( 'fsbig' === $scene ) {
			return ia23_resp( 200, str_repeat( 'a', $max + 1 ), $audio_ct );
		}
		return match ( $scene ) {
			'html' => ia23_resp( 200, IA23_AUDIO, array( 'content-type' => 'text/html' ) ),
			'wav' => ia23_resp( 200, IA23_AUDIO, array( 'content-type' => 'audio/wav' ) ),
			'no_ct' => ia23_resp( 200, IA23_AUDIO ),
			'mpeg' => ia23_resp( 200, IA23_AUDIO, array( 'Content-Type' => 'audio/mpeg' ) ),
			'mp4' => ia23_resp( 200, IA23_AUDIO, array( 'content-type' => 'audio/mp4' ) ),
			'aac' => ia23_resp( 200, IA23_AUDIO, array( 'content-type' => 'audio/aac' ) ),
			'amr' => ia23_resp( 200, IA23_AUDIO, array( 'content-type' => 'audio/amr' ) ),
			'opus' => ia23_resp( 200, IA23_AUDIO, array( 'content-type' => 'audio/opus' ) ),
			'length_big' => ia23_resp( 200, IA23_AUDIO, $audio_ct + array( 'content-length' => (string) ( $max + 1 ) ) ),
			'mid_big' => ia23_resp( 200, str_repeat( 'a', $max + 1 ), $audio_ct ),
			'empty_body' => ia23_resp( 200, '', $audio_ct ),
			'dl_404' => ia23_resp( 404, '', $audio_ct ),
			'dl_403' => ia23_resp( 403, '', $audio_ct ),
			'dl_err' => new WP_Error( 'http_request_failed', IA23_SIGNED . IA23_TOKEN ),
			'redirect_evil' => ia23_resp( 302, '', array( 'location' => 'https://evil.example.com/steal' ) ),
			'redirect_http' => ia23_resp( 302, '', array( 'location' => 'http://scontent.xx.fbcdn.net/a' ) ),
			'redirect_relative' => ia23_resp( 301, '', array( 'location' => '/other' ) ),
			'redirect_none' => ia23_resp( 302, '' ),
			'redirect_loop' => ia23_resp( 302, '', array( 'location' => 'https://scontent.xx.fbcdn.net/loop' ) ),
			'redirect_ok' => str_contains( $url, 'fbcdn.net' ) ? ia23_resp( 200, IA23_AUDIO, $audio_ct ) : ia23_resp( 302, '', array( 'location' => 'https://scontent.xx.fbcdn.net/a.ogg?sig=SIGNEDHASH' ) ),
			default => ia23_resp( 200, IA23_AUDIO, $audio_ct ),
		};
	};
	$fetcher = new MediaFetcher( IA23_TOKEN, 'v21.0', $get, $max, 10 );
	$run     = static function ( string $name, string $channel = 'whatsapp', string $ref = '555' ) use ( &$scene, &$requests, $fetcher ): AudioClip|Fail {
		$scene    = $name;
		$requests = array();
		return $fetcher->fetch( $channel, $ref );
	};

	$clip = $run( 'ok' );
	ia23_check( $clip instanceof AudioClip && IA23_AUDIO === $clip->bytes && 'audio/ogg' === $clip->mime && strlen( IA23_AUDIO ) === $clip->size, 'fetcher: camino normal' );
	ia23_check( 2 === count( $requests ) && 'https://graph.facebook.com/v21.0/555' === $requests[0][0] && IA23_SIGNED === $requests[1][0], 'fetcher: metadatos y descarga' );
	ia23_check( 'Bearer ' . IA23_TOKEN === $requests[0][1]['headers']['Authorization'] && 'Bearer ' . IA23_TOKEN === $requests[1][1]['headers']['Authorization'], 'fetcher: token a hosts de Meta' );
	ia23_check( 0 === $requests[1][1]['redirection'] && $max + 1 === $requests[1][1]['limit_response_size'] && true === $requests[1][1]['sslverify'], 'fetcher: sin redirección automática y lectura acotada' );
	ia23_check( ! str_contains( print_r( $clip, true ), 'SYNTHETIC-AUDIO' ), 'un volcado del clip no muestra el audio' );
	foreach ( array( 'mpeg' => 'audio/mpeg', 'mp4' => 'audio/mp4', 'aac' => 'audio/aac', 'amr' => 'audio/amr', 'opus' => 'audio/opus' ) as $scenario => $mime ) {
		$clip = $run( $scenario );
		ia23_check( $clip instanceof AudioClip && $mime === $clip->mime, "fetcher: acepta {$mime}" );
	}

	$expect = array(
		'meta_401'          => Fail::Unauthorized,
		'meta_404'          => Fail::FetchFailed,
		'meta_429'          => Fail::RateLimited,
		'meta_err'          => Fail::FetchFailed,
		'meta_broken'       => Fail::FetchFailed,
		'meta_nourl'        => Fail::FetchFailed,
		'evil_host'         => Fail::BadHost,
		'http_url'          => Fail::BadHost,
		'userinfo'          => Fail::BadHost,
		'suffix'            => Fail::BadHost,
		'sibling'           => Fail::BadHost,
		'ip_host'           => Fail::BadHost,
		'port'              => Fail::BadHost,
		'image_meta'        => Fail::BadFormat,
		'wav_meta'          => Fail::BadFormat,
		'declared_big'      => Fail::TooLarge,
		'html'              => Fail::BadFormat,
		'wav'               => Fail::BadFormat,
		'no_ct'             => Fail::BadFormat,
		'length_big'        => Fail::TooLarge,
		'mid_big'           => Fail::TooLarge,
		'empty_body'        => Fail::FetchFailed,
		'dl_404'            => Fail::FetchFailed,
		'dl_403'            => Fail::Unauthorized,
		'dl_err'            => Fail::FetchFailed,
		'redirect_evil'     => Fail::Redirect,
		'redirect_http'     => Fail::Redirect,
		'redirect_relative' => Fail::Redirect,
		'redirect_none'     => Fail::Redirect,
		'redirect_loop'     => Fail::Redirect,
	);
	foreach ( $expect as $name => $failure ) {
		$result = $run( $name );
		ia23_check( $failure === $result, "fetcher {$name}: {$failure->value}" );
		ia23_clean( $result, "fetcher {$name}" );
		foreach ( $requests as [ $asked ] ) {
			ia23_check( ! str_contains( $asked, 'evil' ) && ! str_starts_with( $asked, 'http://' ) && ! str_contains( $asked, '127.0.0.1' ), "fetcher {$name}: no se contactó un destino no permitido" );
		}
	}
	$run( 'declared_big' );
	ia23_check( 1 === count( $requests ), 'fetcher: tamaño declarado excedido se detecta antes de descargar' );
	$run( 'evil_host' );
	ia23_check( 1 === count( $requests ), 'fetcher: host ajeno no recibe ninguna solicitud' );
	$run( 'redirect_evil' );
	ia23_check( 2 === count( $requests ), 'fetcher: la redirección a un host ajeno no se sigue' );
	$run( 'redirect_loop' );
	ia23_check( count( $requests ) <= 5, 'fetcher: las redirecciones tienen tope' );
	$clip = $run( 'redirect_ok' );
	ia23_check( $clip instanceof AudioClip && 3 === count( $requests ), 'fetcher: redirección a un host de Meta permitido se sigue' );
	ia23_check( ! isset( $requests[2][1]['headers']['Authorization'] ), 'fetcher: el token no viaja al CDN' );
	foreach ( array( '', 'abc', '55 5', '1234567890123456789012345678901234567890123', '../x' ) as $bad ) {
		$requests = array();
		ia23_check( Fail::FetchFailed === $fetcher->fetch( 'whatsapp', $bad ) && array() === $requests, 'fetcher: identificador de medio inválido no sale' );
	}
	ia23_check( Fail::FetchFailed === $fetcher->fetch( 'telegram', '555' ), 'fetcher: canal desconocido' );

	// Redirección desde lookaside hacia otra ruta de Graph: el token no sigue a otro host ni a otra ruta de salto.
	$run( 'redirect_graph' );
	ia23_check( 3 === count( $requests ) && isset( $requests[1][1]['headers']['Authorization'] ) && ! isset( $requests[2][1]['headers']['Authorization'] ), 'fetcher: el token no viaja a un host distinto del primer salto' );
	// Tamaño declarado (file_size): solo enteros decimales valen; el resto se ignora de forma explícita y manda el tamaño real.
	foreach ( array( '1048577', '2000000' ) as $declared ) {
		$run( 'fs:' . $declared );
		ia23_check( 1 === count( $requests ), "fetcher: file_size {$declared} excedido se rechaza antes de descargar" );
	}
	ia23_check( Fail::TooLarge === $run( 'fs:"1048577"' ) && 1 === count( $requests ), 'fetcher: file_size como cadena decimal excedida' );
	foreach ( array( '1048577.5', '"1e9"', '-1', '"0x500"', '[2000]', 'null', '" 2000"', 'true', '0' ) as $odd ) {
		$result = $run( 'fs:' . $odd );
		ia23_check( $result instanceof AudioClip && 2 === count( $requests ), "fetcher: file_size {$odd} no confiable se ignora y se descarga con el tope real" );
	}
	ia23_check( Fail::TooLarge === $run( 'fsbig' ), 'fetcher: tamaño declarado menor que el real se corrige al leer' );
	$scene = 'ok';
	foreach ( array( 'https://a..fbcdn.net/a', 'https://..fbcdn.net/a', 'https://-x.fbcdn.net/a', 'https://x-.fbcdn.net/a', 'https://lookaside.fbsbx.com./a', 'https://' . str_repeat( 'a', 64 ) . '.fbcdn.net/a', 'https://a_b.fbcdn.net/a' ) as $bad_host ) {
		$requests = array();
		ia23_check( Fail::BadHost === $fetcher->fetch( 'instagram', $bad_host ) && array() === $requests, 'fetcher: etiqueta de host inválida rechazada' );
	}
	ia23_check( $fetcher->fetch( 'instagram', 'https://scontent-bog1-1.xx.fbcdn.net/v/t1/a.ogg?oh=1' ) instanceof AudioClip, 'fetcher: host real de CDN con guiones sigue válido' );

	// Instagram: URL directa del evento, sin consulta de metadatos ni token.
	$scene    = 'ok';
	$requests = array();
	$clip     = $fetcher->fetch( 'instagram', 'https://lookaside.fbsbx.com/ig_messaging_cdn/?asset_id=1&signature=SIGNEDHASH' );
	ia23_check( $clip instanceof AudioClip && 1 === count( $requests ) && ! isset( $requests[0][1]['headers']['Authorization'] ), 'instagram: URL directa validada, sin token y sin consulta previa' );
	$requests = array();
	ia23_check( Fail::BadHost === $fetcher->fetch( 'instagram', 'https://evil.example.com/a.ogg' ) && array() === $requests, 'instagram: host ajeno rechazado' );
	ia23_check( Fail::BadHost === $fetcher->fetch( 'instagram', 'http://scontent.cdninstagram.com/a' ) && array() === $requests, 'instagram: http rechazado' );
	$scene = 'wav';
	ia23_check( Fail::BadFormat === $fetcher->fetch( 'instagram', 'https://scontent.cdninstagram.com/a' ), 'instagram: tipo validado' );

	// ---- Cadena completa con las dos implementaciones reales y transporte simulado.
	$scene = 'ok';
	$mode  = 'ok';
	$calls = array();
	$usage = new IA23Usage();
	$flow  = new TranscribeVoice( $fetcher, new SpeechTranscriber( IA23_KEY, 'https://api.example.test', 'whisper-test', $post ), $usage, new IA23Clock(), $budget, static fn(): bool => true, 100, 90, $max, 0.5, 'whisper-test', 'ia23' );
	$out   = $flow->handle( 'tc', 'rc', 'whatsapp', '555' );
	ia23_check( $out->is_text() && IA23_TEXT === $out->transcription?->text && 1 === count( $calls ), 'cadena: nota de voz simulada se transcribe como texto' );
	ia23_clean( $usage->rows, 'cadena: uso' );
	foreach ( array( 'meta_401', 'evil_host', 'wav', 'redirect_evil', 'mid_big' ) as $name ) {
		$scene = $name;
		$calls = array();
		$out   = $flow->handle( 'tc', 'rc-' . $name, 'whatsapp', '555' );
		ia23_check( ! $out->is_text() && array() === $calls, "cadena {$name}: cae a IA16 sin llamar al proveedor" );
		ia23_clean( $out, "cadena {$name}", false );
	}
	$scene = 'ok';
	foreach ( array( '429', '500', 'wp_error', 'empty', 'broken', 'blank', 'low' ) as $name ) {
		$mode = (string) $name;
		$out  = $flow->handle( 'tc', 'rp-' . $name, 'whatsapp', '555' );
		ia23_check( ! $out->is_text(), "cadena {$name}: cae a IA16" );
		ia23_clean( $out, "cadena {$name}", false );
	}
	ia23_clean( $usage->rows, 'cadena: uso final' );

	// ---- UsageStore real sobre MySQL desechable: los rechazos sin facturación no bloquean el texto.
	$db_host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$db_name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$db_user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$db_pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $db_host, $db_port ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $db_name ) || '' === $db_user || 'root' === strtolower( $db_user ) || false === $db_pass || '' === $db_pass || ! extension_loaded( 'mysqli' ) ) {
		throw new RuntimeException( 'IA23 requiere MySQL desechable autorizado (bash tools/chat-test.sh IA23).' );
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$conn = mysqli_connect( '127.0.0.1', $db_user, $db_pass, $db_name, (int) $db_port[1] );
	ia23_check( $conn instanceof mysqli, 'conexión a la base desechable' );
	$db_prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$db        = new IA23Connection( $conn, $db_prefix );
	$db_owned  = false;
	try {
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		ia23_check( true === $db->query( strtr( $ddl['events'], array( '{prefix}' => $db_prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de la tabla de eventos' );
		$db_owned = true;
		$work     = new \BSC\Chat\Infrastructure\Db\UnitOfWork( $db );
		$crypto   = new \BSC\Chat\Infrastructure\Security\Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$real     = new \BSC\Chat\Infrastructure\Db\UsageStore( $db, $work, $crypto );
		$period   = $budget->period( ( new IA23Clock() )->now() );
		$with     = static function ( Fail $failure, string $thread ) use ( $real, $budget ): array {
			$speech         = new IA23Speech();
			$speech->result = TranscriptionResult::fail( $failure );
			$flow           = new TranscribeVoice( new IA23Source(), $speech, $real, new IA23Clock(), $budget, static fn(): bool => true, 100, 90, 1048576, 0.5, 'whisper-test', 'ia23' );
			return array( $flow->handle( $thread, 'req', 'whatsapp', '555' ), $speech );
		};
		// Tres rechazos inequívocos (el tope de fallos inciertos es 3): 429, 401 y 413 de voz.
		foreach ( array( Fail::RateLimited, Fail::Unauthorized, Fail::TooLarge ) as $i => $failure ) {
			[ $out ] = $with( $failure, 'voice' . $i );
			ia23_check( Fail::NoBudget !== $out->failure && $failure === $out->failure, "MySQL: voz {$failure->value} cae a IA16" );
		}
		ia23_check( true === $real->reserve( 'text-thread', 'text-1', $period, 100, 100000, 100000, 3 ), 'MySQL: tres rechazos de voz sin facturación no bloquean la reserva de texto' );
		$real->settle( 'text-thread', 'text-1', 90, 10, 5, 1, 'deepseek-flash', 'v1', false );
		$uncertain = (int) $db->get_var( "SELECT COUNT(*) FROM `{$db_prefix}bsc_chat_events` WHERE kind='ai.usage' AND state='uncertain'" );
		ia23_check( 0 === $uncertain, 'MySQL: ninguna reserva de voz quedó incierta' );
		// Contraste: tres demoras sí son inciertas y pausan el día, como define IA05.
		foreach ( array( 'a', 'b', 'c' ) as $i => $suffix ) {
			$with( Fail::Timeout, 'slow' . $suffix );
		}
		$uncertain = (int) $db->get_var( "SELECT COUNT(*) FROM `{$db_prefix}bsc_chat_events` WHERE kind='ai.usage' AND state='uncertain'" );
		ia23_check( 3 === $uncertain, 'MySQL: las demoras sí quedan inciertas' );
		ia23_check( false === $real->reserve( 'text-thread', 'text-2', $period, 100, 100000, 100000, 3 ), 'MySQL: tres inciertos reales sí pausan, según IA05' );
	} finally {
		if ( $db_owned ) {
			$db->query( "DROP TABLE IF EXISTS `{$db_prefix}bsc_chat_events`" );
		}
	}

	// ---- Registros del proceso y contrato.
	// Control positivo: la captura de error_log funciona, así que su ausencia de secretos es significativa.
	error_log( 'IA23-control-positivo' );
	clearstatcache();
	$logged = (string) file_get_contents( $ia23_log );
	ia23_check( str_contains( $logged, 'IA23-control-positivo' ), 'control positivo: la captura de error_log funciona' );
	foreach ( array( IA23_KEY, IA23_TOKEN, 'SIGNEDHASH', IA23_TEXT, 'SYNTHETIC-AUDIO' ) as $secret ) {
		ia23_check( ! str_contains( $logged, $secret ), 'el registro de errores del proceso contiene un dato sensible' );
	}
	$contract = (string) file_get_contents( dirname( __DIR__, 4 ) . '/docs/chat-bsc/contratos/IA23.yaml' );
	foreach ( array( 'BSC_CHAT_TRANSCRIBER_KEY', 'max_seconds', 'max_bytes', 'min_confidence', 'TranscriptionFailure', 'auto_transcript', 'audio/ogg', 'v1/audio/transcriptions' ) as $needle ) {
		ia23_check( str_contains( $contract, $needle ), "el contrato menciona {$needle}" );
	}
	unlink( $ia23_log );
} catch ( Throwable $failure ) {
	fwrite( STDERR, $failure->getMessage() . ' en ' . basename( $failure->getFile() ) . ':' . $failure->getLine() . "\n" );
	exit( 1 );
}
echo "IA23 OK\n";
