<?php
/** Reserva local, independiente de los clientes y del reloj del ejercicio. */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Infrastructure\Db\UnitOfWork;
use RuntimeException;
use wpdb;

final readonly class PracticeQuota {
	public const LIMIT = 12;
	private const NAME = 'bsc_chat_practice_ai_v1';

	public function __construct( private wpdb $db ) {}

	/** Una huella por versión de la ejecución. No se recupera una reserva cuyo resultado sea incierto. */
	public function reserve( string $run, int $version ): ?int {
		$work = new UnitOfWork( $this->db );
		$key = hash( 'sha256', $run . '|' . $version );
		return $work->run( function () use ( $work, $key ): ?int {
			$work->lock( self::NAME );
			$keys = $this->keys();
			if ( count( $keys ) >= self::LIMIT || in_array( $key, $keys, true ) ) {
				return null;
			}
			$keys[] = $key;
			$sql = $this->db->prepare(
				"INSERT INTO {$this->db->options} (option_name,option_value,autoload) VALUES (%s,%s,'no') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value)",
				self::NAME, json_encode( $keys, JSON_THROW_ON_ERROR )
			);
			if ( ! $this->db->query( $sql ) ) {
				throw new RuntimeException( 'practice_quota_write' );
			}
			return self::LIMIT - count( $keys );
		} );
	}

	public function remaining(): int {
		return max( 0, self::LIMIT - count( $this->keys() ) );
	}

	private function keys(): array {
		$raw = $this->db->get_var( $this->db->prepare( "SELECT option_value FROM {$this->db->options} WHERE option_name=%s", self::NAME ) );
		if ( '' !== $this->db->last_error ) {
			throw new RuntimeException( 'practice_quota_read' );
		}
		$keys = null === $raw ? array() : json_decode( $raw, true, 3, JSON_THROW_ON_ERROR );
		if ( ! is_array( $keys ) || ! array_is_list( $keys ) || count( $keys ) > self::LIMIT ) {
			throw new RuntimeException( 'practice_quota_invalid' );
		}
		foreach ( $keys as $key ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[a-f0-9]{64}$/D', $key ) ) {
				throw new RuntimeException( 'practice_quota_invalid' );
			}
		}
		return $keys;
	}
}
