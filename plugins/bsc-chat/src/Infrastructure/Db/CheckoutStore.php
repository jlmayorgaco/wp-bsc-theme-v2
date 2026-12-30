<?php
/**
 * Persistencia transaccional de enlaces de compra.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Db;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Sales\LinkContext;
use BSC\Chat\Domain\Sales\PreparedLink;
use BSC\Chat\Domain\Sales\SecureLink;
use BSC\Chat\Infrastructure\Security\Encryption;
use BSC\Chat\Ports\CartStore as CartPort;
use BSC\Chat\Ports\Checkout;
use BSC\Chat\Ports\ConversationStore;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;
use wpdb;

/** Usa las tablas existentes y la conexión de la transacción del comando. */
final readonly class CheckoutStore implements Checkout {
	/**
	 * Comparte la conexión transaccional con los repositorios de hilos y carritos.
	 *
	 * @param wpdb              $db Conexión compartida.
	 * @param UnitOfWork        $work Transacción compartida.
	 * @param ConversationStore $threads Historial.
	 * @param CartPort          $carts Cotizaciones.
	 * @param Encryption        $crypto Cifrado autenticado.
	 * @throws InvalidArgumentException Si las conexiones no coinciden.
	 */
	public function __construct(
		private wpdb $db,
		private UnitOfWork $work,
		private ConversationStore $threads,
		private CartPort $carts,
		private Encryption $crypto
	) {
		if ( ! $work->uses_connection( $db ) || ! preg_match( '/^[A-Za-z0-9_]{1,43}$/D', $db->prefix ) ) {
			throw new InvalidArgumentException( 'invalid_database' );
		}
	}

	/**
	 * Bloquea el hilo, la identidad y la cotización actual.
	 *
	 * @param string $thread_id Identificador de la conversación.
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	public function context( string $thread_id ): ?LinkContext {
		$p = $this->db->prefix . 'bsc_chat_';
		$c = $this->work->connection_id();
		$t = $this->one( $this->db->prepare( "SELECT * FROM `{$p}threads` WHERE id=%s AND CONNECTION_ID()={$c} FOR UPDATE", $thread_id ) );
		if ( null === $t ) {
			return null;
		}
		$i = $this->one( $this->db->prepare( "SELECT * FROM `{$p}identities` WHERE id=%s FOR UPDATE", $t['identity_id'] ) );
		$r = $this->one( $this->db->prepare( "SELECT * FROM `{$p}carts` WHERE active_thread_id=%s AND state='quoted' AND expires_at>UTC_TIMESTAMP(6) FOR UPDATE", $thread_id ) );
		if ( null === $i || null === $r || empty( $i['profile_cipher'] ) ) {
			return null;
		}
		$thread = $this->threads->get( $thread_id, (int) $t['team_id'] );
		$cart   = $this->carts->current( $thread_id );
		if ( null === $thread || null === $cart || $cart->id !== $r['id'] ) {
			return null;
		}
		$profile = json_decode( $this->crypto->decrypt( $i['profile_cipher'], 'identity:' . $i['id'] ), true, 512, JSON_THROW_ON_ERROR );
		if ( ! is_array( $profile ) || ! is_string( $profile[0] ?? null ) || ! is_string( $profile[1] ?? null ) ) {
			throw new RuntimeException( 'invalid_identity' );
		}
		$identity = new Identity(
			$i['channel'],
			$profile[0],
			$profile[1],
			isset( $i['customer_id'] ) ? (int) $i['customer_id'] : null,
			isset( $i['verified_at'] ) ? $this->date( $i['verified_at'] ) : null,
			$i['id']
		);
		return new LinkContext( $thread, $identity, $cart, $this->date( $r['expires_at'] ) );
	}

	/**
	 * Guarda el secreto cifrado sin transmitirlo.
	 *
	 * @param LinkContext $context Contexto validado.
	 * @param SecureLink  $link Enlace de compra.
	 */
	public function prepare( LinkContext $context, SecureLink $link ): void {
		$p   = $this->db->prefix . 'bsc_chat_';
		$c   = $this->work->connection_id();
		$sql = $this->db->prepare(
			"INSERT INTO `{$p}links` (id,thread_id,cart_id,cart_version,purpose,token_digest,secret_cipher,session_key,state,expires_at)
			SELECT %s,%s,%s,%d,'checkout',UNHEX(%s),%s,UNHEX(%s),'active',%s WHERE CONNECTION_ID()={$c}",
			$link->id,
			$context->thread->id,
			$context->cart->id,
			$context->cart->version,
			hash( 'sha256', $link->token() ),
			$this->crypto->encrypt( $link->token(), 'checkout-link:' . $link->id ),
			$context->binding(),
			$link->expires_at->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s.u' )
		);
		$this->write_one( $sql );
	}

	/**
	 * Bloquea los metadatos públicos de un enlace.
	 *
	 * @param string $id Referencia pública.
	 */
	public function link( string $id ): ?PreparedLink {
		$p = $this->db->prefix . 'bsc_chat_';
		$c = $this->work->connection_id();
		$r = $this->one( $this->db->prepare( "SELECT id,HEX(session_key) AS binding,expires_at,state FROM `{$p}links` WHERE id=%s AND purpose='checkout' AND CONNECTION_ID()={$c} FOR UPDATE", $id ) );
		if ( null === $r || ! is_string( $r['binding'] ) ) {
			return null;
		}
		return new PreparedLink( $r['id'], strtolower( $r['binding'] ), $this->date( $r['expires_at'] ), $r['state'] );
	}

	/**
	 * Confirma el enlace y encola una sola salida.
	 *
	 * @param LinkContext  $context Contexto validado.
	 * @param PreparedLink $link Enlace de compra.
	 * @param Conversation $next Hilo tras el mensaje.
	 */
	public function enqueue( LinkContext $context, PreparedLink $link, Conversation $next ): void {
		$p = $this->db->prefix . 'bsc_chat_';
		$c = $this->work->connection_id();
		$this->write_one(
			$this->db->prepare(
				"UPDATE `{$p}links` SET state='shared',session_key=UNHEX(%s) WHERE id=%s AND state='active' AND expires_at>UTC_TIMESTAMP(6) AND CONNECTION_ID()={$c}",
				$context->binding( $next->version ),
				$link->id
			)
		);
		$hex = bin2hex( random_bytes( 16 ) );
		$id  = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
		$this->write_one(
			$this->db->prepare(
				"INSERT INTO `{$p}jobs` (id,dedupe_key,thread_id,kind,purpose,ref_id,generation,state,due_at,created_at)
			SELECT %s,UNHEX(%s),t.id,'message.send','service',m.id,t.generation,'pending',UTC_TIMESTAMP(6),UTC_TIMESTAMP(6)
			FROM `{$p}messages` m JOIN `{$p}threads` t ON t.id=m.thread_id
			WHERE t.id=%s AND t.id=%s AND t.team_id=%d AND t.version=%d AND t.generation=%d
			AND m.sequence_no=%d AND m.kind='link' AND m.author=%s AND m.delivery='pending' AND CONNECTION_ID()={$c}",
				$id,
				hash( 'sha256', 'checkout-share:' . $link->id ),
				$next->id,
				$context->thread->id,
				$next->team_id,
				$next->version,
				$next->generation,
				$next->sequence_no,
				null === $context->thread->owner_id ? 'bot' : 'agent'
			)
		);
	}

	/**
	 * Devuelve el recibo público sin credenciales.
	 *
	 * @param Conversation $thread Conversación.
	 * @return array<string,mixed>
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	public function receipt( Conversation $thread ): array {
		$p = $this->db->prefix . 'bsc_chat_';
		$c = $this->work->connection_id();
		$r = $this->one(
			$this->db->prepare(
				"SELECT id,created_at FROM `{$p}messages` WHERE thread_id=%s AND sequence_no=%d AND kind='link' AND delivery='pending' AND CONNECTION_ID()={$c}",
				$thread->id,
				$thread->sequence_no
			)
		);
		if ( null === $r ) {
			throw new RuntimeException( 'checkout_receipt_failed' );
		}
		return array(
			'id'        => $r['id'],
			'thread_id' => $thread->id,
			'sequence'  => $thread->sequence_no,
			'author'    => 'agent',
			'kind'      => 'link',
			'body'      => 'Enlace de compra BSC',
			'delivery'  => 'pending',
			'at'        => $this->date( $r['created_at'] )->format( DATE_ATOM ),
		);
	}

	/**
	 * Recupera el secreto únicamente para la entrega autorizada.
	 *
	 * @param string      $id Referencia pública.
	 * @param LinkContext $context Contexto validado.
	 * @throws RuntimeException Si la operación no puede completarse en el ámbito indicado.
	 */
	public function reveal( string $id, LinkContext $context ): string {
		$p = $this->db->prefix . 'bsc_chat_';
		$c = $this->work->connection_id();
		$r = $this->one(
			$this->db->prepare(
				"SELECT secret_cipher,HEX(token_digest) AS digest,HEX(session_key) AS binding FROM `{$p}links` WHERE id=%s AND thread_id=%s
			AND cart_id=%s AND cart_version=%d AND purpose='checkout' AND state='shared'
			AND expires_at>UTC_TIMESTAMP(6) AND CONNECTION_ID()={$c} FOR UPDATE",
				$id,
				$context->thread->id,
				$context->cart->id,
				$context->cart->version
			)
		);
		if ( null === $r || ! is_string( $r['binding'] ) || ! hash_equals( $context->binding(), strtolower( $r['binding'] ) ) || ! is_string( $r['secret_cipher'] ) ) {
			throw new RuntimeException( 'link_unavailable' );
		}
		$secret = $this->crypto->decrypt( $r['secret_cipher'], 'checkout-link:' . $id );
		if ( ! is_string( $r['digest'] ) || ! hash_equals( strtolower( $r['digest'] ), hash( 'sha256', $secret ) ) ) {
			throw new RuntimeException( 'link_unavailable' );
		}
		return $secret;
	}

	/**
	 * Consulta una única fila dentro de la transacción.
	 *
	 * @param string $sql Consulta preparada.
	 * @return array<string,mixed>|null
	 * @throws RuntimeException On read failure.
	 */
	private function one( string $sql ): ?array {
		$row = $this->db->get_row( $sql, ARRAY_A );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'checkout_read_failed' );
		}
		return $row;
	}

	/**
	 * Comprueba que se haya escrito exactamente una fila.
	 *
	 * @param string $sql Escritura preparada.
	 * @throws RuntimeException On failed or conflicting write.
	 */
	private function write_one( string $sql ): void {
		if ( 1 !== $this->db->query( $sql ) ) {
			throw new RuntimeException( 'checkout_write_failed' );
		}
	}

	/**
	 * Interpreta la fecha de la base de datos en UTC.
	 *
	 * @param string $value Fecha y hora UTC.
	 */
	private function date( string $value ): DateTimeImmutable {
		return new DateTimeImmutable( $value, new DateTimeZone( 'UTC' ) );
	}
}
