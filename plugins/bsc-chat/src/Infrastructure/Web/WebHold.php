<?php
/**
 * Decide si a una visitante web nadie va a responderle enseguida.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Web;

use BSC\Chat\Infrastructure\Security\Encryption;
use Closure;
use wpdb;

/**
 * CAN03: devuelve el aviso con el bot web pausado, o con el hilo en manos de una asesora que aún no ha escrito desde que el bot lo soltó.
 * El texto sale del catálogo de copia (`web-hold`), que BSC puede editar. Solo lee: no crea identidades ni hilos. Sin pausa ni toma sin respuesta devuelve null.
 */
final class WebHold {
	/**
	 * Conecta la lectura.
	 *
	 * @param wpdb       $db Conexión del sitio.
	 * @param Encryption $crypto Huellas de enrutamiento.
	 * @param string     $account Cuenta del canal web.
	 * @param Closure    $paused `fn(): bool` con la pausa del bot web (desconocido cuenta como pausado).
	 * @param Closure    $copy `fn(): string` con el texto del aviso (`web-hold` del catálogo).
	 */
	public function __construct( private readonly wpdb $db, private readonly Encryption $crypto, private readonly string $account, private readonly Closure $paused, private readonly Closure $copy ) {}

	/**
	 * Evalúa la sesión.
	 *
	 * @param string $sid Sesión verificada.
	 */
	public function __invoke( string $sid ): ?string {
		if ( 1 !== preg_match( '/^[0-9a-f]{32}$/D', $sid ) ) {
			return true === ( $this->paused )() ? ( $this->copy )() : null;
		}
		$p       = $this->db->prefix . 'bsc_chat_';
		$key     = bin2hex( $this->crypto->fingerprint( $this->account, 'account:web' ) );
		$subject = bin2hex( $this->crypto->fingerprint( $sid, 'subject:web:' . $key ) );
		// Una asesora ya conversa (hilo humano con un texto suyo posterior al último del bot): la pausa del bot no cambia nada y no hay aviso.
		$row   = $this->db->get_row(
			$this->db->prepare(
				"SELECT EXISTS (SELECT 1 FROM `{$p}messages` a WHERE a.thread_id=t.id AND a.author='agent' AND a.kind='text'
					AND a.sequence_no>COALESCE((SELECT MAX(b.sequence_no) FROM `{$p}messages` b WHERE b.thread_id=t.id AND b.author='bot'),0)) AS answered
				FROM `{$p}threads` t JOIN `{$p}identities` i ON i.id=t.identity_id
				WHERE i.channel='web' AND i.account_key=UNHEX(%s) AND i.subject_key=UNHEX(%s) AND t.state='human' LIMIT 1",
				$key,
				$subject
			),
			ARRAY_A
		);
		$known = '' === $this->db->last_error;
		if ( $known && is_array( $row ) && 1 === (int) $row['answered'] ) {
			return null;
		}
		// Pausa del bot web, o hilo tomado por una asesora que todavía no ha escrito.
		return true === ( $this->paused )() || ( $known && is_array( $row ) ) ? ( $this->copy )() : null;
	}
}
