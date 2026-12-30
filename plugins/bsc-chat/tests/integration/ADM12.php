<?php
/**
 * Avisos al equipo y resumen diario: reglas con transportes simulados.
 *
 * Todo ocurre en memoria con datos sintéticos: no hay red, claves ni base de datos.
 * Cada caso construye su propio estado, así que el orden no importa y se ejecuta
 * dos veces (directo e invertido) para comprobar que no quedan residuos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Application\Operations\DailyDigest;
use BSC\Chat\Application\Operations\NotifyTeam;
use BSC\Chat\Infrastructure\Notify\Mail;
use BSC\Chat\Infrastructure\Notify\WebPush;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once __DIR__ . '/../Fakes/FixedClock.php';

/** Estado simulado de un caso: quién está en turno, preferencias, reclamos y envíos. */
final class ADM12World {
	/** @var list<int> */
	public array $on_duty = array( 7, 8 );
	/** @var array<int,array{enabled:bool,push:bool,mail:bool}> */
	public array $prefs = array();
	/** @var array<string,true> */
	public array $claims = array();
	/** @var list<array{int,array<string,string>}> */
	public array $pushes = array();
	/** @var list<array{int,string,string}> */
	public array $mails = array();
	public bool $push_ok = true;
	public bool $push_throws = false;
	public bool $mail_ok = true;
	public bool $mail_throws = false;
	public bool $prefs_throw = false;
	/** @var list<array{string,string}> */
	public array $ranges = array();
	/** @var list<mixed> */
	public array $duty_override = array();

	public function __construct() {
		$this->prefs = array(
			7 => array( 'enabled' => true, 'push' => true, 'mail' => true ),
			8 => array( 'enabled' => true, 'push' => true, 'mail' => false ),
			3 => array( 'enabled' => true, 'push' => false, 'mail' => true ),
		);
	}

	public function notify(): NotifyTeam {
		return new NotifyTeam(
			fn( int $a, int $t, string $c ): array => array() !== $this->duty_override ? $this->duty_override : $this->on_duty,
			fn( int $u ): array => $this->prefs_throw ? throw new RuntimeException( 'x' ) : ( $this->prefs[ $u ] ?? array( 'enabled' => false, 'push' => false, 'mail' => false ) ),
			function ( string $key ): bool {
				if ( isset( $this->claims[ $key ] ) ) {
					return false;
				}
				$this->claims[ $key ] = true;
				return true;
			},
			function ( string $key ): void {
				unset( $this->claims[ $key ] );
			},
			function ( int $u, array $payload ): bool {
				if ( $this->push_throws ) {
					throw new RuntimeException( 'push caído' );
				}
				if ( $this->push_ok ) {
					$this->pushes[] = array( $u, $payload );
				}
				return $this->push_ok;
			},
			function ( int $u, string $subject, string $body ): bool {
				if ( $this->mail_throws ) {
					throw new RuntimeException( 'correo caído' );
				}
				if ( $this->mail_ok ) {
					$this->mails[] = array( $u, $subject, $body );
				}
				return $this->mail_ok;
			}
		);
	}

	/** @param array<string,mixed> $stats Cifras del día. */
	public function digest( array $stats, string $now = '2026-03-10 13:00:00' ): DailyDigest {
		return new DailyDigest(
			new FixedClock( new DateTimeImmutable( $now, new DateTimeZone( 'UTC' ) ) ),
			fn( int $a, int $t ): array => array( 3 ),
			fn( int $u ): array => $this->prefs[ $u ] ?? array( 'enabled' => false, 'push' => false, 'mail' => false ),
			function ( int $a, int $t, string $from, string $to ) use ( $stats ): array {
				$this->ranges[] = array( $from, $to );
				return $stats;
			},
			function ( string $key ): bool {
				if ( isset( $this->claims[ $key ] ) ) {
					return false;
				}
				$this->claims[ $key ] = true;
				return true;
			},
			function ( string $key ): void {
				unset( $this->claims[ $key ] );
			},
			function ( int $u, string $subject, string $body ): bool {
				if ( $this->mail_throws ) {
					throw new RuntimeException( 'correo caído' );
				}
				$this->mails[] = array( $u, $subject, $body );
				return $this->mail_ok;
			}
		);
	}
}

/** Falla con un mensaje si la condición no se cumple. */
function adm12_check( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FALLO: $message\n" );
		exit( 1 );
	}
}

/** @param callable():void $run Cuerpo que debe lanzar OperationRejected. */
function adm12_rejected( callable $run, string $message ): void {
	try {
		$run();
	} catch ( OperationRejected ) {
		return;
	}
	adm12_check( false, $message );
}

$stats = array( 'chats' => 12, 'waiting_episodes' => 5, 'orders' => 2, 'sales_minor' => 4500050, 'currency' => 'COP', 'unanswered' => 3 );
$cases = array(
	'espera nueva avisa a quien está en turno y no se repite' => static function () {
		$w   = new ADM12World();
		$n   = $w->notify();
		$res = $n->notify( 1, 1, 'whatsapp', 'thread-573001234567', 'waiting' );
		adm12_check( 2 === $res['notified'] && 2 === $res['push'] && 0 === $res['mail'], 'dos avisos push' );
		adm12_check( array( 7, 8 ) === array_column( $w->pushes, 0 ), 'destinatarias en turno' );
		$again = $n->notify( 1, 1, 'whatsapp', 'thread-573001234567', 'waiting' );
		adm12_check( 0 === $again['notified'] && 2 === $again['duplicate'] && 2 === count( $w->pushes ), 'sin repetir por mensaje del mismo hilo' );
		$other = $n->notify( 1, 1, 'whatsapp', 'thread-other', 'waiting' );
		adm12_check( 2 === $other['notified'] && 4 === count( $w->pushes ), 'otro hilo sí avisa' );
		$late = $n->notify( 1, 1, 'instagram', 'thread-573001234567', 'transfer' );
		adm12_check( 2 === $late['notified'], 'otro motivo en el mismo hilo es un aviso distinto' );
	},
	'el aviso solo lleva canal y motivo' => static function () {
		$w = new ADM12World();
		$w->notify()->notify( 1, 1, 'whatsapp', 'thread-573001234567-Ana', 'waiting' );
		$w->push_ok = false;
		$w->notify()->notify( 1, 1, 'instagram', 'thread-573001234567-Ana-2', 'waiting' );
		$flat = json_encode( array( $w->pushes, $w->mails ), JSON_THROW_ON_ERROR );
		adm12_check( ! str_contains( $flat, '573001234567' ) && ! str_contains( $flat, 'Ana' ) && ! str_contains( $flat, 'thread' ), 'sin hilo ni datos de la clienta' );
		$keys = array_keys( $w->pushes[0][1] );
		sort( $keys );
		adm12_check( array( 'body', 'channel', 'reason', 'tag', 'title' ) === $keys, 'forma exacta del aviso' );
		adm12_check( 'whatsapp' === $w->pushes[0][1]['channel'] && 'waiting' === $w->pushes[0][1]['reason'], 'canal y motivo' );
		adm12_check( 1 === preg_match( '/^[a-f0-9]{32}$/D', $w->pushes[0][1]['tag'] ), 'etiqueta opaca' );
	},
	'respaldo por correo cuando el push falla o no está activo' => static function () {
		$w          = new ADM12World();
		$w->push_ok = false;
		$res        = $w->notify()->notify( 1, 1, 'whatsapp', 't1', 'waiting' );
		adm12_check( 1 === $res['mail'] && 1 === count( $w->mails ) && 7 === $w->mails[0][0], 'solo quien tiene correo recibe respaldo' );
		adm12_check( 1 === $res['failed'], 'quien no tiene respaldo cuenta como fallo' );
		$w2                 = new ADM12World();
		$w2->prefs[7]['push'] = false;
		$w2->notify()->notify( 1, 1, 'whatsapp', 't1', 'waiting' );
		adm12_check( 1 === count( $w2->mails ) && 1 === count( $w2->pushes ), 'sin push activo se usa correo' );
	},
	'silenciar no envía nada' => static function () {
		$w                    = new ADM12World();
		$w->prefs[7]['enabled'] = false;
		$w->prefs[8]['enabled'] = false;
		$res                  = $w->notify()->notify( 1, 1, 'whatsapp', 't1', 'waiting' );
		adm12_check( 2 === $res['muted'] && 0 === $res['notified'] && array() === $w->pushes && array() === $w->mails, 'nada sale' );
		adm12_check( array() === $w->claims, 'silenciar no consume el aviso' );
		$w->prefs[8]['enabled'] = true;
		$res                   = $w->notify()->notify( 1, 1, 'whatsapp', 't1', 'waiting' );
		adm12_check( 1 === $res['notified'], 'al reactivar sí avisa' );
		$w->prefs[8] = array( 'enabled' => true, 'push' => false, 'mail' => false );
		$res         = $w->notify()->notify( 1, 1, 'whatsapp', 't2', 'waiting' );
		adm12_check( 2 === $res['muted'] && 0 === $res['notified'], 'sin ningún medio activo cuenta como silenciada' );
	},
	'un fallo del servicio de avisos no bloquea la atención' => static function () {
		$w               = new ADM12World();
		$w->push_throws  = true;
		$w->mail_throws  = true;
		$res             = $w->notify()->notify( 1, 1, 'whatsapp', 't1', 'waiting' );
		adm12_check( 0 === $res['notified'] && 2 === $res['failed'], 'se cuenta, no se propaga' );
		adm12_check( array() === $w->claims, 'el reclamo se libera para reintentar' );
		$w->push_throws = false;
		$w->mail_throws = false;
		$res            = $w->notify()->notify( 1, 1, 'whatsapp', 't1', 'waiting' );
		adm12_check( 2 === $res['notified'], 'el siguiente mensaje reintenta' );
		$w->prefs_throw = true;
		$res            = $w->notify()->notify( 1, 1, 'whatsapp', 't9', 'waiting' );
		adm12_check( 0 === $res['notified'] && 2 === $res['failed'], 'preferencias ilegibles no envían ni bloquean' );
		$broken = new NotifyTeam(
			static fn(): array => throw new RuntimeException( 'x' ),
			static fn(): array => array(),
			static fn(): bool => true,
			static function (): void {},
			static fn(): bool => true,
			static fn(): bool => true
		);
		$res = $broken->notify( 1, 1, 'whatsapp', 't1', 'waiting' );
		adm12_check( 0 === $res['notified'], 'turno ilegible no lanza' );
	},
	'entradas inválidas se rechazan' => static function () {
		$n = ( new ADM12World() )->notify();
		adm12_rejected( static fn() => $n->notify( 1, 1, 'sms', 't1', 'waiting' ), 'canal' );
		adm12_rejected( static fn() => $n->notify( 1, 1, 'whatsapp', 't1', 'texto libre de la clienta' ), 'motivo' );
		adm12_rejected( static fn() => $n->notify( 0, 1, 'whatsapp', 't1', 'waiting' ), 'cuenta' );
		adm12_rejected( static fn() => $n->notify( 1, 1, 'whatsapp', '', 'waiting' ), 'hilo vacío' );
	},
	'resumen diario con cifras, una vez por día y sin datos personales' => static function () use ( $stats ) {
		$w   = new ADM12World();
		$d   = $w->digest( $stats );
		$res = $d->send( 1, 1 );
		adm12_check( 1 === $res['sent'] && 1 === count( $w->mails ) && 3 === $w->mails[0][0], 'un correo a la dueña' );
		$text = $w->mails[0][1] . "\n" . $w->mails[0][2];
		adm12_check( ! str_contains( $text, 'UTC' ), 'la fecha es local, sin UTC' );
		foreach ( array( '12', '5', '2', '3', 'COP 45000.50', '2026-03-09' ) as $needle ) {
			adm12_check( str_contains( $text, $needle ), "el resumen incluye $needle" );
		}
		adm12_check( ! str_contains( $w->mails[0][1], "\n" ), 'asunto de una línea' );
		$again = $d->send( 1, 1 );
		adm12_check( 0 === $again['sent'] && 1 === $again['duplicate'] && 1 === count( $w->mails ), 'idempotente por día' );
		$next = $w->digest( $stats, '2026-03-11 13:00:00' )->send( 1, 1 );
		adm12_check( 1 === $next['sent'] && 2 === count( $w->mails ), 'al día siguiente vuelve a salir' );
	},
	'resumen silenciado, con fallo o con cifras corruptas' => static function () use ( $stats ) {
		$w                      = new ADM12World();
		$w->prefs[3]            = array( 'enabled' => false, 'push' => true, 'mail' => true );
		$res                    = $w->digest( $stats )->send( 1, 1 );
		adm12_check( 1 === $res['muted'] && array() === $w->mails && array() === $w->claims, 'silenciado no envía' );
		$w->prefs[3]            = array( 'enabled' => true, 'push' => true, 'mail' => true );
		$w->mail_throws         = true;
		$res                    = $w->digest( $stats )->send( 1, 1 );
		adm12_check( 1 === $res['failed'] && array() === $w->claims, 'fallo del correo se contiene y libera' );
		$w->mail_throws         = false;
		adm12_rejected( fn() => $w->digest( array_merge( $stats, array( 'chats' => -1 ) ) )->send( 1, 1 ), 'cifra negativa' );
		adm12_rejected( fn() => $w->digest( array_merge( $stats, array( 'currency' => 'cop' ) ) )->send( 1, 1 ), 'moneda inválida' );
		adm12_rejected( fn() => $w->digest( array_merge( $stats, array( 'extra' => 'Ana 3001234567' ) ) )->send( 1, 1 ), 'campo no previsto' );
	},
	'web push solo a https, sin campos extra y retira suscripciones vencidas' => static function () {
		$sent    = array();
		$expired = array();
		$status  = 201;
		$push    = new WebPush(
			static fn( int $u ): array => array( 'https://fcm.googleapis.com/a', 'http://fcm.googleapis.com/b', 'https://fcm.googleapis.com/gone' ),
			static function ( string $endpoint, string $json, int $ttl ) use ( &$sent, &$status ): int {
				$sent[] = array( $endpoint, $json, $ttl );
				return str_ends_with( $endpoint, '/gone' ) ? 410 : $status;
			},
			static function ( int $u, string $endpoint ) use ( &$expired ): void {
				$expired[] = $endpoint;
			}
		);
		$payload = array( 'channel' => 'whatsapp', 'reason' => 'waiting', 'title' => 'Chat en espera', 'body' => 'Una clienta espera.', 'tag' => str_repeat( 'a', 32 ) );
		adm12_check( true === $push->send( 7, $payload ), 'entregado' );
		adm12_check( 2 === count( $sent ) && 'https://fcm.googleapis.com/gone' === $sent[1][0], 'http descartado' );
		adm12_check( array( 'https://fcm.googleapis.com/gone' ) === $expired, '410 retira la suscripción' );
		adm12_check( $sent[0][2] > 0 && $sent[0][2] <= 3600, 'TTL corto' );
		adm12_check( $payload === json_decode( $sent[0][1], true ), 'carga íntegra' );
		adm12_rejected( static fn() => $push->send( 7, $payload + array( 'text' => 'hola' ) ), 'campo extra' );
		adm12_check( ! str_contains( implode( '', array_column( $sent, 1 ) ), 'VAPID' ), 'sin claves en la carga' );
		$status = 500;
		adm12_check( false === $push->send( 7, $payload ), 'sin entrega devuelve falso' );
	},
	'correo rechaza inyección de cabeceras y direcciones ausentes' => static function () {
		$out  = array();
		$mail = new Mail(
			static fn( int $u ): ?string => 7 === $u ? 'equipo@example.test' : ( 9 === $u ? "a@example.test\nBcc: x@example.test" : null ),
			static function ( string $to, string $subject, string $body ) use ( &$out ): bool {
				$out[] = array( $to, $subject, $body );
				return true;
			}
		);
		adm12_check( true === $mail->send( 7, 'Asunto', 'Cuerpo' ), 'envío normal' );
		adm12_check( 'equipo@example.test' === $out[0][0], 'dirección resuelta en infraestructura' );
		adm12_check( false === $mail->send( 8, 'Asunto', 'Cuerpo' ), 'sin dirección no sale' );
		adm12_check( false === $mail->send( 9, 'Asunto', 'Cuerpo' ), 'dirección con salto de línea' );
		adm12_check( false === $mail->send( 7, "Asunto\nBcc: x@example.test", 'Cuerpo' ), 'asunto con salto de línea' );
		adm12_check( 1 === count( $out ), 'solo salió uno' );
	},
	'hosts de push: lista cerrada, sin IP, userinfo ni puerto ajeno' => static function () {
		$sent = array();
		$push = new WebPush(
			static fn( int $u ): array => array(
				'https://localhost/x',
				'https://127.0.0.1:6379/',
				'https://169.254.169.254/latest/meta-data',
				'https://[::1]/',
				'https://10.0.0.5:22/',
				'https://user:pw@evil.test/',
				'https://user:pw@fcm.googleapis.com/send',
				'https://0x7f.1/',
				'https://evil.test/',
				'https://fcm.googleapis.com.evil.test/x',
				'https://evilnotify.windows.com/x',
				'https://notify.windows.com/x',
				'https://fcm.googleapis.com:8443/x',
				'https://fcm.googleapis.com./x',
				'https://fcm.googleapis.com:443/ok',
				'https://updates.push.services.mozilla.com/wpush/v2/a',
				'https://db5.notify.windows.com/w/?token=a',
				'https://web.push.apple.com/Q',
				'https://FCM.GOOGLEAPIS.COM/fcm/send/b',
			),
			static function ( string $endpoint, string $json, int $ttl ) use ( &$sent ): int {
				$sent[] = $endpoint;
				return 201;
			},
			static function (): void {}
		);
		$payload = array( 'channel' => 'whatsapp', 'reason' => 'waiting', 'title' => 'Chat en espera', 'body' => 'Una clienta espera.', 'tag' => str_repeat( 'a', 32 ) );
		adm12_check( true === $push->send( 7, $payload ), 'hosts permitidos entregan' );
		adm12_check(
			array(
				'https://fcm.googleapis.com:443/ok',
				'https://updates.push.services.mozilla.com/wpush/v2/a',
				'https://db5.notify.windows.com/w/?token=a',
				'https://web.push.apple.com/Q',
				'https://FCM.GOOGLEAPIS.COM/fcm/send/b',
			) === $sent,
			'solo llegan al transporte los hosts de servicios push'
		);
	},
	'el resumen usa el día local de Bogotá y su rango en UTC' => static function () use ( $stats ) {
		$w = new ADM12World();
		$w->digest( $stats, '2026-03-10 03:00:00' )->send( 1, 1 );
		adm12_check( array( '2026-03-08 05:00:00', '2026-03-09 05:00:00' ) === $w->ranges[0], 'entre 00:00 y 05:00 UTC todavía es el día anterior en Bogotá' );
		adm12_check( str_contains( $w->mails[0][2], '2026-03-08' ) && ! str_contains( $w->mails[0][2], '2026-03-09' ), 'fecha local en el correo' );
		$w2 = new ADM12World();
		$w2->digest( $stats, '2026-03-10 12:00:00' )->send( 1, 1 );
		adm12_check( array( '2026-03-09 05:00:00', '2026-03-10 05:00:00' ) === $w2->ranges[0], 'a las 12:00 UTC el día resumido es el 9' );
		adm12_check( str_contains( $w2->mails[0][2], '2026-03-09' ), 'fecha local a las 12:00 UTC' );
	},
	'ids numéricos en texto se normalizan y lo inválido cuenta como fallo' => static function () use ( $stats ) {
		$w                = new ADM12World();
		$w->prefs[5]      = array( 'enabled' => true, 'push' => true, 'mail' => false );
		$w->prefs[6]      = array( 'enabled' => true, 'push' => true, 'mail' => false );
		$w->duty_override = array( '5', 6, 6, 'x', -3, '0', '7.5', '' );
		$res              = $w->notify()->notify( 1, 1, 'whatsapp', 't1', 'waiting' );
		adm12_check( 2 === $res['notified'] && array( 5, 6 ) === array_column( $w->pushes, 0 ), 'avisa a 5 y 6 una sola vez' );
		adm12_check( 5 === $res['failed'], 'cinco ids inválidos cuentan como fallo' );
		$d = new DailyDigest(
			new FixedClock( new DateTimeImmutable( '2026-03-10 13:00:00', new DateTimeZone( 'UTC' ) ) ),
			static fn(): array => array( '3', 'z' ),
			fn( int $u ): array => $w->prefs[ $u ] ?? array( 'enabled' => true, 'push' => false, 'mail' => true ),
			static fn(): array => $stats,
			static fn(): bool => true,
			static function (): void {},
			static fn(): bool => true
		);
		$r = $d->send( 1, 1 );
		adm12_check( 1 === $r['sent'] && 1 === $r['failed'], 'resumen: id en texto válido y uno inválido' );
	},
	'el asunto rechaza separadores Unicode de línea' => static function () {
		$out  = array();
		$mail = new Mail(
			static fn(): string => 'equipo@example.test',
			static function () use ( &$out ): bool {
				$out[] = 1;
				return true;
			}
		);
		adm12_check( false === $mail->send( 7, "Asunto\u{2028}Bcc: x@example.test", 'Cuerpo' ), 'U+2028' );
		adm12_check( false === $mail->send( 7, "Asunto\u{2029}otro", 'Cuerpo' ), 'U+2029' );
		adm12_check( false === $mail->send( 7, "Asunto \xC3\x28", 'Cuerpo' ), 'UTF-8 inválido' );
		adm12_check( true === $mail->send( 7, 'Resumen de chats · 2026-03-09', 'Cuerpo' ) && 1 === count( $out ), 'asunto con acento y punto medio pasa' );
	},
);

$scenarios = array( $cases, array_reverse( $cases, true ) );
foreach ( $scenarios as $round => $set ) {
	foreach ( $set as $name => $case ) {
		$case();
		if ( 0 === $round ) {
			echo "ok  $name\n";
		}
	}
}

// Hay que evitar claves o cuerpos en el código entregado.
foreach ( array( 'Application/Operations/NotifyTeam.php', 'Application/Operations/DailyDigest.php', 'Infrastructure/Notify/WebPush.php', 'Infrastructure/Notify/Mail.php', '../assets/js/notify.js', '../assets/js/notify-worker.js' ) as $file ) {
	$source = (string) file_get_contents( __DIR__ . '/../../src/' . $file );
	adm12_check( '' !== $source, "existe $file" );
	adm12_check( 1 !== preg_match( '/B[A-Za-z0-9_-]{80,}/', $source ), "sin clave pública o privada incrustada en $file" );
}
$worker = (string) file_get_contents( __DIR__ . '/../../assets/js/notify-worker.js' );
adm12_check( ! str_contains( $worker, 'innerHTML' ), 'el worker no interpreta HTML' );
echo "ADM12 ok\n";
