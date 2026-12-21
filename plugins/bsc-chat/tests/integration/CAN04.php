<?php
/**
 * Continuidad Web a WhatsApp con verificación (CAN04).
 *
 * Camino completo en memoria con las clases reales (`ContinueOnWhatsApp`, `LinkThreads`, `WooSessionCart`) y dobles de
 * almacén: la visitante pide el enlace, el código viaja en el texto de `wa.me`, se canjea desde WhatsApp, el vínculo se
 * comprueba y solo entonces se entrega el resumen. Cubre duplicados, vencimiento, reutilización, otra persona con el mismo
 * número, otra cuenta y la pérdida de conexión a mitad. Sin red, sin base de datos y con datos inventados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Inbox\LinkThreads;
use BSC\Chat\Application\Web\ContinueOnWhatsApp;
use BSC\Chat\Admin\PrivacyEraser;
use BSC\Chat\Admin\PrivacyExporter;
use BSC\Chat\Infrastructure\Web\ContactVault;
use BSC\Chat\Infrastructure\Web\HandoffVault;
use BSC\Chat\Application\Web\RecordHandoffSummary;
use BSC\Chat\Application\Web\WhatsAppNumber;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Infrastructure\Db\AuditStore;
use BSC\Chat\Infrastructure\Db\ChatStore;
use BSC\Chat\Infrastructure\Db\InboxReader;
use BSC\Chat\Infrastructure\Db\UnitOfWork;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\ThreadLink;
use BSC\Chat\Infrastructure\Web\WooSessionCart;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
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

/**
 * Verifica una condición.
 *
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico.
 * @throws RuntimeException Si falla.
 */
function k4_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Instante UTC.
 *
 * @param string $text Fecha y hora UTC.
 */
function k4_at( string $text ): DateTimeImmutable {
	return new DateTimeImmutable( $text, new DateTimeZone( 'UTC' ) );
}

/** Catálogo mínimo de `web-offline`. */
final class K4Copy implements ReplyComposer {
	/**
	 * Compone el texto.
	 *
	 * @param string                $template Clave.
	 * @param array<string, string> $variables Valores.
	 */
	public function render( string $template, array $variables = array() ): string {
		return "## whatsapp_offer\nSeguir por WhatsApp\n## whatsapp_text_plain\nHola\n## whatsapp_text\nHola, vengo de la web. Referencia: "
			. ( $variables['code'] ?? '' ) . "\n## no_number\nSin número\n## session_expired\nVencida\n## rate_limited\nLímite\n## unavailable\nNo disponible\n";
	}
}

/**
 * Almacén de códigos y resúmenes en memoria, con el contrato de WEB04 y CAN04. Solo guarda la huella del código.
 */
final class K4Vault {
	/** @var array<string,array{sid:string,expires:int,used:?int}> */
	public array $codes = array();
	/** @var array<string,array{json:string,expires:int}> */
	public array $summaries = array();
	/** @var array<int,string> */
	public array $failures = array();
	/** @var array<int,string> */
	public array $log = array();

	/** @return array<string,callable> */
	public function ops(): array {
		return array(
			'issue'         => $this->issue( ... ),
			'redeem'        => $this->redeem( ... ),
			'erase_session' => $this->erase_session( ... ),
			'purge'         => $this->purge( ... ),
			'keep'          => $this->keep( ... ),
			'take'          => $this->take( ... ),
		);
	}

	/**
	 * Falla la próxima llamada a esa operación (pérdida de conexión).
	 *
	 * @param string $op Operación.
	 */
	public function fail_next( string $op ): void {
		$this->failures[] = $op;
	}

	/**
	 * Lanza si la operación estaba marcada.
	 *
	 * @param string $op Operación.
	 */
	private function gate( string $op ): void {
		$this->log[] = $op;
		$at          = array_search( $op, $this->failures, true );
		if ( false !== $at ) {
			unset( $this->failures[ $at ] );
			throw new RuntimeException( 'connection_lost' );
		}
	}

	private static function fp( string $code ): string {
		return hash_hmac( 'sha256', $code, 'k4-clave' );
	}

	public function issue( string $sid, string $code, DateTimeImmutable $expires ): void {
		$this->gate( 'issue' );
		$this->erase_session( $sid );
		$this->codes[ self::fp( $code ) ] = array(
			'sid'     => $sid,
			'expires' => $expires->getTimestamp(),
			'used'    => null,
		);
	}

	public function redeem( string $code, DateTimeImmutable $now ): ?string {
		$this->gate( 'redeem' );
		$key = self::fp( $code );
		$row = $this->codes[ $key ] ?? null;
		if ( null === $row || null !== $row['used'] || $row['expires'] <= $now->getTimestamp() ) {
			return null;
		}
		$this->codes[ $key ]['used'] = $now->getTimestamp();
		return $row['sid'];
	}

	public function erase_session( string $sid ): int {
		$this->log[] = 'erase_session';
		$gone        = 0;
		foreach ( $this->codes as $key => $row ) {
			if ( $row['sid'] === $sid ) {
				unset( $this->codes[ $key ] );
				++$gone;
			}
		}
		unset( $this->summaries[ $sid ] );
		return $gone;
	}

	public function purge( DateTimeImmutable $now, int $limit ): int {
		$gone = 0;
		foreach ( $this->codes as $key => $row ) {
			if ( ( $row['expires'] <= $now->getTimestamp() || null !== $row['used'] ) && $gone < $limit ) {
				unset( $this->codes[ $key ], $this->summaries[ $row['sid'] ] );
				++$gone;
			}
		}
		return $gone;
	}

	public function keep( string $sid, string $json, DateTimeImmutable $expires ): void {
		$this->gate( 'keep' );
		unset( $this->summaries[ $sid ] );
		if ( '' !== $json ) {
			$this->summaries[ $sid ] = array(
				'json'    => $json,
				'expires' => $expires->getTimestamp(),
			);
		}
	}

	public function take( string $sid, DateTimeImmutable $now ): ?string {
		$this->gate( 'take' );
		$row = $this->summaries[ $sid ] ?? null;
		unset( $this->summaries[ $sid ] );
		return null !== $row && $row['expires'] > $now->getTimestamp() ? $row['json'] : null;
	}
}

/** Almacén de vínculos y de intentos fallidos en memoria, con el contrato de `LinkThreads`. */
final class K4Links {
	/** @var array<string,ThreadLink> */
	public array $links = array();
	/** @var array<string,array{sender:string,at:int,ok:bool}> */
	public array $attempts = array();
	public bool $down      = false;

	/** @return array<string,callable> */
	public function ops(): array {
		return array(
			'link'   => $this->link( ... ),
			'active' => $this->active( ... ),
			'find'   => fn( string $id ): ?ThreadLink => $this->links[ $id ] ?? null,
			'revoke' => fn(): bool => false,
			'erase'  => fn(): int => 0,
			'reserve' => $this->reserve( ... ),
			'settle'  => $this->settle( ... ),
			'purge'   => fn(): int => 0,
		);
	}

	public function link( ThreadLink $link ): string {
		if ( $this->down ) {
			throw new RuntimeException( 'connection_lost' );
		}
		foreach ( $this->links as $one ) {
			if ( $one->thread_a === $link->thread_a && $one->thread_b === $link->thread_b ) {
				return $one->is_active() ? 'exists' : 'revoked';
			}
		}
		$this->links[ $link->id ] = $link;
		return 'created';
	}

	/** @return list<ThreadLink> */
	public function active( string $thread ): array {
		return array_values( array_filter( $this->links, static fn( ThreadLink $l ): bool => $l->is_active() && $l->involves( $thread ) ) );
	}

	public function reserve( string $sender, DateTimeImmutable $now, int $window, int $max ): ?string {
		$id                    = bin2hex( random_bytes( 8 ) );
		$this->attempts[ $id ] = array(
			'sender' => $sender,
			'at'     => $now->getTimestamp(),
			'ok'     => false,
		);
		$count                 = count( array_filter( $this->attempts, static fn( array $a ): bool => $a['sender'] === $sender && $a['at'] > $now->getTimestamp() - $window ) );
		if ( $count > $max ) {
			unset( $this->attempts[ $id ] );
			return null;
		}
		return $id;
	}

	public function settle( string $attempt, bool $ok ): void {
		if ( $ok ) {
			unset( $this->attempts[ $attempt ] );
		}
	}
}

/**
 * Escenario completo: dos sesiones web, hilos y remitentes de WhatsApp.
 */
final class K4World {
	public FixedClock $clock;
	public K4Vault $vault;
	public K4Links $store;
	public ContinueOnWhatsApp $codes;
	public LinkThreads $links;
	public bool $enabled     = true;
	public bool $alive       = true;
	public bool $allowed     = true;
	public ?string $number   = '300 555 0100';
	/** @var array<string,string> */
	public array $thread_of = array();
	/** @var array<string,string> Teléfono dejado en el chat web por hilo. */
	public array $left_phone = array();
	/** @var array<string,array<string,mixed>> */
	public array $web_context = array();
	/** @var array<string,Identity> */
	public array $identities = array();
	/** @var array<int,string> */
	public array $audit = array();

	public function __construct() {
		$this->clock = new FixedClock( k4_at( '2026-12-21T15:00:00' ) );
		$this->vault = new K4Vault();
		$this->store = new K4Links();
		$this->codes = new ContinueOnWhatsApp(
			$this->clock,
			new K4Copy(),
			$this->vault->ops(),
			fn(): bool => $this->enabled,
			fn(): ?string => $this->number,
			fn(): bool => $this->alive,
			fn(): bool => $this->allowed
		);
		$this->links = new LinkThreads(
			$this->clock,
			$this->codes,
			$this->store->ops(),
			fn( string $sid ): ?string => $this->thread_of[ $sid ] ?? null,
			fn( string $thread ): ?Identity => $this->identities[ $thread ] ?? null,
			fn( string $thread ): ?array => $this->web_context[ $thread ] ?? null,
			fn(): array => array(),
			fn( string $thread ): ?string => $this->left_phone[ $thread ] ?? null,
			function ( string $action, int $actor, string $ref ): void {
				$this->audit[] = $action . ':' . $ref;
			}
		);
	}

	/** Sesión web con su hilo. */
	public function visitor( string $name, ?int $customer = null, ?string $phone = '+573001112233' ): string {
		$sid                          = md5( 'k4-sid-' . $name );
		$this->thread_of[ $sid ]      = 'web-' . $name;
		$this->identities[ 'web-' . $name ] = new Identity( 'web', 'store', $sid, null, null, null );
		if ( null !== $phone ) {
			$this->left_phone[ 'web-' . $name ] = $phone;
		}
		if ( null !== $customer ) {
			$this->web_context[ 'web-' . $name ] = array(
				'customer_signed_in' => true,
				'customer_id'        => $customer,
			);
		}
		return $sid;
	}

	/**
	 * Remitente de WhatsApp y su hilo.
	 *
	 * @param string   $name Etiqueta del hilo.
	 * @param string   $wa_id Número canónico (solo dígitos).
	 * @param int|null $customer Cliente verificado, si lo hay.
	 */
	public function sender( string $name, string $wa_id, ?int $customer = null ): Identity {
		$identity = new Identity( 'whatsapp', 'wa-acc', $wa_id, $customer, null === $customer ? null : k4_at( '2026-12-01T00:00:00' ), null );
		$this->identities[ 'wa-' . $name ] = $identity;
		return $identity;
	}

	/** Cantidad de vínculos activos. */
	public function linked(): int {
		return count( array_filter( $this->store->links, static fn( ThreadLink $l ): bool => $l->is_active() ) );
	}

	/**
	 * La clienta toca el enlace, WhatsApp abre y ella envía el mensaje; el webhook lo canjea y entrega el resumen.
	 *
	 * @param string   $url Enlace `wa.me` que recibió la visitante.
	 * @param string   $thread Hilo de WhatsApp.
	 * @param Identity $who Remitente.
	 * @return array{result:array<string,mixed>,handoff:?array<string,mixed>}
	 */
	public function send_from_whatsapp( string $url, string $thread, Identity $who ): array {
		parse_str( (string) parse_url( $url, PHP_URL_QUERY ), $query );
		return $this->deliver( $thread, $who, (string) ( $query['text'] ?? '' ) );
	}

	/**
	 * Camino del webhook: `from_whatsapp` y después `claim_summary` con su resultado.
	 *
	 * @param string   $thread Hilo de WhatsApp.
	 * @param Identity $who Remitente.
	 * @param string   $text Mensaje.
	 * @return array{result:array<string,mixed>,handoff:?array<string,mixed>}
	 */
	public function deliver( string $thread, Identity $who, string $text ): array {
		$result = $this->links->from_whatsapp( $thread, $who, $text );
		return array(
			'result'  => $result,
			'handoff' => $this->codes->claim_summary( $result ),
		);
	}
}

/** Bolsa con datos que no deben salir. */
function k4_cart(): array {
	return array(
		array(
			'product_id'   => 41,
			'variation_id' => 77,
			'variant_key'  => 'tono-rosa',
			'quantity'     => 2,
			'label'        => 'Sérum de ensayo 30 ml',
			'note'         => 'Dejar con portería, apto 502',
			'address'      => 'Calle 1 # 2-3',
			'payment_token' => str_repeat( 'a1', 32 ),
			'phone'        => '3001234567',
		),
		array(
			'product_id' => 52,
			'quantity'   => 1,
			'label'      => 'Crema de ensayo',
		),
	);
}

const K4_SUBJECT = 'Sérum de ensayo';

/** Cadena con todo lo que una clienta puede haber escrito y que nunca debe ir en el enlace. */
function k4_secrets(): array {
	return array( 'Dejar con portería', 'Calle 1', 'a1a1a1a1', '3001234567', 'Sérum', 'Crema', 'tono-rosa', 'web-', md5( 'k4-sid-ana' ), 'store' );
}

// ------------------------------------------------------------------ reglas puras

/** El resumen se copia por lista blanca. */
function k4_summary_rules(): void {
	$summary = ContinueOnWhatsApp::summarize( k4_cart(), K4_SUBJECT );
	k4_check( null !== $summary && 1 === $summary['v'] && K4_SUBJECT === $summary['subject'], 'Asunto conservado.' );
	k4_check(
		array(
			array( 'id' => 41, 'qty' => 2, 'label' => 'Sérum de ensayo 30 ml' ),
			array( 'id' => 52, 'qty' => 1, 'label' => 'Crema de ensayo' ),
		) === $summary['items'],
		'Solo producto, cantidad y nombre: ' . json_encode( $summary['items'] )
	);
	$json = (string) json_encode( $summary );
	foreach ( array( 'portería', 'Calle 1', 'a1a1a1a1', '3001234567', 'tono-rosa', 'variation', 'payment', 'note', 'address', 'phone' ) as $leak ) {
		k4_check( ! str_contains( $json, $leak ), "El resumen no lleva «{$leak}»." );
	}
	k4_check( null === ContinueOnWhatsApp::summarize( array(), null ) && null === ContinueOnWhatsApp::summarize( array(), '  ' ), 'Sin nada, sin resumen.' );
	k4_check( null === ContinueOnWhatsApp::summarize( array( array( 'product_id' => 0, 'quantity' => 1 ), array( 'product_id' => 3, 'quantity' => 0 ), 'x', array( 'product_id' => '3', 'quantity' => 1 ) ), null ), 'Líneas inválidas se descartan.' );
	$many = array();
	for ( $i = 1; $i <= 30; ++$i ) {
		$many[] = array( 'product_id' => $i, 'quantity' => 500, 'label' => "P{$i}" );
	}
	$capped = ContinueOnWhatsApp::summarize( $many, null );
	k4_check( ContinueOnWhatsApp::SUMMARY_ITEMS === count( $capped['items'] ) && 99 === $capped['items'][0]['qty'], 'Tope de líneas y de cantidad.' );
	// Texto con datos personales o marcado: se descarta ese texto, no el producto.
	$dirty = ContinueOnWhatsApp::summarize(
		array(
			array( 'product_id' => 9, 'quantity' => 1, 'label' => 'Para ana@example.invalid' ),
			array( 'product_id' => 10, 'quantity' => 1, 'label' => 'Llamar al 300 123 4567' ),
			array( 'product_id' => 11, 'quantity' => 1, 'label' => '<b>negrita</b>' ),
			array( 'product_id' => 12, 'quantity' => 1, 'label' => 'https://example.invalid/x' ),
			array( 'product_id' => 13, 'quantity' => 1, 'label' => "Línea\u{200B}\n con   control" ),
		),
		'ana@example.invalid'
	);
	k4_check( null === $dirty['subject'], 'Asunto con correo descartado.' );
	k4_check( array( '', '', '', '', 'Línea con control' ) === array_column( $dirty['items'], 'label' ), 'Etiquetas sucias: ' . json_encode( array_column( $dirty['items'], 'label' ) ) );
	$long = ContinueOnWhatsApp::summarize( array(), str_repeat( 'á', 200 ) );
	k4_check( ContinueOnWhatsApp::SUMMARY_TEXT === mb_strlen( (string) $long['subject'], 'UTF-8' ), 'Asunto recortado.' );
	echo "CAN04 reglas: resumen por lista blanca.\n";
}

/** La clase no puede enviar nada: sus dependencias son el reloj y el catálogo, y su código no llama a ningún emisor. */
function k4_no_outbound(): void {
	$params = ( new ReflectionClass( ContinueOnWhatsApp::class ) )->getConstructor()->getParameters();
	$types  = array();
	foreach ( $params as $param ) {
		$type    = $param->getType();
		$types[] = $type instanceof ReflectionNamedType ? $type->getName() : 'mixed';
	}
	k4_check( array( 'BSC\\Chat\\Ports\\Clock', 'BSC\\Chat\\Ports\\ReplyComposer', 'array', 'callable', 'callable', 'callable', 'callable' ) === $types, 'Sin puerto de salida: ' . implode( ',', $types ) );
	$source = (string) file_get_contents( __DIR__ . '/../../src/Application/Web/ContinueOnWhatsApp.php' );
	$code   = (string) preg_replace( '#/\*.*?\*/#s', '', $source );
	foreach ( array( 'Outbound', 'DeliverMessage', 'send_message', 'MessageDelivery', 'wp_remote', 'curl_' ) as $word ) {
		k4_check( ! str_contains( $code, $word ), "La clase no usa «{$word}»." );
	}
	echo "CAN04 sin envío propio: la clienta abre la ventana.\n";
}

// ------------------------------------------------------------------ camino completo

/** Enlace móvil: conserva bolsa y asunto sin ponerlos en el enlace. */
function k4_happy(): void {
	$w   = new K4World();
	$sid = $w->visitor( 'ana' );
	$res = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	k4_check( 'ok' === $res['status'] && 3600 === $res['expires_in'], 'Enlace emitido: ' . json_encode( $res ) );
	$url = (string) $res['url'];
	k4_check( 1 === preg_match( '#^https://wa\.me/573005550100\?text=[A-Za-z0-9%._~-]+$#D', $url ), 'Forma exacta de wa.me: ' . $url );
	$query = (string) parse_url( $url, PHP_URL_QUERY );
	parse_str( $query, $parts );
	k4_check( array( 'text' ) === array_keys( $parts ), 'Un solo parámetro.' );
	$text = (string) $parts['text'];
	k4_check( 1 === preg_match( '/Referencia: ([A-HJ-NP-Z2-9]{8})$/D', $text, $found ), 'El texto lleva el código: ' . $text );
	foreach ( k4_secrets() as $secret ) {
		k4_check( ! str_contains( rawurldecode( $url ) . $url, $secret ), "El enlace no lleva «{$secret}»." );
	}
	k4_check( ! str_contains( json_encode( $w->vault->codes ), $found[1] ), 'El almacén guarda la huella, no el código.' );
	k4_check( 1 === count( $w->vault->summaries ) && isset( $w->vault->summaries[ $sid ] ), 'Resumen guardado aparte, por sesión.' );

	// La clienta toca el enlace y escribe: eso abre la ventana. Se verifica, se vincula y se entrega.
	$who  = $w->sender( 'ana', '573001112233' );
	$got  = $w->send_from_whatsapp( $url, 'wa-ana', $who );
	k4_check( 'linked' === $got['result']['status'] && 1 === $w->linked(), 'Vinculado: ' . json_encode( $got['result'] ) );
	k4_check( null !== $got['handoff'] && $sid === $got['handoff']['sid'], 'Entrega con la sesión.' );
	$items = $got['handoff']['summary']['items'];
	k4_check( array( 41, 52 ) === array_column( $items, 'id' ) && array( 2, 1 ) === array_column( $items, 'qty' ) && K4_SUBJECT === $got['handoff']['summary']['subject'], 'Productos y asunto conservados.' );
	$flat = (string) json_encode( $got['handoff'] );
	foreach ( array( 'portería', 'Calle 1', 'a1a1a1a1', '3001234567', 'payment', 'note', 'address' ) as $leak ) {
		k4_check( ! str_contains( $flat, $leak ), "El traspaso no lleva «{$leak}»." );
	}
	k4_check( array() === $w->vault->summaries, 'El resumen se entrega una sola vez.' );
	k4_check( null === $w->codes->claim_summary( $got['result'] ), 'No se puede reclamar dos veces.' );
	k4_check( array( 'link_code:' . array_key_first( $w->store->links ) ) === $w->audit, 'Auditoría sin datos personales.' );

	// Sin código: solo conversación y texto genérico; no se emite nada.
	$plain = $w->codes->link( $sid, false, k4_cart(), K4_SUBJECT );
	k4_check( 'ok' === $plain['status'] && null === $plain['expires_in'] && str_ends_with( (string) $plain['url'], '?text=Hola' ), 'Sin código el enlace es genérico.' );
	echo "CAN04 camino completo: bolsa y asunto sin datos en el enlace.\n";
}

/** Duplicados, vencimiento y reutilización. */
function k4_lifecycle(): void {
	// Duplicado: un código nuevo reemplaza al anterior y a su resumen.
	$w   = new K4World();
	$sid = $w->visitor( 'ana' );
	$one = $w->codes->link( $sid, true, array( array( 'product_id' => 1, 'quantity' => 1, 'label' => 'Uno' ) ), 'Uno' );
	$two = $w->codes->link( $sid, true, array( array( 'product_id' => 2, 'quantity' => 3, 'label' => 'Dos' ) ), 'Dos' );
	k4_check( 1 === count( $w->vault->codes ) && 1 === count( $w->vault->summaries ), 'Una sola referencia viva por sesión.' );
	$who = $w->sender( 'ana', '573001112233' );
	$old = $w->send_from_whatsapp( (string) $one['url'], 'wa-ana', $who );
	k4_check( 'rejected' === $old['result']['status'] && 'invalid' === $old['result']['reason'] && null === $old['handoff'] && 0 === $w->linked(), 'El código viejo ya no sirve.' );
	$new = $w->send_from_whatsapp( (string) $two['url'], 'wa-ana', $who );
	k4_check( 'linked' === $new['result']['status'] && 'Dos' === $new['handoff']['summary']['subject'] && array( 2 ) === array_column( $new['handoff']['summary']['items'], 'id' ), 'El nuevo trae el resumen nuevo, no el viejo.' );

	// Reutilización: el segundo envío del mismo mensaje no vuelve a entregar nada.
	$again = $w->send_from_whatsapp( (string) $two['url'], 'wa-ana', $who );
	k4_check( 'rejected' === $again['result']['status'] && null === $again['handoff'] && 1 === $w->linked(), 'Reuso: sin vínculo nuevo ni resumen.' );
	// Reuso desde otro número después de usarse: tampoco.
	$other = $w->sender( 'luz', '573007778899' );
	$late  = $w->send_from_whatsapp( (string) $two['url'], 'wa-luz', $other );
	k4_check( 'rejected' === $late['result']['status'] && null === $late['handoff'] && 1 === $w->linked(), 'Reuso desde otro número.' );

	// Vencimiento: pasada la hora no canjea ni entrega.
	$w2   = new K4World();
	$sid2 = $w2->visitor( 'eva' );
	$link = $w2->codes->link( $sid2, true, k4_cart(), K4_SUBJECT );
	$w2->clock->set( k4_at( '2026-12-21T15:59:59' ) );
	$w2->sender( 'eva', '573001112233' );
	$ok = $w2->send_from_whatsapp( (string) $link['url'], 'wa-eva', $w2->identities['wa-eva'] );
	k4_check( 'linked' === $ok['result']['status'], 'Un segundo antes de la hora, vale.' );
	$w3   = new K4World();
	$sid3 = $w3->visitor( 'eva' );
	$link = $w3->codes->link( $sid3, true, k4_cart(), K4_SUBJECT );
	$w3->clock->set( k4_at( '2026-12-21T16:00:00' ) );
	$late = $w3->send_from_whatsapp( (string) $link['url'], 'wa-eva', $w3->sender( 'eva', '573001112233' ) );
	k4_check( 'rejected' === $late['result']['status'] && 'invalid' === $late['result']['reason'] && null === $late['handoff'] && 0 === $w3->linked(), 'Vencido: sin vínculo ni resumen.' );
	k4_check( 1 === $w3->codes->purge() && array() === $w3->vault->codes, 'La purga borra el código vencido.' );
	echo "CAN04 ciclo de vida: duplicado, reuso y vencimiento.\n";
}

/** Otra persona, otro número y otra cuenta: hilo independiente y nada entregado. */
function k4_identity(): void {
	// Otro número: la visitante dejó el suyo en la web; el código llega desde un tercero.
	$w   = new K4World();
	$sid = $w->visitor( 'ana' );
	$w->left_phone['web-ana'] = '+573001112233';
	$link = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	$thief = $w->sender( 'thief', '573009990000' );
	$bad   = $w->send_from_whatsapp( (string) $link['url'], 'wa-thief', $thief );
	k4_check( 'rejected' === $bad['result']['status'] && 'invalid' === $bad['result']['reason'] && null === $bad['handoff'] && 0 === $w->linked(), 'Otro número con el código ajeno: no une, no entrega.' );
	k4_check( array() === $w->audit, 'Sin vínculo no hay auditoría de vínculo.' );
	// El código quedó gastado: ni siquiera el número correcto lo recupera; la dueña pide otro.
	$real = $w->sender( 'ana', '573001112233' );
	$late = $w->send_from_whatsapp( (string) $link['url'], 'wa-ana', $real );
	k4_check( 'rejected' === $late['result']['status'] && null === $late['handoff'], 'Código gastado por el intento ajeno.' );
	$fresh = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	$good  = $w->send_from_whatsapp( (string) $fresh['url'], 'wa-ana', $real );
	k4_check( 'linked' === $good['result']['status'] && null !== $good['handoff'], 'Con el código nuevo, sí.' );

	// Número escrito sin verificar: ni teléfono ni nombre unen hilos por sí solos.
	$w   = new K4World();
	$w->visitor( 'ana' );
	$w->left_phone['web-ana'] = '+573001112233';
	$same = $w->sender( 'ana', '573001112233' );
	foreach ( array( 'Hola soy Ana, mi número es 300 111 2233', 'Mi pedido es del sérum', 'ABCDEFGH', 'HOLA2345 gracias' ) as $text ) {
		$out = $w->deliver( 'wa-ana', $same, $text );
		k4_check( 0 === $w->linked() && null === $out['handoff'], 'Sin código válido no hay vínculo: «' . $text . '».' );
	}
	k4_check( 'none' === $w->links->from_whatsapp( 'wa-ana', $same, 'solo texto' )['status'], 'Sin forma de código no cuenta como intento.' );

	// Otra cuenta: el hilo web es de la clienta 7 y el número de WhatsApp está verificado como clienta 9.
	$w   = new K4World();
	$sid = $w->visitor( 'ana', 7 );
	$link = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	$other = $w->sender( 'otra', '573001112233', 9 );
	$res   = $w->send_from_whatsapp( (string) $link['url'], 'wa-otra', $other );
	k4_check( 'rejected' === $res['result']['status'] && 'mismatch' === $res['result']['reason'] && null === $res['handoff'] && 0 === $w->linked(), 'Otra cuenta: hilo independiente: ' . json_encode( $res['result'] ) );
	// La misma cuenta sí continúa.
	$link = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	$mine = $w->sender( 'mia', '573001112233', 7 );
	$res  = $w->send_from_whatsapp( (string) $link['url'], 'wa-mia', $mine );
	k4_check( 'linked' === $res['result']['status'] && null !== $res['handoff'], 'La misma cuenta continúa.' );

	// Dos visitantes, un mismo número de WhatsApp: cada código vincula solo su hilo y entrega solo su resumen.
	$w = new K4World();
	$a = $w->visitor( 'ana' );
	$b = $w->visitor( 'bea' );
	$la = $w->codes->link( $a, true, array( array( 'product_id' => 1, 'quantity' => 1, 'label' => 'A' ) ), 'A' );
	$lb = $w->codes->link( $b, true, array( array( 'product_id' => 2, 'quantity' => 1, 'label' => 'B' ) ), 'B' );
	$wa = $w->sender( 'comun', '573001112233' );
	$ra = $w->send_from_whatsapp( (string) $la['url'], 'wa-comun', $wa );
	$rb = $w->send_from_whatsapp( (string) $lb['url'], 'wa-comun', $wa );
	k4_check( 'A' === $ra['handoff']['summary']['subject'] && $a === $ra['handoff']['sid'] && 'B' === $rb['handoff']['summary']['subject'] && $b === $rb['handoff']['sid'], 'Cada código entrega su propio resumen.' );
	// Un rechazo del enlace (otro motivo) descarta el resumen retenido: no queda nada para la siguiente persona.
	$w = new K4World();
	$c = $w->visitor( 'cami' );
	$lc = $w->codes->link( $c, true, k4_cart(), K4_SUBJECT );
	$w->store->down = true;
	$down = $w->send_from_whatsapp( (string) $lc['url'], 'wa-x', $w->sender( 'x', '573001112233' ) );
	k4_check( 'rejected' === $down['result']['status'] && 'unavailable' === $down['result']['reason'] && null === $down['handoff'], 'Falla del almacén de vínculos: sin entrega.' );
	$w->store->down = false;
	k4_check( null === $w->codes->claim_summary( array( 'status' => 'linked' ) ), 'Nada retenido tras el rechazo.' );
	echo "CAN04 identidad: sin unir por número escrito, otra persona u otra cuenta.\n";
}

/** El número es la prueba: sin teléfono guardado por el servidor el código no une; con otro, tampoco; con el mismo, sí. */
function k4_phone_proof(): void {
	foreach ( array( 'sin teléfono' => null, 'teléfono vacío' => '' ) as $label => $phone ) {
		$w    = new K4World();
		$sid  = $w->visitor( 'ana', null, null );
		$w->left_phone['web-ana'] = (string) $phone;
		if ( null === $phone ) {
			unset( $w->left_phone['web-ana'] );
		}
		$link = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
		$out  = $w->send_from_whatsapp( (string) $link['url'], 'wa-ana', $w->sender( 'ana', '573001112233' ) );
		k4_check( 'rejected' === $out['result']['status'] && 'invalid' === $out['result']['reason'] && null === $out['handoff'] && 0 === $w->linked() && array() === $w->audit, "Código válido {$label}: no une ni entrega." );
		k4_check( array() === $w->vault->summaries, "Código válido {$label}: el código queda gastado." );
	}
	$w    = new K4World();
	$sid  = $w->visitor( 'ana', null, '+573001112233' );
	$link = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	$out  = $w->send_from_whatsapp( (string) $link['url'], 'wa-otro', $w->sender( 'otro', '573009990000' ) );
	k4_check( 'invalid' === $out['result']['reason'] && null === $out['handoff'] && 0 === $w->linked(), 'Teléfono distinto: invalid.' );
	$link = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	$out  = $w->send_from_whatsapp( (string) $link['url'], 'wa-ana', $w->sender( 'ana', '573001112233' ) );
	k4_check( 'linked' === $out['result']['status'] && null !== $out['handoff'] && 1 === $w->linked(), 'Teléfono igual: linked.' );
	// Formato del remitente distinto, mismo número.
	$w    = new K4World();
	$sid  = $w->visitor( 'ana' );
	$link = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	$out  = $w->send_from_whatsapp( (string) $link['url'], 'wa-ana', $w->sender( 'ana', '+57 (300) 111-2233' ) );
	k4_check( 'linked' === $out['result']['status'], 'El formato del remitente no cambia el número.' );
	echo "CAN04 número: sin teléfono guardado no hay vínculo.\n";
}

/** Pérdida de conexión a mitad del proceso y rechazos de entrada. */
function k4_connection(): void {
	$w   = new K4World();
	$sid = $w->visitor( 'ana' );
	// issue falla: no hay enlace ni resto.
	$w->vault->fail_next( 'issue' );
	$res = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	k4_check( 'rejected' === $res['status'] && 'unavailable' === $res['reason'] && null === $res['url'] && array() === $w->vault->codes && array() === $w->vault->summaries, 'issue cae: sin enlace ni residuos.' );
	// keep falla después de issue: el código ya emitido se retira, no queda un enlace sin resumen a medias.
	$w->vault->fail_next( 'keep' );
	$res = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	k4_check( 'rejected' === $res['status'] && 'unavailable' === $res['reason'] && null === $res['url'] && array() === $w->vault->codes && array() === $w->vault->summaries, 'keep cae: se retira el código.' );
	// Reintentar con la red de vuelta funciona y no duplica.
	$res = $w->codes->link( $sid, true, k4_cart(), K4_SUBJECT );
	k4_check( 'ok' === $res['status'] && 1 === count( $w->vault->codes ), 'Reintento limpio.' );
	// take cae al canjear: el vínculo se hace, el resumen no; la clienta repite lo que quería, no pierde la conversación.
	$w->vault->fail_next( 'take' );
	$out = $w->send_from_whatsapp( (string) $res['url'], 'wa-ana', $w->sender( 'ana', '573001112233' ) );
	k4_check( 'linked' === $out['result']['status'] && null === $out['handoff'] && 1 === $w->linked(), 'Sin resumen, pero con conversación.' );
	// Almacén sin keep/take (todavía sin cablear): el traspaso sigue siendo solo conversación.
	$ops = $w->vault->ops();
	unset( $ops['keep'], $ops['take'] );
	$bare = new ContinueOnWhatsApp( $w->clock, new K4Copy(), $ops, fn() => true, fn() => '3005550100', fn() => true, fn() => true );
	$link = $bare->link( $sid, true, k4_cart(), K4_SUBJECT );
	k4_check( 'ok' === $link['status'] && null === $bare->claim_summary( array( 'status' => 'linked' ) ), 'Sin resumen almacenable no se inventa uno.' );

	// Rechazos de entrada: nada se emite.
	$cases = array(
		'enabled' => array( 'disabled', fn( K4World $x ) => $x->enabled = false ),
		'number'  => array( 'no_number', fn( K4World $x ) => $x->number = null ),
		'foreign' => array( 'no_number', fn( K4World $x ) => $x->number = '+14155550100' ),
		'alive'   => array( 'no_session', fn( K4World $x ) => $x->alive = false ),
		'rate'    => array( 'rate_limited', fn( K4World $x ) => $x->allowed = false ),
	);
	foreach ( $cases as $label => $case ) {
		$x = new K4World();
		$s = $x->visitor( 'ana' );
		$case[1]( $x );
		$r = $x->codes->link( $s, true, k4_cart(), K4_SUBJECT );
		k4_check( 'rejected' === $r['status'] && $case[0] === $r['reason'] && null === $r['url'] && array() === $x->vault->codes && array() === $x->vault->summaries, "Rechazo {$label}: " . json_encode( $r ) );
	}
	$x = new K4World();
	foreach ( array( '', 'xyz', str_repeat( 'g', 32 ), str_repeat( 'A', 32 ) ) as $bad ) {
		k4_check( 'no_session' === $x->codes->link( $bad, true )['reason'], 'Sesión mal formada.' );
	}
	// Una sesión borrada no deja ni código ni resumen.
	$s = $x->visitor( 'ana' );
	$x->codes->link( $s, true, k4_cart(), K4_SUBJECT );
	k4_check( 1 === $x->codes->erase_session( $s ) && array() === $x->vault->codes && array() === $x->vault->summaries, 'Borrar la sesión borra el código y el resumen.' );
	echo "CAN04 conexión: fallos a mitad del proceso sin residuos.\n";
}

/** Línea de la bolsa en la tienda: solo producto, cantidad y nombre. */
function k4_cart_adapter(): void {
	if ( ! class_exists( 'WC_Cart' ) ) {
		eval( 'class WC_Cart { public array $items = array(); public function get_cart(): array { return $this->items; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		eval( 'class K4Product { public function __construct( private string $n ) {} public function get_name(): string { return $this->n; } }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
		eval( 'function WC() { return $GLOBALS["k4_wc"] ?? (object) array( "cart" => null, "session" => null ); }' ); // phpcs:ignore Squiz.PHP.Eval.Discouraged
	}
	$adapter = new WooSessionCart();
	// Sin WooCommerce cargado: lista vacía, no excepción (el traspaso sigue sin resumen).
	k4_check( array() === $adapter->handoff_lines(), 'Sin carrito no hay líneas ni error.' );
	$cart        = new WC_Cart();
	$cart->items = array(
		'k1' => array(
			'product_id'              => 41,
			'variation_id'            => 77,
			'quantity'                => 2,
			'data'                    => new K4Product( 'Sérum de ensayo' ),
			'bsc_product_variant_key' => 'tono-rosa',
			'bsc_note'                => 'Dejar con portería',
		),
		'k2' => array(
			'product_id' => 52,
			'quantity'   => 1,
		),
	);
	$GLOBALS['k4_wc'] = (object) array(
		'cart'    => $cart,
		'session' => new stdClass(),
	);
	$lines = $adapter->handoff_lines();
	k4_check(
		array(
			array( 'product_id' => 41, 'quantity' => 2, 'label' => 'Sérum de ensayo' ),
			array( 'product_id' => 52, 'quantity' => 1, 'label' => '' ),
		) === $lines,
		'La tienda entrega solo tres claves: ' . json_encode( $lines )
	);
	echo "CAN04 bolsa de la tienda: tres claves por línea.\n";
}

/** El widget solo ofrece el paso voluntario y valida el destino. */
function k4_widget(): void {
	$source = (string) file_get_contents( __DIR__ . '/../../assets/js/widget.js' );
	foreach ( array( "'continue'", 'safeWhatsApp', 'openWhatsApp', 'waReady', 'noopener,noreferrer' ) as $needle ) {
		k4_check( str_contains( $source, $needle ), "widget.js contiene {$needle}." );
	}
	k4_check( str_contains( $source, '57[0-9]{10}' ), 'Solo celulares colombianos de diez dígitos.' );
	k4_check( 1 === preg_match( '/Nada se envía hasta que la clienta pulse Enviar/', $source ), 'El aviso de que nada se envía está documentado.' );
	echo "CAN04 widget: voluntario, en dos pasos, destino validado.\n";
}

/** Conexión real con la forma mínima de wpdb (solo para el aviso interno). */
if ( ! class_exists( 'wpdb', false ) ) {
	final class K4Db {
		public string $last_error = '';
		public int $insert_id     = 0;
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
			$this->insert_id  = (int) $this->connection->insert_id;
			return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE)/', $sql ) ? $this->connection->affected_rows : $r );
		}
		public function get_results( string $sql, string $format = 'ARRAY_A' ): array {
			$r                = $this->connection->query( $sql );
			$this->last_error = $this->connection->error;
			return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
		}
		public function get_row( string $sql, string $format = 'ARRAY_A' ): ?array {
			return $this->get_results( $sql )[0] ?? null;
		}
		public function get_var( string $sql ): ?string {
			$r = $this->get_results( $sql );
			return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
		}
	}
	class_alias( K4Db::class, 'wpdb' );
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
		return json_encode( $data, $flags, $depth );
	}
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

/** Número público de WhatsApp: validación E.164, respaldo de entorno y nada que cambie si es inválido. */
function k4_number(): void {
	$store = array( 'value' => null, 'audit' => array(), 'broken' => false );
	$env   = array( 'value' => null );
	$svc   = new WhatsAppNumber(
		static function () use ( &$store ): ?string {
			return $store['value'];
		},
		static function ( string $v ) use ( &$store ): void {
			if ( $store['broken'] ) {
				throw new RuntimeException( 'settings_unavailable' );
			}
			$store['value'] = '' === $v ? null : $v;
		},
		static function () use ( &$env ): ?string {
			return $env['value'];
		},
		static function ( int $actor, string $action ) use ( &$store ): void {
			$store['audit'][] = $actor . ':' . $action;
		}
	);
	k4_check( array( 'number' => null, 'source' => null ) === $svc->status() && null === $svc->current(), 'sin ajuste ni entorno no hay número' );
	foreach ( array( '3005550100', '+57 300 555 0100', '(300) 555-0100', '57-300-555-0100', '+573005550100', '0573005550100' ) as $good ) {
		k4_check( '+573005550100' === WhatsAppNumber::normalize( $good ) || '0573005550100' === $good, 'normaliza ' . $good );
	}
	foreach ( array( '', '12345', '+5712345678', '+15555550100', '+57300555010', '+5730055501001', '300-555-01oo', '+57 600 555 0100', "300\n5550100;" ) as $bad ) {
		k4_check( null === WhatsAppNumber::normalize( $bad ), 'rechaza ' . json_encode( $bad ) );
		if ( '' !== $bad ) {
			try {
				$svc->save( 7, $bad );
				k4_check( false, 'guardar un número inválido debe fallar' );
			} catch ( InvalidArgumentException $error ) {
				k4_check( 'invalid_phone' === $error->getMessage() && null === $store['value'] && array() === $store['audit'], 'lo inválido no guarda ni audita' );
			}
		}
	}
	$saved = $svc->save( 7, '300 555 0100' );
	k4_check( array( 'number' => '+573005550100', 'source' => 'setting' ) === $saved && '+573005550100' === $store['value'] && array( '7:whatsapp_number_saved' ) === $store['audit'], 'guarda normalizado y audita sin el número' );
	k4_check( ! str_contains( implode( ',', $store['audit'] ), '3005550100' ), 'la constancia no lleva el número' );
	$env['value'] = '+573115550111';
	k4_check( '+573005550100' === $svc->current(), 'el ajuste manda sobre el entorno' );
	$svc->save( 7, '' );
	k4_check( array( 'number' => '+573115550111', 'source' => 'environment' ) === $svc->status() && null === $store['value'], 'vacío quita el ajuste y vale el entorno' );
	$env['value'] = 'basura';
	k4_check( null === $svc->current(), 'un entorno inválido no sirve' );
	$store['value'] = 'basura';
	$env['value']   = '+573115550111';
	k4_check( '+573115550111' === $svc->current(), 'un ajuste corrupto cae al entorno' );
	$store['broken'] = true;
	try {
		$svc->save( 7, '3005550100' );
		k4_check( false, 'un almacén caído debe fallar' );
	} catch ( RuntimeException $error ) {
		k4_check( 'settings_unavailable' === $error->getMessage(), 'el fallo se propaga' );
	}
	k4_check( 2 === count( $store['audit'] ), 'si el almacén falla no se audita un guardado que no ocurrió' );
	echo "CAN04 número: validado.\n";
}

/** Texto del aviso interno: sin marcas, sin datos sueltos y con las líneas de la bolsa. */
function k4_describe(): void {
	$text = RecordHandoffSummary::describe( array( 'sid' => 'x', 'summary' => array(), 'items' => array( array( 'id' => 41, 'qty' => 2, 'label' => 'Crema hidratante' ), array( 'id' => 9, 'qty' => 1, 'label' => '' ) ), 'subject' => 'Rutina para piel seca' ) );
	k4_check( str_contains( $text, 'Rutina para piel seca' ) && str_contains( $text, '2 × Crema hidratante (#41)' ) && str_contains( $text, '1 × producto (#9)' ) && str_contains( $text, 'No se envió nada a la clienta' ) && str_ends_with( $text, RecordHandoffSummary::MARK ), 'el aviso lleva asunto, líneas y marca' );
	k4_check( '' === RecordHandoffSummary::describe( array() ), 'sin resumen no hay aviso' );
	k4_check( ! str_contains( RecordHandoffSummary::describe( array( 'items' => array( array( 'id' => 1, 'qty' => 1, 'label' => 'Llamar al 3105550101' ) ), 'subject' => null ) ), '3105550101' ), 'un teléfono suelto en una etiqueta no pasa al aviso' );
	echo "CAN04 aviso: texto limpio.\n";
}

/**
 * Privacidad: borrar y exportar lo de una titular incluye su teléfono y su resumen de continuidad (web_contacts y web_handoff), y la
 * migración 026 se puede ejecutar dos veces sin cambiar nada.
 */
function k4_privacy(): void {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
		echo "CAN04 SALTADO MySQL: privacidad y migración 026 (sin base desechable).\n";
		return;
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	k4_check( $conn instanceof mysqli, 'conexión a la base desechable' );
	$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$db     = new K4Db( $conn, $prefix );
	try {
		$ddl = require __DIR__ . '/../../migrations/026_web_handoff.php';
		// Idempotencia: dos ejecuciones con CREATE TABLE IF NOT EXISTS, como las aplica Schema::migrate().
		for ( $run = 1; $run <= 2; ++$run ) {
			foreach ( $ddl as $logical => $sql ) {
				$sql = (string) preg_replace( '/^CREATE TABLE /', 'CREATE TABLE IF NOT EXISTS ', strtr( $sql, array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ), 1 );
				k4_check( true === $db->query( $sql ), 'migración 026, ejecución ' . $run . ' de ' . $logical . ': ' . $db->last_error );
			}
		}
		k4_check( '2' === $db->get_var( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('{$prefix}bsc_chat_web_contacts','{$prefix}bsc_chat_web_handoff')" ), 'quedan exactamente dos tablas' );
		k4_check( '1' === $db->get_var( "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{$prefix}bsc_chat_web_handoff' AND COLUMN_NAME='replay_cipher'" ), 'la columna replay_cipher existe una sola vez' );

		$crypto   = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$contacts = new ContactVault( $db, $crypto );
		$handoff  = new HandoffVault( $db, $crypto );
		$now      = new DateTimeImmutable( '2026-12-21 15:00:00', new DateTimeZone( 'UTC' ) );
		$soon     = $now->modify( '+1 hour' );
		$later    = $now->modify( '+30 days' );
		$sid_a    = str_repeat( 'a', 32 );
		$sid_b    = str_repeat( 'b', 32 );
		$thread   = '11111111-1111-4111-8111-111111111111';
		$consent  = str_repeat( 'c', 64 );
		$summary  = json_encode( array( 'items' => array( array( 'id' => 41, 'qty' => 2, 'label' => 'Crema hidratante' ) ), 'subject' => 'Rutina para piel seca' ) );
		k4_check( 'created' === $contacts->save( $sid_a, $thread, '+573005550100', 'Ana', 'whatsapp', 'v1', $consent, $now, $later ), 'contacto de la titular' );
		k4_check( 'created' === $contacts->save( $sid_b, $thread, '+573115550111', 'Otra', 'whatsapp', 'v1', $consent, $now, $later ), 'contacto de otra persona' );
		$handoff->issue( $sid_a, 'ABCDEFGH', $soon );
		$handoff->keep( $sid_a, (string) $summary, $soon );
		$handoff->issue( $sid_b, 'JKMNPQRS', $soon );
		$handoff->keep( $sid_b, (string) $summary, $soon );
		$count = static fn( string $table, string $where = '1=1' ): int => (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_{$table}` WHERE {$where}" );

		// Exportar: el teléfono y el resumen de la titular, y nada de la otra persona.
		$rows = $contacts->export( '+573005550100', 50 );
		$text = json_encode( $rows, JSON_UNESCAPED_UNICODE );
		k4_check( 2 === count( $rows ) && str_contains( $text, '+573005550100' ) && str_contains( $text, 'Rutina para piel seca' ) && str_contains( $text, '2 × Crema hidratante (#41)' ), 'la exportación trae teléfono, asunto y bolsa: ' . $text );
		k4_check( ! str_contains( $text, '3115550111' ) && ! str_contains( $text, 'Otra' ) && ! str_contains( $text, 'ABCDEFGH' ), 'la exportación no trae a otra persona ni el código' );

		// Por WordPress: exportador y borrador con el cierre que arma el módulo (aquí, el mismo almacén).
		if ( ! function_exists( 'add_filter' ) ) {
			function add_filter( string $hook, callable $callback ): void {}
		}
		if ( ! function_exists( 'current_user_can' ) ) {
			function current_user_can( string $capability ): bool {
				return 'manage_privacy_options' === $capability;
			}
		}
		$retention = new \BSC\Chat\Application\Operations\Retention( new class() implements \BSC\Chat\Ports\PrivacyStore {
			public function export( string $email, int $offset, int $limit ): array {
				return array();
			}
			public function erase( string $email, int $limit ): int {
				return 0;
			}
			public function prune( string $before, int $limit ): int {
				return 0;
			}
		} );
		$export = ( new PrivacyExporter( $retention, static fn( string $email ): array => 'ana@example.com' === $email ? $contacts->export( '+573005550100', 50 ) : array() ) )->export( 'ana@example.com', 1 );
		k4_check( 2 === count( $export['data'] ) && true === $export['done'], 'el exportador de WordPress incluye contacto y resumen' );
		k4_check( 0 === count( ( new PrivacyExporter( $retention, static fn( string $email ): array => $contacts->export( '+573005550100', 50 ) ) )->export( 'ana@example.com', 2 )['data'] ), 'solo la primera página los trae' );

		$erased = ( new PrivacyEraser( $retention, null, static fn( string $email ): int => $contacts->erase( '+573005550100', 50 ) ) )->erase( 'ana@example.com', 1 );
		k4_check( true === $erased['items_removed'], 'el borrador de WordPress informa lo borrado' );
		k4_check( 0 === $count( 'web_contacts', "sid='{$sid_a}'" ) && 0 === $count( 'web_handoff', "sid='{$sid_a}'" ), 'se borran el teléfono y el resumen de la titular' );
		k4_check( 1 === $count( 'web_contacts', "sid='{$sid_b}'" ) && 1 === $count( 'web_handoff', "sid='{$sid_b}'" ), 'lo de la otra persona queda intacto' );
		k4_check( array() === $contacts->export( '+573005550100', 50 ), 'ya no hay nada que exportar' );
		k4_check( null === $handoff->redeem( 'ABCDEFGH', $now ), 'el código borrado ya no une hilos' );

		// Retirar el contacto de la sesión (WEB04) también borra su resumen.
		$contacts->withdraw( $sid_b );
		k4_check( 0 === $count( 'web_contacts' ) && 0 === $count( 'web_handoff' ), 'retirar el contacto borra su resumen y su código' );
		echo "CAN04 privacidad: exportar y borrar cubren teléfono y resumen; migración 026 idempotente.\n";
	} finally {
		$result = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $table ) {
			$conn->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
		}
	}
}

/** Con MySQL desechable: el aviso queda en el hilo de WhatsApp, lo lee el lector real y nunca sale a la clienta. */
function k4_note(): void {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\\.0\\.0\\.1:([1-9][0-9]{3,4})$/D', $host, $port ) || ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass || ! extension_loaded( 'mysqli' ) ) {
		echo "CAN04 SALTADO MySQL: aviso interno con el lector real (sin base desechable).\n";
		return;
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$conn = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $port[1] );
	k4_check( $conn instanceof mysqli, 'conexión a la base desechable' );
	$prefix = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$db     = new K4Db( $conn, $prefix );
	try {
		$ddl = require __DIR__ . '/../../migrations/001_tables.php';
		foreach ( array( 'identities', 'threads', 'messages', 'reads', 'changes', 'events', 'jobs' ) as $table ) {
			k4_check( true === $db->query( strtr( $ddl[ $table ], array( '{prefix}' => $prefix, '{charset}' => 'utf8mb4', '{collate}' => 'utf8mb4_unicode_ci' ) ) ), 'creación de ' . $table . ': ' . $db->last_error );
		}
		$crypto = new Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$work   = new UnitOfWork( $db );
		$store  = new ChatStore( $db, $work, $crypto, new AuditStore( $db, $work ) );
		$reader = new InboxReader( $db, $crypto, 1, 12, array( array( 'channel' => 'whatsapp', 'account' => 'acct' ) ) );
		$identity = $store->identity( new Identity( 'whatsapp', 'acct', '573005550100' ) );
		$thread   = $store->thread( $identity->id, 1 );
		$thread   = $store->append( $thread->id, 1, new Message( 1, 'customer', 'text', 'Hola, mi código de referencia es ABCDEFGH.', Delivery::Received ), $thread->version );
		$jobs     = (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs`" );
		$summary  = array( 'items' => array( array( 'id' => 41, 'qty' => 2, 'label' => 'Crema hidratante' ) ), 'subject' => 'Rutina para piel seca' );
		$writer   = new RecordHandoffSummary( $store );
		k4_check( true === $writer->record( $thread->id, 1, $summary ), 'el aviso se guarda' );
		k4_check( false === $writer->record( $thread->id, 1, array() ), 'sin resumen no se guarda nada' );
		k4_check( false === $writer->record( 'no-existe', 1, $summary ), 'un hilo inexistente no se inventa' );
		k4_check( false === $writer->record( $thread->id, 2, $summary ), 'otro equipo no escribe en el hilo' );
		$page  = $reader->messages( 1, $thread->id, null, 10, false );
		$notes = array_values( array_filter( $page, static fn( array $row ): bool => 'event' === $row['message']->kind ) );
		k4_check( 1 === count( $notes ), 'la bandeja muestra un solo aviso: ' . count( $notes ) );
		$note = $notes[0]['message'];
		k4_check( Delivery::Internal === $note->delivery && 'system' === $note->author && str_contains( $note->body, 'Rutina para piel seca' ) && str_contains( $note->body, '2 × Crema hidratante (#41)' ), 'el aviso es interno, del sistema y trae asunto y bolsa' );
		k4_check( 2 === $note->sequence_no, 'va después del mensaje de la clienta' );
		k4_check( 1 === count( array_filter( $page, static fn( array $row ): bool => 'text' === $row['message']->kind ) ), 'el mensaje de la clienta sigue en su lugar' );
		// Nunca sale: ni cola de trabajos ni mensajes con salida pendiente.
		k4_check( $jobs === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_jobs`" ), 'no se encoló ningún trabajo' );
		k4_check( 0 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_messages` WHERE thread_id='{$thread->id}' AND delivery IN ('queued','sending','sent')" ), 'ningún mensaje queda para enviar' );
		k4_check( 'internal' === $db->get_var( "SELECT delivery FROM `{$prefix}bsc_chat_messages` WHERE thread_id='{$thread->id}' AND kind='event'" ), 'se guardó como interno' );
		// Quien consulta las notas privadas no lo ve duplicado, y el texto no está en claro en la tabla.
		k4_check( array() === array_filter( $reader->messages( 1, $thread->id, null, 10, true ), static fn( array $row ): bool => 'event' === $row['message']->kind ), 'no aparece entre las notas privadas' );
		k4_check( 0 === (int) $db->get_var( "SELECT COUNT(*) FROM `{$prefix}bsc_chat_messages` WHERE body_cipher LIKE '%Rutina%'" ), 'el texto se guarda cifrado' );
		// Dos avisos seguidos (otra visitante que reusa el hilo): ambos entran, en orden.
		k4_check( true === $writer->record( $thread->id, 1, $summary ), 'un segundo aviso entra' );
		k4_check( 3 === $store->get( $thread->id, 1 )->sequence_no, 'la secuencia sigue creciendo' );
		echo "CAN04 aviso: visible en la bandeja real y nunca enviado.\n";
	} finally {
		$result = $conn->query( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
		foreach ( $result instanceof mysqli_result ? $result->fetch_all( MYSQLI_NUM ) : array() as $table ) {
			$conn->query( 'DROP TABLE IF EXISTS `' . $table[0] . '`' );
		}
	}
}

/** Cableado pendiente: falla mientras Module.php no use el almacén real. */
function k4_wiring(): void {
	$module = (string) file_get_contents( __DIR__ . '/../../src/Module.php' );
	k4_check( ! str_contains( $module, "throw new RuntimeException( 'handoff_unavailable' )" ), 'CABLEADO PENDIENTE: Module::link_threads() aún usa el almacén de códigos vacío (handoff_unavailable). Ver CAN04/module-wiring.md.' );
	k4_check( str_contains( $module, 'new HandoffVault(' ) && str_contains( $module, 'new ContactVault(' ), 'CABLEADO PENDIENTE: Module no usa HandoffVault/ContactVault.' );
	$vault = (string) file_get_contents( __DIR__ . '/../../src/Infrastructure/Web/HandoffVault.php' );
	k4_check( str_contains( $vault, "'keep'" ) && str_contains( $vault, "'take'" ), 'HandoffVault ofrece keep y take.' );
	k4_check( ! preg_match( '/static fn\(\): \?string => null,\s*\$store->audit/', $module ), 'CABLEADO PENDIENTE: contact_phone de LinkThreads sigue siendo nulo; debe devolver el teléfono E.164 guardado por LeaveContact (sin él el código no une).' );
	k4_check( str_contains( $module, 'claim_summary(' ) && str_contains( $module, 'continue_from_whatsapp( $row[' ), 'CABLEADO PENDIENTE: el turno de WhatsApp no llama a from_whatsapp y claim_summary.' );
	k4_check( str_contains( $module, 'leave_contact()->contact_for_thread(' ), 'CABLEADO PENDIENTE: contact_phone no lee el teléfono guardado.' );
	k4_check( str_contains( $module, 'new RecordHandoffSummary(' ) && ! str_contains( $module, "do_action( 'bsc_chat_handoff_summary'" ), 'CABLEADO PENDIENTE: el resumen debe quedar como aviso interno del hilo (RecordHandoffSummary), no en un gancho que nadie escucha.' );
	k4_check( str_contains( $module, 'self::whatsapp_number()->current()' ), 'CABLEADO PENDIENTE: el número de WhatsApp sale del ajuste (con el entorno de respaldo).' );
	k4_check( str_contains( $module, 'privacy_web_contacts( $email, true )' ) && str_contains( $module, 'privacy_web_contacts( $email, false )' ), 'CABLEADO PENDIENTE: el borrador y el exportador de privacidad no cubren web_contacts ni web_handoff.' );
	$routes = (string) file_get_contents( __DIR__ . '/../../routes/web.php' );
	k4_check( str_contains( $routes, "'/web/continue'" ), 'CABLEADO PENDIENTE: falta la ruta POST /web/continue.' );
	echo "CAN04 cableado: conectado.\n";
}

$steps = array( 'k4_summary_rules', 'k4_no_outbound', 'k4_happy', 'k4_lifecycle', 'k4_identity', 'k4_phone_proof', 'k4_connection', 'k4_cart_adapter', 'k4_widget', 'k4_number', 'k4_describe', 'k4_note', 'k4_privacy' );
if ( in_array( '--reverse', $argv, true ) ) {
	$steps = array_reverse( $steps );
}
$failed = 0;
foreach ( array_merge( $steps, array( 'k4_wiring' ) ) as $step ) {
	try {
		$step();
	} catch ( Throwable $error ) {
		++$failed;
		fwrite( STDERR, "CAN04 FALLO {$step}: " . $error->getMessage() . "\n" );
	}
}
if ( $failed > 0 ) {
	exit( 1 );
}
echo "CAN04 OK\n";
