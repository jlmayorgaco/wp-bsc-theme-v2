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
echo "IA33: $checks comprobaciones correctas.\n";
