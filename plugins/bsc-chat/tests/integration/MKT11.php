<?php
/**
 * Respaldo por correo (MKT11).
 *
 * `ChooseChannel` y `CampaignMail` reales; la plantilla `messages/es_CO/campaign-mail.md` es la real. El libro de reservas, la
 * evidencia, el transporte de WhatsApp y el de correo son dobles en memoria: no se envía nada, no hay base de datos ni red.
 * Datos sintéticos. Cada escenario crea su mundo y la lista corre directa e invertida.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
spl_autoload_register(
	static function ( string $name ) use ( $root ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $name, $prefix ) && ! str_starts_with( $name, 'BSC\\Chat\\Tests\\' ) ) {
			$file = $root . '/src/' . str_replace( '\\', '/', substr( $name, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);

use BSC\Chat\Application\Outreach\ChooseChannel;
use BSC\Chat\Infrastructure\Notify\CampaignMail;
use BSC\Chat\Ports\ReplyComposer;

const M11_CAMPAIGN = 'camp-respaldo-0001';
const M11_UNSUB    = 'https://tienda.test/baja/abc123';

/**
 * @param bool   $condition Condición.
 * @param string $what Qué se comprueba.
 * @throws RuntimeException Si no se cumple.
 */
function m11_check( bool $condition, string $what ): void {
	if ( ! $condition ) {
		throw new RuntimeException( 'MKT11: ' . $what );
	}
}

/**
 * @param mixed  $actual Valor recibido.
 * @param mixed  $expected Valor esperado.
 * @param string $what Qué se comprueba.
 */
function m11_same( mixed $actual, mixed $expected, string $what ): void {
	m11_check( $actual === $expected, $what . ' (recibió ' . json_encode( $actual, JSON_UNESCAPED_UNICODE ) . ', esperaba ' . json_encode( $expected, JSON_UNESCAPED_UNICODE ) . ')' );
}

/** Persona sintética. */
function m11_person( int $n ): string {
	return hash( 'sha256', 'persona-sintetica-' . $n );
}

// ---------------------------------------------------------------- dobles

/** Compositor con las mismas reglas que `MarkdownReplies`, sobre la plantilla real. */
final class M11Copy implements ReplyComposer {
	/** @var list<string> */
	public static array $markers = array( 'url' );
	public static bool $broken   = false;

	public function render( string $template, array $variables = array() ): string {
		if ( self::$broken || 'campaign-mail' !== $template ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text   = (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/campaign-mail.md' );
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::$markers, true ) || ! is_string( $value ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		$text = strtr( $text, $values );
		if ( str_contains( $text, '{{' ) ) {
			throw new InvalidArgumentException( 'missing_placeholder' );
		}
		return trim( $text );
	}
}

/** Libro de reservas en memoria con la misma semántica que el almacén: solo una fila libre cambia de titular. */
final class M11Ledger {
	/** @var array<string,array{channel:string,state:string,token:string}> */
	public array $rows = array();
	/** @var array<string,list<string>> */
	public array $rejected = array();
	public bool $settle_fails = false;
	/** @var Closure|null Se ejecuta justo antes de reclamar: simula a otro proceso que llega entre la lectura y la reserva. */
	public ?Closure $before_claim = null;

	/** @return array<string,Closure> */
	public function closures(): array {
		return array(
			'claim'    => function ( string $key, string $channel, string $token ): string {
				if ( null !== $this->before_claim ) {
					$hook = $this->before_claim;
					$this->before_claim = null;
					$hook();
				}
				$row = $this->rows[ $key ] ?? null;
				if ( null === $row || 'released' === $row['state'] ) {
					$this->rows[ $key ] = array(
						'channel' => $channel,
						'state'   => 'held',
						'token'   => $token,
					);
					return 'won';
				}
				return $row['state'];
			},
			'current'  => fn( string $key ): ?array => isset( $this->rows[ $key ] ) ? array(
				'channel' => $this->rows[ $key ]['channel'],
				'state'   => $this->rows[ $key ]['state'],
			) : null,
			'settle'   => function ( string $key, string $token, string $state ): bool {
				if ( $this->settle_fails ) {
					throw new RuntimeException( 'db' );
				}
				if ( ! isset( $this->rows[ $key ] ) || $this->rows[ $key ]['token'] !== $token || 'held' !== $this->rows[ $key ]['state'] ) {
					return false;
				}
				$this->rows[ $key ]['state'] = $state;
				return true;
			},
			'rejected' => fn( string $key ): array => $this->rejected[ $key ] ?? array(),
			'reject'   => function ( string $key, string $channel ): void {
				$this->rejected[ $key ][] = $channel;
			},
		);
	}
}

/** Mundo de un escenario. */
final class M11World {
	public M11Ledger $ledger;
	/** @var array<string,mixed> */
	public array $facts;
	/** @var list<string> Mensajes de WhatsApp entregados (texto). */
	public array $wa = array();
	/** @var list<array{to:string,subject:string,body:string,headers:array<int,string>}> */
	public array $mails = array();
	/** @var list<string> */
	public array $audit = array();
	public mixed $mail_answer = true;
	public bool $mail_throws  = false;
	public string $wa_answer  = 'sent';
	public bool $audit_fails  = false;
	/** @var list<Closure> Cambios de evidencia que se aplican en cada lectura sucesiva. */
	public array $script = array();
	public int $reads       = 0;

	public function __construct() {
		$this->ledger = new M11Ledger();
		$this->facts  = array(
			'withdrawn'           => false,
			'issue_open'          => false,
			'whatsapp_authorized' => true,
			'whatsapp_sendable'   => true,
			'email_authorized'    => true,
			'email_present'       => true,
		);
	}

	public function chooser(): ChooseChannel {
		return new ChooseChannel(
			$this->ledger->closures(),
			function (): array {
				++$this->reads;
				if ( isset( $this->script[ $this->reads ] ) ) {
					( $this->script[ $this->reads ] )( $this );
				}
				return $this->facts;
			},
			function ( string $campaign, string $person, string $channel, string $reason ): void {
				if ( $this->audit_fails ) {
					throw new RuntimeException( 'bitácora' );
				}
				$this->audit[] = $channel . '|' . $reason;
			}
		);
	}

	public function mailer(): CampaignMail {
		return new CampaignMail(
			new M11Copy(),
			function ( string $to, string $subject, string $body, array $headers ): mixed {
				if ( $this->mail_throws ) {
					throw new RuntimeException( 'smtp' );
				}
				$this->mails[] = compact( 'to', 'subject', 'body', 'headers' );
				return $this->mail_answer;
			}
		);
	}
}

/**
 * Corre el flujo completo del envío: elegir, enviar por el canal elegido y cerrar la reserva.
 *
 * @return array{choice:array<string,string>,outcome:string}
 */
function m11_run( M11World $w, ChooseChannel $chooser, string $person, string $to = 'clienta@tienda.test' ): array {
	$choice  = $chooser->choose( M11_CAMPAIGN, $person );
	$outcome = '-';
	if ( ChooseChannel::CHOSEN === $choice['status'] ) {
		if ( 'whatsapp' === $choice['channel'] ) {
			$outcome = $w->wa_answer;
			if ( 'sent' === $outcome ) {
				$w->wa[] = 'texto';
			}
		} else {
			$outcome = $w->mailer()->send( $to, 'Esta semana, 15% en tu rutina favorita. Responde BAJA para no recibir más.', M11_UNSUB )['outcome'];
		}
		$chooser->finish( M11_CAMPAIGN, $person, $outcome );
	}
	return array(
		'choice'  => $choice,
		'outcome' => $outcome,
	);
}

// ---------------------------------------------------------------- escenarios

function m11_normal(): void {
	// Con WhatsApp autorizado y utilizable sale por WhatsApp y nunca por correo.
	$w   = new M11World();
	$run = m11_run( $w, $w->chooser(), m11_person( 1 ) );
	m11_same( $run['choice']['channel'], 'whatsapp', 'WhatsApp primero' );
	m11_same( array( count( $w->wa ), count( $w->mails ) ), array( 1, 0 ), 'un solo mensaje, por WhatsApp' );
	$again = m11_run( $w, $w->chooser(), m11_person( 1 ) );
	m11_same( $again['choice']['status'], ChooseChannel::DONE, 'repetir no reenvía' );
	m11_same( array( count( $w->wa ), count( $w->mails ) ), array( 1, 0 ), 'sigue habiendo un solo mensaje' );

	// Sin autorización de WhatsApp y con la de correo: recibe el correo.
	$w                                = new M11World();
	$w->facts['whatsapp_authorized']  = false;
	$run                              = m11_run( $w, $w->chooser(), m11_person( 2 ) );
	m11_same( $run['choice']['channel'], 'email', 'correo de respaldo' );
	m11_same( $run['choice']['reason'], 'whatsapp_not_authorized', 'motivo del respaldo' );
	m11_same( array( count( $w->wa ), count( $w->mails ) ), array( 0, 1 ), 'un correo y ningún WhatsApp' );
	$mail = $w->mails[0];
	m11_same( $mail['to'], 'clienta@tienda.test', 'destino' );
	m11_same( $mail['subject'], 'Una novedad de BSC para ti', 'asunto de la plantilla' );
	m11_check( str_contains( $mail['body'], 'BAJA para no recibir más' ), 'lleva el texto de la campaña' );
	m11_check( str_contains( $mail['body'], 'darte de baja aquí: ' . M11_UNSUB ), 'el pie lleva el enlace de baja' );
	m11_check( in_array( 'List-Unsubscribe: <' . M11_UNSUB . '>', $mail['headers'], true ), 'cabecera List-Unsubscribe' );
	m11_check( in_array( 'Content-Type: text/plain; charset=UTF-8', $mail['headers'], true ), 'texto plano UTF-8' );
	m11_same( m11_run( $w, $w->chooser(), m11_person( 2 ) )['choice']['status'], ChooseChannel::DONE, 'repetir no reenvía el correo' );
	m11_same( count( $w->mails ), 1, 'un solo correo tras repetir' );

	// WhatsApp autorizado pero el canal no admite el envío: respaldo por correo.
	$w                              = new M11World();
	$w->facts['whatsapp_sendable']  = false;
	$run                            = m11_run( $w, $w->chooser(), m11_person( 3 ) );
	m11_same( array( $run['choice']['channel'], $run['choice']['reason'] ), array( 'email', 'whatsapp_unavailable' ), 'canal que no admite el envío' );
	m11_same( array( count( $w->wa ), count( $w->mails ) ), array( 0, 1 ), 'solo el correo' );
}

function m11_none(): void {
	$w                                = new M11World();
	$w->facts['whatsapp_authorized']  = false;
	$w->facts['email_authorized']     = false;
	$run                              = m11_run( $w, $w->chooser(), m11_person( 4 ) );
	m11_same( array( $run['choice']['status'], $run['choice']['reason'] ), array( ChooseChannel::NONE, 'no_authorization' ), 'sin ninguna autorización' );
	m11_same( array( count( $w->wa ), count( $w->mails ), count( $w->ledger->rows ) ), array( 0, 0, 0 ), 'no sale nada ni queda reserva' );
	m11_same( $w->audit, array( '|none:no_authorization' ), 'queda el motivo' );
	// Si la autorización llega después, se puede elegir (no se perdió el turno).
	$w->facts['email_authorized'] = true;
	m11_same( m11_run( $w, $w->chooser(), m11_person( 4 ) )['choice']['channel'], 'email', 'con la autorización llegada después sale por correo' );

	// Autorizada en correo pero sin dirección válida: no hay a dónde enviar.
	$w                                = new M11World();
	$w->facts['whatsapp_authorized']  = false;
	$w->facts['email_present']        = false;
	$run                              = m11_run( $w, $w->chooser(), m11_person( 5 ) );
	m11_same( array( $run['choice']['status'], $run['choice']['reason'] ), array( ChooseChannel::NONE, 'channel_blocked' ), 'correo autorizado sin dirección' );
	m11_same( count( $w->mails ), 0, 'sin dirección no hay correo' );

	// Correo no autorizado y WhatsApp no utilizable: no se escribe.
	$w                              = new M11World();
	$w->facts['whatsapp_sendable']  = false;
	$w->facts['email_authorized']   = false;
	$run                            = m11_run( $w, $w->chooser(), m11_person( 6 ) );
	m11_same( array( $run['choice']['status'], $run['choice']['reason'], count( $w->mails ) ), array( ChooseChannel::NONE, 'channel_blocked', 0 ), 'sin canal utilizable no sale' );

	// Una bitácora caída no cambia la decisión.
	$w              = new M11World();
	$w->audit_fails = true;
	$w->facts['whatsapp_authorized'] = false;
	$w->facts['email_authorized']    = false;
	m11_same( m11_run( $w, $w->chooser(), m11_person( 7 ) )['choice']['status'], ChooseChannel::NONE, 'bitácora caída, misma decisión' );
}

function m11_blocked(): void {
	foreach ( array(
		'withdrawn'  => 'withdrawn',
		'issue_open' => 'issue_open',
	) as $field => $reason ) {
		$w                  = new M11World(); // Ambos canales autorizados: la baja y la incidencia ganan igual.
		$w->facts[ $field ] = true;
		$run                = m11_run( $w, $w->chooser(), m11_person( 8 ) );
		m11_same( array( $run['choice']['status'], $run['choice']['reason'] ), array( ChooseChannel::NONE, $reason ), $field );
		m11_same( array( count( $w->wa ), count( $w->mails ), count( $w->ledger->rows ) ), array( 0, 0, 0 ), $field . ': nada sale ni se reserva' );
	}
	// Evidencia incompleta, no booleana o que lanza: error, nada sale.
	foreach ( array( 'withdrawn', 'issue_open', 'whatsapp_authorized', 'whatsapp_sendable', 'email_authorized', 'email_present' ) as $field ) {
		foreach ( array( 'missing', 'string', 'int' ) as $kind ) {
			$w = new M11World();
			if ( 'missing' === $kind ) {
				unset( $w->facts[ $field ] );
			} else {
				$w->facts[ $field ] = 'string' === $kind ? 'false' : 0;
			}
			$run = m11_run( $w, $w->chooser(), m11_person( 9 ) );
			m11_same( array( $run['choice']['status'], count( $w->wa ), count( $w->mails ) ), array( ChooseChannel::ERROR, 0, 0 ), $field . ' ' . $kind );
		}
	}
	$w                  = new M11World();
	$w->script[1]       = static function (): void {
		throw new RuntimeException( 'lectura' );
	};
	m11_same( m11_run( $w, $w->chooser(), m11_person( 9 ) )['choice']['status'], ChooseChannel::ERROR, 'lectura que lanza' );
	m11_same( count( $w->mails ), 0, 'lectura que lanza: sin correo' );
	// Referencias mal formadas.
	$w = new M11World();
	foreach ( array( array( 'corta', m11_person( 1 ) ), array( M11_CAMPAIGN, 'no-es-hex' ), array( M11_CAMPAIGN, '' ), array( "camp-respaldo-\n01", m11_person( 1 ) ) ) as $pair ) {
		m11_same( $w->chooser()->choose( $pair[0], $pair[1] )['status'], ChooseChannel::ERROR, 'referencia inválida' );
	}
	m11_same( $w->chooser()->finish( 'corta', 'x', 'sent' ), 'not_held', 'cerrar con referencia inválida' );
	// Libro incompleto.
	try {
		new ChooseChannel( array( 'claim' => static fn() => 'won' ), static fn(): array => array() );
		m11_check( false, 'un libro incompleto debe rechazarse' );
	} catch ( InvalidArgumentException $e ) {
		m11_same( $e->getMessage(), 'ledger_incomplete', 'libro incompleto' );
	}
}

function m11_one_channel(): void {
	// Salió por correo: aunque llegue la autorización de WhatsApp, no se escribe por WhatsApp.
	$w                                = new M11World();
	$w->facts['whatsapp_authorized']  = false;
	m11_run( $w, $w->chooser(), m11_person( 10 ) );
	$w->facts['whatsapp_authorized'] = true;
	$run                             = m11_run( $w, $w->chooser(), m11_person( 10 ) );
	m11_same( array( $run['choice']['status'], $run['choice']['channel'] ), array( ChooseChannel::DONE, 'email' ), 'sigue siendo el correo' );
	m11_same( array( count( $w->wa ), count( $w->mails ) ), array( 0, 1 ), 'un solo canal por campaña' );

	// WhatsApp falla con certeza: el reintento sale por correo, y una vez.
	$w            = new M11World();
	$w->wa_answer = 'failed';
	$first        = m11_run( $w, $w->chooser(), m11_person( 11 ) );
	m11_same( array( $first['choice']['channel'], $first['outcome'] ), array( 'whatsapp', 'failed' ), 'WhatsApp falló' );
	m11_same( count( $w->wa ), 0, 'WhatsApp no entregó' );
	$second = m11_run( $w, $w->chooser(), m11_person( 11 ) );
	m11_same( array( $second['choice']['channel'], $second['outcome'] ), array( 'email', 'sent' ), 'el reintento sale por correo' );
	m11_same( m11_run( $w, $w->chooser(), m11_person( 11 ) )['choice']['status'], ChooseChannel::DONE, 'y no se repite' );
	m11_same( array( count( $w->wa ), count( $w->mails ) ), array( 0, 1 ), 'un solo mensaje entregado' );

	// WhatsApp incierto: queda en conciliación, el correo no sale.
	$w            = new M11World();
	$w->wa_answer = 'ambiguous';
	m11_run( $w, $w->chooser(), m11_person( 12 ) );
	$retry = m11_run( $w, $w->chooser(), m11_person( 12 ) );
	m11_same( array( $retry['choice']['status'], count( $w->mails ) ), array( ChooseChannel::RECONCILE, 0 ), 'incierto no se reenvía por correo' );

	// Correo con fallo claro: se libera y el reintento por correo sale; con respuesta dudosa o excepción: conciliación.
	$w                                = new M11World();
	$w->facts['whatsapp_authorized']  = false;
	$w->mail_answer                   = 'failed';
	$first                            = m11_run( $w, $w->chooser(), m11_person( 13 ) );
	m11_same( $first['outcome'], 'failed', 'correo con fallo claro' );
	$w->mail_answer = true;
	m11_same( m11_run( $w, $w->chooser(), m11_person( 13 ) )['outcome'], 'sent', 'el reintento sale' );
	foreach ( array( 'maybe', null, false, 0 ) as $n => $answer ) {
		$w                               = new M11World();
		$w->facts['whatsapp_authorized'] = false;
		$w->mail_answer                  = $answer;
		$run                             = m11_run( $w, $w->chooser(), m11_person( 14 + $n ) );
		m11_same( $run['outcome'], 'ambiguous', 'respuesta dudosa del transporte' );
		m11_same( m11_run( $w, $w->chooser(), m11_person( 14 + $n ) )['choice']['status'], ChooseChannel::RECONCILE, 'conciliación tras respuesta dudosa' );
		m11_same( count( $w->mails ), 1, 'no se reenvía tras respuesta dudosa' );
	}
	$w                               = new M11World();
	$w->facts['whatsapp_authorized'] = false;
	$w->mail_throws                  = true;
	m11_same( m11_run( $w, $w->chooser(), m11_person( 20 ) )['outcome'], 'ambiguous', 'transporte que lanza es incierto' );
	m11_same( m11_run( $w, $w->chooser(), m11_person( 20 ) )['choice']['status'], ChooseChannel::RECONCILE, 'y no se reenvía' );

	// Personas y campañas independientes.
	$w    = new M11World();
	$ch   = $w->chooser();
	m11_run( $w, $ch, m11_person( 21 ) );
	m11_same( $ch->choose( M11_CAMPAIGN, m11_person( 22 ) )['status'], ChooseChannel::CHOSEN, 'otra persona elige aparte' );
	$ch->finish( M11_CAMPAIGN, m11_person( 22 ), 'sent' );
	m11_same( $ch->choose( 'camp-otra-0002', m11_person( 21 ) )['status'], ChooseChannel::CHOSEN, 'otra campaña elige aparte' );
}

function m11_race(): void {
	// Dos procesos: solo uno elige; el otro cede y, cuando el primero termina, ve que ya salió.
	$w = new M11World();
	$a = $w->chooser();
	$b = $w->chooser();
	m11_same( $a->choose( M11_CAMPAIGN, m11_person( 30 ) )['status'], ChooseChannel::CHOSEN, 'A gana' );
	$lost = $b->choose( M11_CAMPAIGN, m11_person( 30 ) );
	m11_same( array( $lost['status'], $lost['channel'] ), array( ChooseChannel::BUSY, 'whatsapp' ), 'B cede' );
	m11_same( $b->finish( M11_CAMPAIGN, m11_person( 30 ), 'sent' ), 'not_held', 'B no puede cerrar lo que no tiene' );
	m11_same( $a->finish( M11_CAMPAIGN, m11_person( 30 ), 'sent' ), 'sent', 'A cierra' );
	m11_same( $b->choose( M11_CAMPAIGN, m11_person( 30 ) )['status'], ChooseChannel::DONE, 'B ve que ya salió' );
	m11_same( $a->finish( M11_CAMPAIGN, m11_person( 30 ), 'sent' ), 'not_held', 'cerrar dos veces no cuenta dos' );

	// Una fila liberada vuelve a poder elegirse; una en conciliación no.
	$w = new M11World();
	$a = $w->chooser();
	$a->choose( M11_CAMPAIGN, m11_person( 31 ) );
	m11_same( $a->finish( M11_CAMPAIGN, m11_person( 31 ), 'aborted' ), 'released', 'abandonar libera' );
	m11_same( $w->chooser()->choose( M11_CAMPAIGN, m11_person( 31 ) )['channel'], 'whatsapp', 'abandonar no descarta el canal' );
	$w = new M11World();
	$a = $w->chooser();
	$a->choose( M11_CAMPAIGN, m11_person( 32 ) );
	m11_same( $a->finish( M11_CAMPAIGN, m11_person( 32 ), 'ambiguous' ), 'reconcile', 'incierto concilia' );
	m11_same( $w->chooser()->choose( M11_CAMPAIGN, m11_person( 32 ) )['status'], ChooseChannel::RECONCILE, 'conciliación bloquea' );

	// Otro proceso reserva entre la lectura y el reclamo: este cede aunque la lectura decía que estaba libre.
	$w = new M11World();
	$a = $w->chooser();
	$b = $w->chooser();
	$w->ledger->before_claim = static function () use ( $a ): void {
		$a->choose( M11_CAMPAIGN, m11_person( 36 ) );
	};
	$lost = $b->choose( M11_CAMPAIGN, m11_person( 36 ) );
	m11_same( $lost['status'], ChooseChannel::BUSY, 'perder el reclamo cede' );
	m11_same( $b->finish( M11_CAMPAIGN, m11_person( 36 ), 'sent' ), 'not_held', 'quien perdió no cierra' );
	m11_same( $a->finish( M11_CAMPAIGN, m11_person( 36 ), 'sent' ), 'sent', 'quien ganó cierra' );

	// Una baja que llega entre la primera lectura y la reserva gana, y libera.
	$w            = new M11World();
	$w->script[2] = static function ( M11World $x ): void {
		$x->facts['withdrawn'] = true;
	};
	$run          = m11_run( $w, $w->chooser(), m11_person( 33 ) );
	m11_same( array( $run['choice']['status'], $run['choice']['reason'] ), array( ChooseChannel::NONE, 'withdrawn' ), 'baja en medio' );
	m11_same( array( count( $w->wa ), count( $w->mails ) ), array( 0, 0 ), 'baja en medio: nada sale' );
	m11_same( array_values( array_map( static fn( $r ) => $r['state'], $w->ledger->rows ) ), array( 'released' ), 'baja en medio: la reserva queda liberada' );

	// Si cambia el canal utilizable en medio, no se envía por uno que no se evaluó.
	$w            = new M11World();
	$w->script[2] = static function ( M11World $x ): void {
		$x->facts['whatsapp_sendable'] = false;
	};
	$run          = m11_run( $w, $w->chooser(), m11_person( 34 ) );
	m11_same( array( $run['choice']['status'], $run['choice']['reason'], count( $w->wa ) ), array( ChooseChannel::NONE, 'changed', 0 ), 'canal que cambia en medio' );

	// Un libro que falla al cerrar deja la reserva abierta (conciliación), no la libera a ciegas.
	$w                    = new M11World();
	$a                    = $w->chooser();
	$a->choose( M11_CAMPAIGN, m11_person( 35 ) );
	$w->ledger->settle_fails = true;
	m11_same( $a->finish( M11_CAMPAIGN, m11_person( 35 ), 'sent' ), 'reconcile', 'cierre que falla' );
	m11_same( array_values( array_map( static fn( $r ) => $r['state'], $w->ledger->rows ) ), array( 'held' ), 'queda abierta' );
	m11_same( $w->chooser()->choose( M11_CAMPAIGN, m11_person( 35 ) )['status'], ChooseChannel::BUSY, 'abierta bloquea a otros' );
}

function m11_mail_safety(): void {
	$ok = 'Esta semana, 15% en tu rutina. Responde BAJA para no recibir más.';
	$w  = new M11World();
	$m  = $w->mailer();
	foreach ( array(
		'dirección con salto' => array( "a@b.test\r\nBcc: x@y.test", $ok, M11_UNSUB, '', 'invalid_address' ),
		'dirección con coma'  => array( 'a@b.test,c@d.test', $ok, M11_UNSUB, '', 'invalid_address' ),
		'dirección inválida'  => array( 'no-es-correo', $ok, M11_UNSUB, '', 'invalid_address' ),
		'dirección vacía'     => array( '', $ok, M11_UNSUB, '', 'invalid_address' ),
		'texto vacío'         => array( 'a@b.test', '  ', M11_UNSUB, '', 'invalid_body' ),
		'texto con etiqueta'  => array( 'a@b.test', 'hola <b>tú</b>', M11_UNSUB, '', 'invalid_body' ),
		'texto con control'   => array( 'a@b.test', "hola\x00", M11_UNSUB, '', 'invalid_body' ),
		'texto largo'         => array( 'a@b.test', str_repeat( 'a', 1001 ), M11_UNSUB, '', 'invalid_body' ),
		'baja sin https'      => array( 'a@b.test', $ok, 'http://tienda.test/baja/1', '', 'invalid_unsubscribe' ),
		'baja con espacio'    => array( 'a@b.test', $ok, 'https://tienda.test/baja 1', '', 'invalid_unsubscribe' ),
		'baja con comilla'    => array( 'a@b.test', $ok, 'https://tienda.test/baja/1"x', '', 'invalid_unsubscribe' ),
		'baja vacía'          => array( 'a@b.test', $ok, '', '', 'invalid_unsubscribe' ),
		'asunto con salto'    => array( 'a@b.test', $ok, M11_UNSUB, "Hola\r\nBcc: x@y.test", 'invalid_subject' ),
		'asunto largo'        => array( 'a@b.test', $ok, M11_UNSUB, str_repeat( 'a', 151 ), 'invalid_subject' ),
	) as $name => $case ) {
		$r = $m->send( $case[0], $case[1], $case[2], $case[3] );
		m11_same( array( $r['outcome'], $r['reason'] ), array( 'failed', $case[4] ), $name );
	}
	m11_same( count( $w->mails ), 0, 'los datos malos nunca llegan al transporte' );
	// Plantilla rota: falla sin enviar.
	M11Copy::$broken = true;
	$r               = $w->mailer()->send( 'a@b.test', $ok, M11_UNSUB );
	M11Copy::$broken = false;
	m11_same( array( $r['outcome'], $r['reason'], count( $w->mails ) ), array( 'failed', 'template_unavailable', 0 ), 'plantilla no disponible' );
	// Plantilla con un marcador de más: la composición lo rechaza y no sale.
	M11Copy::$markers = array();
	$r                = $w->mailer()->send( 'a@b.test', $ok, M11_UNSUB );
	M11Copy::$markers = array( 'url' );
	m11_same( array( $r['outcome'], count( $w->mails ) ), array( 'failed', 0 ), 'marcador no autorizado' );
	// Asunto propio válido.
	$r = $w->mailer()->send( 'a@b.test', $ok, M11_UNSUB, 'Tu cupón de la semana' );
	m11_same( array( $r['outcome'], $w->mails[0]['subject'] ), array( 'sent', 'Tu cupón de la semana' ), 'asunto propio' );
	// Un cuerpo de 1000 caracteres cabe; el pie no lo recorta.
	$w2 = new M11World();
	$r2 = $w2->mailer()->send( 'a@b.test', str_repeat( 'a', 1000 ), M11_UNSUB );
	m11_same( $r2['outcome'], 'sent', 'cuerpo de 1000 caracteres' );
	m11_check( str_ends_with( $w2->mails[0]['body'], M11_UNSUB ), 'el pie siempre va al final' );
}

function m11_contract(): void {
	$root  = dirname( __DIR__, 2 );
	$strip = static function ( string $code ): string {
		$out = '';
		foreach ( token_get_all( $code ) as $t ) {
			$out .= is_array( $t ) && in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? '' : ( is_array( $t ) ? $t[1] : $t );
		}
		return $out;
	};
	foreach ( array( '/src/Application/Outreach/ChooseChannel.php', '/src/Infrastructure/Notify/CampaignMail.php' ) as $file ) {
		$src = $strip( (string) file_get_contents( $root . $file ) );
		foreach ( array( 'wp_mail', 'wpdb', 'mail(', 'get_option', 'update_option', 'file_put_contents', 'curl_', 'wp_remote', 'fopen' ) as $needle ) {
			m11_check( ! str_contains( $src, $needle ), $file . ' no usa ' . $needle );
		}
	}
	$choose = $strip( (string) file_get_contents( $root . '/src/Application/Outreach/ChooseChannel.php' ) );
	m11_check( ! str_contains( $choose, 'Infrastructure' ), 'la aplicación no conoce la infraestructura' );
	// La plantilla tiene las dos secciones y solo el marcador `url`.
	$tpl = (string) file_get_contents( $root . '/messages/es_CO/campaign-mail.md' );
	preg_match_all( '/^@@[ \t]+([a-z_]+)[ \t]*$/m', $tpl, $sections );
	m11_same( $sections[1], array( 'subject', 'footer' ), 'secciones de la plantilla' );
	preg_match_all( '/\{\{([a-z_]+)\}\}/', $tpl, $markers );
	m11_same( array_values( array_unique( $markers[1] ) ), array( 'url' ), 'marcadores de la plantilla' );
	m11_check( ! str_contains( $tpl, '<' ) && ! str_contains( $tpl, '>' ), 'plantilla sin etiquetas' );
	m11_check( ! str_contains( strtolower( $tpl ), 'descuento' ) && ! str_contains( $tpl, '%' ), 'la plantilla no promete nada' );
	// No hay conexión todavía.
	$module = (string) file_get_contents( $root . '/src/Module.php' );
	m11_check( ! str_contains( $module, 'ChooseChannel' ) && ! str_contains( $module, 'CampaignMail' ), 'aún no conectado en Module' );
}

function m11_residue(): void {
	$w = new M11World();
	m11_same( array( $w->ledger->rows, $w->ledger->rejected, $w->wa, $w->mails, $w->audit ), array( array(), array(), array(), array(), array() ), 'el mundo arranca vacío' );
}

// ---------------------------------------------------------------- ejecución

$scenarios = array(
	'normal'      => 'm11_normal',
	'none'        => 'm11_none',
	'blocked'     => 'm11_blocked',
	'one_channel' => 'm11_one_channel',
	'race'        => 'm11_race',
	'mail_safety' => 'm11_mail_safety',
	'contract'    => 'm11_contract',
	'residue'     => 'm11_residue',
);

try {
	foreach ( array( $scenarios, array_reverse( $scenarios, true ) ) as $order ) {
		foreach ( $order as $fn ) {
			M11Copy::$broken  = false;
			M11Copy::$markers = array( 'url' );
			$fn();
		}
	}
	echo "MKT11 OK\n";
} catch ( Throwable $e ) {
	fwrite( STDERR, $e->getMessage() . ' (' . basename( $e->getFile() ) . ':' . $e->getLine() . ")\n" );
	exit( 1 );
}
