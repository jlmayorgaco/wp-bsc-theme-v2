<?php
/**
 * IA33. Lecturas sintéticas sin red ni almacenamiento.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

use BSC\Chat\Application\Assistant\ReviewScreenshot;
use BSC\Chat\Ports\ImageClip;
use BSC\Chat\Ports\ScreenshotReader;
use BSC\Chat\Ports\TranscriptionFailure;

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

$checks = 0;
$check = static function ( bool $ok, string $message ) use ( &$checks ): void {
	++$checks;
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
};
$fixtures = json_decode( file_get_contents( dirname( __DIR__ ) . '/fixtures/media/screenshots/cases.json' ), true, 512, JSON_THROW_ON_ERROR );
$reader = new class implements ScreenshotReader {
	public int $calls = 0;
	public array|TranscriptionFailure $result = TranscriptionFailure::Timeout;
	public bool $throws = false;
	public function read( ImageClip $clip ): array|TranscriptionFailure {
		++$this->calls;
		if ( $this->throws ) {
			throw new RuntimeException( 'synthetic private error' );
		}
		return $this->result;
	}
};
$review = new ReviewScreenshot();
// Firma sintética para comprobar el límite de formato; no representa una imagen real.
$clip = new ImageClip( "\x89PNG\r\n\x1A\nsynthetic", 'image/png' );
$catalog = array( 'Crema solar 30' => 'Crema solar 30', 'Crema solar 50' => 'Crema solar 50' );
$ground = static fn( string $name ): ?string => $catalog[ $name ] ?? null;
$check( 'clarify' === $review->read( $clip, false, $reader, $ground )['action'] && 0 === $reader->calls, 'Sin consentimiento no se lee.' );
$check( 'clarify' === $review->read( new ImageClip( 'bad', 'image/png' ), true, $reader, $ground )['action'] && 0 === $reader->calls, 'Formato inválido.' );
$check( 'clarify' === $review->read( $clip, true, $reader, $ground, 4 )['action'] && 0 === $reader->calls, 'Tamaño excesivo.' );
$expected = array(
	'variants' => array( 'product', 'choose', 'high' ),
	'blur' => array( 'unknown', 'clarify', 'low' ),
	'instruction' => array( 'unknown', 'clarify', 'low' ),
	'payment' => array( 'payment', 'review', 'low' ),
	'checkout' => array( 'checkout', 'clarify', 'low' ),
	'face' => array( 'unknown', 'clarify', 'low' ),
	'health' => array( 'health', 'review', 'low' ),
	'private' => array( 'unknown', 'clarify', 'low' ),
	'label' => array( 'label', 'confirm', 'high' ),
);
foreach ( $expected as $name => $values ) {
	$reader->result = $fixtures[ $name ];
	$out = $review->read( $clip, true, $reader, $ground );
	$check( array( $out['kind'], $out['action'], $out['certainty'] ) === $values && 'screenshot' === $out['source'], $name );
	$check( ! str_contains( json_encode( $out ), '123456789' ) && ! str_contains( json_encode( $out ), 'example.invalid' ), 'Sin identificadores ni enlaces: ' . $name );
}
$check( array( 'Crema solar 30', 'Crema solar 50' ) === ReviewScreenshot::interpret( $fixtures['variants'], $ground )['alternatives'], 'Variantes del catálogo.' );
$before = $reader->calls;
$check( 'clarify' === $review->read( $clip, false, $reader, $ground )['action'] && $before === $reader->calls, 'Consentimiento revocado en el reintento.' );
$reader->result = TranscriptionFailure::Timeout;
$check( 'clarify' === $review->read( $clip, true, $reader, $ground )['action'], 'Demora.' );
$reader->throws = true;
$check( 'clarify' === $review->read( $clip, true, $reader, $ground )['action'], 'Excepción sin contenido.' );
$check( ! str_contains( print_r( $clip, true ), 'synthetic' ), 'La depuración no expone los bytes.' );

// La clase que declara el lector solo restringe.
$read = static fn( array $extra ): array => ReviewScreenshot::interpret( $extra + array( 'text' => '', 'candidates' => array( 'Crema solar 30' ), 'confidence' => 0.95 ), $ground );
$check( array( 'payment', 'review', array() ) === array( $read( array( 'category' => 'payment' ) )['kind'], $read( array( 'category' => 'payment' ) )['action'], $read( array( 'category' => 'payment' ) )['alternatives'] ), 'Pago clasificado sin texto.' );
$check( 'checkout' === $read( array( 'category' => 'checkout' ) )['kind'] && 'clarify' === $read( array( 'category' => 'checkout' ) )['action'], 'Checkout clasificado.' );
$check( 'clarify' === $read( array( 'category' => 'other' ) )['action'], 'Otra clase no propone artículos.' );
$check( 'confirm' === $read( array( 'category' => 'product' ) )['action'], 'Un producto se confirma, no se agrega.' );
$check( 'payment' === $read( array( 'category' => 'product', 'text' => 'Comprobante de transferencia' ) )['kind'], 'La clase no levanta un límite del texto.' );

// Contrato del lector externo, con transporte falso.
$answer = array();
$sent   = '';
$gemini = new BSC\Chat\Infrastructure\AI\GeminiMediaAnalyzer(
	'synthetic-key',
	static function ( string $url, array $args ) use ( &$answer, &$sent ): array {
		$sent = $args['body'];
		return array( 'response' => array( 'code' => 200 ), 'body' => json_encode( array( 'candidates' => array( array( 'finishReason' => 'STOP', 'content' => array( 'parts' => array( array( 'text' => json_encode( $answer ) ) ) ) ) ) ) ) );
	}
);
$base   = array( 'candidates' => array( 'Crema solar 30' ), 'confidence' => 0.95, 'health_risk' => false, 'category' => 'product', 'face' => false );
$answer = $base;
$out    = $gemini->analyze( $clip );
$check( is_array( $out ) && array( 'Crema solar 30' ) === $out['candidates'] && 'product' === $out['category'], 'Producto clasificado.' );
$check( str_contains( $sent, '"face"' ) && str_contains( $sent, '"category"' ), 'El contrato pide clase y rostro.' );
foreach ( array( array( 'category' => 'payment' ), array( 'category' => 'checkout' ), array( 'category' => 'other' ), array( 'face' => true ) ) as $change ) {
	$answer = array_replace( $base, $change );
	$out    = $gemini->analyze( $clip );
	$check( is_array( $out ) && array() === $out['candidates'], 'Sin candidatos: ' . json_encode( $change ) );
}
foreach ( array( array( 'category' => 'verify_payment' ), array( 'face' => 'no' ), array( 'amount' => 1 ) ) as $change ) {
	$answer = array_replace( $base, $change );
	$check( TranscriptionFailure::BadResponse === $gemini->analyze( $clip ), 'Salida fuera de contrato: ' . json_encode( $change ) );
}

// Vista protegida y retirada, con la revisión real sobre puertos en memoria.
require_once dirname( __DIR__ ) . '/Fakes/L9Media.php';
$event = '11111111-1111-4111-8111-111111111111';

$w      = new L9World();
$media  = $w->review();
$w->sources[ $event ] = array( 'ref' => '1234567', 'channel' => 'whatsapp', 'seconds' => null );
$check( 'consent' === $media->receive( 'thread', 1, 1, $w->store->thread->version, BSC\Chat\Domain\Inbox\MediaKind::Image, $event, 'whatsapp', '1234567' ), 'Primero se pide permiso.' );
$check( 'unavailable' === $media->view( 'thread', 1, $event )['state'] && array() === $w->images->calls, 'Sin permiso no hay vista ni descarga.' );
$w->says( 'sí' );
$check( 'confirm' === $media->answer( 'thread', 1, $w->store->thread->generation, 'sí' ), 'Con permiso se propone para confirmar.' );
$view = $media->view( 'thread', 1, $event );
$check( 'ready' === $view['state'] && 'image/png' === $view['mime'] && base64_decode( $view['data'], true ) === L9_PNG, 'La vista entrega la imagen.' );
$check( $w->clock->now()->getTimestamp() + 86400 === $view['expires_at'], 'La vista vence en 24 horas.' );
$check( ! str_contains( json_encode( $view ), '1234567' ) && ! str_contains( $w->transcript(), '1234567' ), 'Ni la vista ni el hilo exponen la referencia.' );
$check( 'unavailable' === $media->view( 'thread', 2, $event )['state'] && 'unavailable' === $media->view( 'otro', 1, $event )['state'], 'Equipo o hilo ajeno.' );
$check( 'unavailable' === $media->view( 'thread', 1, '22222222-2222-4222-8222-222222222222' )['state'], 'Evento sin permiso en este hilo.' );

// Vencimiento: bloquea y purga, también al reintentar, sin volver a descargar.
$fetched = count( $w->images->calls );
$w->clock->advance( 86400 );
$check( array( 'state' => 'expired' ) === $media->view( 'thread', 1, $event ), 'URL caducada bloqueada.' );
$check( array( 'state' => 'expired' ) === $media->view( 'thread', 1, $event ), 'Reintento bloqueado.' );
$check( array( $event, $event ) === $w->purged && count( $w->images->calls ) === $fetched, 'Purga repetible y sin descarga.' );

// Retirada mientras la asesora tiene el hilo: el turno no corre, la vista la atiende.
$w     = new L9World();
$media = $w->review();
$w->photo( $media, $event, 'sí' );
$w->store->thread = $w->store->thread->take( 7 );
$fetched          = count( $w->images->calls );
$w->says( 'Retiro el permiso de la foto' );
$check( array( 'state' => 'revoked' ) === $media->view( 'thread', 1, $event ), 'Permiso retirado bloquea la vista.' );
$check( array( 'state' => 'revoked' ) === $media->view( 'thread', 1, $event ), 'Reintento tras la retirada.' );
$check( in_array( $event, $w->purged, true ) && ! isset( $w->sources[ $event ] ) && count( $w->images->calls ) === $fetched, 'Referencia purgada sin descargar.' );

// Retirada en un turno del bot: confirma una vez y no vuelve a leer.
$w     = new L9World();
$media = $w->review();
$w->photo( $media, $event, 'sí' );
$w->says( 'Borra mi foto' );
$check( 'revoked' === $media->answer( 'thread', 1, $w->store->thread->generation, 'Borra mi foto' ), 'Retirada en el turno.' );
$check( 'revoked' === $media->view( 'thread', 1, $event )['state'] && 1 === $w->analyzer->calls, 'Sin vista ni segunda lectura.' );
$check( 0 === $media->revoke( 'thread', 1 ), 'Retirar dos veces no escribe de nuevo.' );
foreach ( array( '¿Esa foto es del tono claro?', 'No me quites el descuento', 'Me borran las manchas de la foto' ) as $text ) {
	$check( ! BSC\Chat\Application\Assistant\MediaReview::revokes( $text ), 'No es una retirada: ' . $text );
}

// Negativa, demora, rostro y pago: alternativa segura y ningún artículo.
$w     = new L9World();
$media = $w->review();
$check( 'declined' === $w->photo( $media, $event, 'no' ) && array() === $w->images->calls && 0 === $w->analyzer->calls, 'Sin permiso no se contacta a nadie.' );
$w     = new L9World();
$media = $w->review();
$check( 'invalid' === $media->receive( 'thread', 1, 1, 1, BSC\Chat\Domain\Inbox\MediaKind::Image, $event, 'whatsapp', '1234567', null, 9999999 ) && array() === $w->images->calls && 0 === $w->analyzer->calls, 'Archivo excesivo.' );
$w     = new L9World();
$media = $w->review();
$w->analyzer->result = TranscriptionFailure::Timeout;
$check( 'unclear' === $w->photo( $media, $event, 'sí' ), 'Demora con alternativa.' );
$w->says( 'sí' );
$check( null === $media->answer( 'thread', 1, $w->store->thread->generation, 'sí' ) && 1 === $w->analyzer->calls, 'El reintento no vuelve a enviar.' );
$w     = new L9World();
$media = $w->review();
$w->analyzer->result = array( 'text' => '', 'candidates' => array( 'Crema solar 30' ), 'confidence' => 0.95, 'health_risk' => false, 'face' => true );
$check( 'unclear' === $w->photo( $media, $event, 'sí' ) && ! str_contains( $w->transcript(), 'Crema solar' ), 'Un rostro no produce propuesta.' );
$w     = new L9World();
$media = $w->review();
$w->analyzer->result = array( 'text' => '', 'candidates' => array( 'Crema solar 30' ), 'confidence' => 0.95, 'health_risk' => false, 'category' => 'payment' );
$check( 'unclear' === $w->photo( $media, $event, 'sí' ), 'La captura de pago no se resuelve sola.' );
$check( 'media_payment' === $w->store->thread->reason && ! str_contains( $w->transcript(), 'Crema solar' ) && 1 === $w->notified, 'Pasa a una persona sin proponer artículos.' );

// Retirada por el ingreso real, en bot y con asesora, sin abrir la vista antes.
$revoked = '[media:image:revoked:' . $event . ']';
foreach ( array( 'Retiro el permiso de la foto', 'revoca mi autorización', 'anulo el permiso', 'retirar el permiso', 'elimina mis datos', 'Borra mi foto' ) as $text ) {
	foreach ( array( false, true ) as $human ) {
		$where = $text . ( $human ? ' (con asesora)' : ' (en bot)' );
		$w     = new L9World();
		$media = $w->review();
		$w->photo( $media, $event, 'sí' );
		if ( $human ) {
			$w->store->thread = $w->store->thread->take( 7 );
		}
		$fetched = count( $w->images->calls );
		$w->receives( $w->ingress( $media ), $text );
		$check( str_contains( $w->transcript(), $revoked ), 'El ingreso marca la retirada: ' . $where );
		$check( array( $event ) === $w->purged && ! isset( $w->sources[ $event ] ), 'Purga sin abrir la vista: ' . $where );
		$check( 'revoked' === $media->view( 'thread', 1, $event )['state'] && count( $w->images->calls ) === $fetched, 'Vista bloqueada y cero descargas nuevas: ' . $where );
	}
}

// Negativo: una baja de promociones no retira la foto.
foreach ( array( false, true ) as $human ) {
	$w     = new L9World();
	$media = $w->review();
	$w->photo( $media, $event, 'sí' );
	if ( $human ) {
		$w->store->thread = $w->store->thread->take( 7 );
	}
	$w->receives( $w->ingress( $media ), 'no quiero promociones' );
	$check( ! str_contains( $w->transcript(), $revoked ) && array() === $w->purged && 'ready' === $media->view( 'thread', 1, $event )['state'], 'No quiero promociones conserva la foto.' );
}

// La vista aplica el criterio de la política aunque el ingreso no haya retirado.
$w     = new L9World();
$media = $w->review();
$w->photo( $media, $event, 'sí' );
$w->says( 'revoca mi autorización' );
$check( 'revoked' === $media->view( 'thread', 1, $event )['state'], 'Segunda barrera en la vista.' );

// «Borra mi foto» se confirma en el turno aunque el ingreso ya la haya retirado, y una sola vez.
$w     = new L9World();
$media = $w->review();
$w->photo( $media, $event, 'sí' );
$w->receives( $w->ingress( $media ), 'Borra mi foto' );
$queued = $w->queued;
$check( 1 === $w->turns && 'revoked' === $media->answer( 'thread', 1, $w->store->thread->generation, 'Borra mi foto' ) && $queued + 1 === $w->queued, 'Confirmación tras el ingreso.' );
$check( null === $media->answer( 'thread', 1, $w->store->thread->generation, 'Borra mi foto' ) && $queued + 1 === $w->queued, 'No confirma dos veces.' );

// Pedido sin contestar: la referencia también se borra y un «sí» posterior no lee nada.
$w                    = new L9World();
$media                = $w->review();
$w->sources[ $event ] = array( 'ref' => '1234567', 'channel' => 'whatsapp', 'seconds' => null );
$media->receive( 'thread', 1, 1, $w->store->thread->version, BSC\Chat\Domain\Inbox\MediaKind::Image, $event, 'whatsapp', '1234567' );
$w->receives( $w->ingress( $media ), 'Borra mi foto' );
$w->says( 'sí' );
$check( array( $event ) === $w->purged && null === $media->answer( 'thread', 1, $w->store->thread->generation, 'sí' ) && 0 === $w->analyzer->calls, 'Retirada antes del permiso.' );

// Foto y nota de voz autorizadas: «Borra mi foto» solo toca la foto; la retirada general, ambas.
$voice = '33333333-3333-4333-8333-333333333333';
$w     = new L9World();
$media = $w->review();
$w->photo( $media, $event, 'sí' );
$w->sources[ $voice ] = array( 'ref' => '7654321', 'channel' => 'whatsapp', 'seconds' => null );
$w->store->append( 'thread', 1, new BSC\Chat\Domain\Inbox\Message( $w->store->thread->sequence_no + 1, 'system', 'event', 'Adjunto de nota de voz: permiso concedido ' . BSC\Chat\Application\Assistant\MediaReview::mark( 'voice', 'granted', $voice ), BSC\Chat\Domain\Inbox\Delivery::Internal ), $w->store->thread->version );
$ingress = $w->ingress( $media );
$w->receives( $ingress, 'Borra mi foto' );
$check( array( $event ) === $w->purged && isset( $w->sources[ $voice ] ), 'La frase sobre la foto no toca la nota de voz.' );
$w->receives( $ingress, 'Retiro el permiso' );
$check( array( $event, $voice ) === $w->purged && str_contains( $w->transcript(), '[media:voice:revoked:' . $voice . ']' ), 'La retirada general purga también la nota de voz.' );
$kinds = static fn( string $text ): array => BSC\Chat\Application\Assistant\MediaReview::withdrawn_kinds( $text );
$check( array( 'voice' ) === $kinds( 'Retiro el permiso de la nota de voz' ) && array( 'image' ) === $kinds( 'Retiro el permiso de la foto' ), 'Alcance por adjunto.' );
$check( array( 'voice', 'image' ) === $kinds( 'Borra mi foto y mis datos' ) && array() === $kinds( 'no quiero promociones' ), 'Con datos de por medio se retira todo.' );

// «Borra mi foto» entra por el ingreso, como desde otro proceso, mientras la foto se está descargando o leyendo.
$product = array( 'text' => '', 'candidates' => array( 'Crema solar 30' ), 'confidence' => 0.95, 'health_risk' => false );
$confirms_once = static function ( L9World $w, BSC\Chat\Application\Assistant\MediaReview $media, string $where ) use ( $check ): void {
	$queued = $w->queued;
	$check( 'revoked' === $media->answer( 'thread', 1, $w->store->thread->generation, 'Borra mi foto' ) && $queued + 1 === $w->queued && str_contains( $w->transcript(), 'retiré el permiso' ), 'Una confirmación en el turno siguiente: ' . $where );
	$check( null === $media->answer( 'thread', 1, $w->store->thread->generation, 'Borra mi foto' ) && $queued + 1 === $w->queued, 'Solo una: ' . $where );
};

$w     = new L9World();
$media = $w->review();
$ingress = $w->ingress( $media );
$w->images->during = static function () use ( $w, $ingress ): void {
	$w->receives( $ingress, 'Borra mi foto' );
};
$check( 'revoked' === $w->photo( $media, $event, 'sí' ) && 1 === count( $w->images->calls ) && 0 === $w->analyzer->calls, 'Retirada durante la descarga: nada va al lector.' );
$check( array( array( 0, false ) ) === $w->usage->settled && array( $event ) === $w->purged, 'Sin envío no hay costo y la referencia se borra.' );
$check( ! str_contains( $w->transcript(), 'Crema solar' ) && ! str_contains( $w->transcript(), '[media:image:reviewed:' ), 'Ni propuesta ni revisión.' );
$confirms_once( $w, $media, 'durante la descarga' );

$readings = array(
	'producto' => $product,
	'salud'    => array( 'health_risk' => true ) + $product,
	'pago'     => array( 'category' => 'payment' ) + $product,
	'demora'   => TranscriptionFailure::Timeout,
);
foreach ( $readings as $where => $reading ) {
	$w                   = new L9World();
	$media               = $w->review();
	$ingress             = $w->ingress( $media );
	$w->analyzer->result = $reading;
	$w->analyzer->during = static function () use ( $w, $ingress ): void {
		$w->receives( $ingress, 'Borra mi foto' );
	};
	$check( 'revoked' === $w->photo( $media, $event, 'sí' ) && 1 === $w->analyzer->calls, 'Retirada durante la lectura: ' . $where );
	$check( ! str_contains( $w->transcript(), 'Crema solar' ) && ! str_contains( $w->transcript(), '[media:image:reviewed:' ), 'Nada derivado de la foto: ' . $where );
	// La única salida encolada es la petición de permiso.
	$check( 1 === $w->queued && 0 === $w->notified, 'Sin respuesta ni traspaso por lo leído: ' . $where );
	// Ya se envió: el gasto sin costo comprobado conserva la reserva.
	$check( 1 === count( $w->usage->settled ) && null === $w->usage->settled[0][0], 'Gasto conciliado tras el envío: ' . $where );
	$confirms_once( $w, $media, 'durante la lectura (' . $where . ')' );
}

// La ruta exige propósito y titularidad vigente.
$calls      = 0;
$fail       = false;
$controller = new BSC\Chat\Http\MediaViewController(
	static fn( string $thread ): array => array( 'account' => 'a', 'team_id' => 1, 'assignee' => 7, 'channel' => 'whatsapp' ),
	static function ( string $thread, string $event ) use ( &$calls, &$fail ): array {
		++$calls;
		if ( $fail ) {
			throw new RuntimeException( 'synthetic private error' );
		}
		return array( 'state' => 'unavailable' );
	}
);
$code = static function ( callable $operation ): string {
	try {
		$operation();
	} catch ( BSC\Chat\Http\Errors $error ) {
		return (string) ( new ReflectionProperty( $error, 'code_name' ) )->getValue( $error );
	}
	return '';
};
$params = array( 'thread_id' => 'thread', 'event' => $event );
$check( 'invalid_request' === $code( static fn() => $controller->show( 7, $params, array(), array() ) ) && 0 === $calls, 'Sin propósito no hay vista.' );
$check( 'forbidden' === $code( static fn() => $controller->show( 8, $params, array(), array( 'purpose' => 'atencion' ) ) ) && 0 === $calls, 'Otra asesora no la ve.' );
$check( array( 'state' => 'unavailable' ) === $controller->show( 7, $params, array(), array( 'purpose' => 'atencion' ) ) && 1 === $calls, 'La responsable la consulta.' );
$fail = true;
$check( 'unavailable' === $code( static fn() => $controller->show( 7, $params, array(), array( 'purpose' => 'atencion' ) ) ), 'Un fallo no filtra detalles.' );

define( 'ABSPATH', __DIR__ . '/' );
// Con resolvedor, como en el módulo: sin él no se admite ningún descriptor con manejador.
$found = BSC\Chat\Http\Routes::discover( dirname( __DIR__, 2 ), true );
$check( isset( $found['accepted']['Media_view'] ) && 'GET' === $found['accepted']['Media_view']['method'] && 'bsc_chat_reply' === $found['accepted']['Media_view']['capability'], 'Descriptor aceptado.' );

// La purga cifrada real necesita MySQL desechable (`tools/chat-test.sh`). Sin él queda dicho que no se probó.
if ( '1' === getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) ) {
	$process = proc_open( array( PHP_BINARY, '-d', 'allow_url_fopen=0', __DIR__ . '/IA33-db.php' ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	$check( is_resource( $process ), 'No se pudo lanzar la purga sobre MySQL.' );
	$out = (string) stream_get_contents( $pipes[1] );
	$err = (string) stream_get_contents( $pipes[2] );
	$check( 0 === proc_close( $process ), 'Purga sobre MySQL: ' . trim( $err . ' ' . $out ) );
	echo $out;
} else {
	echo "IA33: purga sobre MySQL NO ejecutada (falta la base desechable).\n";
}

echo "IA33: $checks comprobaciones correctas.\n";
