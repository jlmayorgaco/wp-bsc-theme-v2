<?php
/** Comprobación de conexiones con evidencia acotada a la configuración vigente. */
declare(strict_types=1);

namespace BSC\Chat\Application\Operations;

use BSC\Chat\Application\OperationRejected;
use Closure;
use Throwable;

final readonly class ConnectionCheck {
	private const STEPS = array( 'environment', 'identity', 'credentials', 'permissions', 'callback', 'subscription', 'queue', 'inbound', 'outbound', 'template' );
	private const REMOTE = array( 'permissions', 'identity', 'subscription', 'template', 'credentials' );

	/**
	 * Los adaptadores reciben una huella interna y un ámbito validado. El lector
	 * devuelve hechos autenticados, el escritor guarda códigos y tiempos.
	 */
	public function __construct(
		private Closure $read,
		private Closure $write,
		private Closure $local,
		private Closure $probe,
		private Closure $now,
		private int $ttl = 86400
	) {
		if ( $ttl < 1 ) { throw new OperationRejected( 'invalid_request' ); }
	}

	/** Incluye identidad, versión y credenciales sin conservar sus valores. */
	public static function fingerprint( #[\SensitiveParameter] array $configuration, #[\SensitiveParameter] string $key ): string {
		if ( strlen( $key ) < 32 || array() === $configuration ) { throw new OperationRejected( 'invalid_request' ); }
		foreach ( $configuration as $name => $value ) {
			if ( ! is_string( $name ) || ! is_string( $value ) ) { throw new OperationRejected( 'invalid_request' ); }
		}
		ksort( $configuration );
		return hash_hmac( 'sha256', json_encode( $configuration, JSON_THROW_ON_ERROR ), $key );
	}

	private function scope( array $scope, string $fingerprint ): array {
		if ( ! in_array( $scope['channel'] ?? null, array( 'web', 'whatsapp', 'instagram', 'deepseek' ), true )
			|| ! in_array( $scope['environment'] ?? null, array( 'local', 'staging', 'production' ), true )
			|| ! in_array( $scope['purpose'] ?? null, array( 'support', 'assistant' ), true )
			|| ! is_string( $scope['account'] ?? null ) || ! preg_match( '/^[a-zA-Z0-9_.:-]{1,200}$/D', $scope['account'] )
			|| ! preg_match( '/^[a-f0-9]{64}$/D', $fingerprint ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		return array_intersect_key( $scope, array_flip( array( 'channel', 'environment', 'purpose', 'account' ) ) );
	}

	private function steps( string $channel ): array {
		return match ( $channel ) {
			'instagram' => array_values( array_diff( self::STEPS, array( 'template' ) ) ),
			'web' => array( 'environment', 'identity', 'credentials', 'queue', 'inbound', 'outbound' ),
			'deepseek' => array( 'environment', 'identity', 'credentials', 'permissions' ),
			default => self::STEPS,
		};
	}

	/** Proyección de solo lectura. Las pruebas caducadas nunca habilitan conexión. */
	public function inspect( array $scope, string $fingerprint, bool $can_configure ): array {
		$scope = $this->scope( $scope, $fingerprint );
		$now = ( $this->now )();
		try {
			$local = ( $this->local )( $scope );
			$stored = ( $this->read )( $scope, $fingerprint );
		} catch ( Throwable ) {
			$local = array();
			$stored = array();
		}
		$steps = array();
		foreach ( $this->steps( $scope['channel'] ) as $id ) {
			$row = $stored[ $id ] ?? null;
			if ( in_array( $id, array( 'environment', 'queue' ), true ) ) {
				$row = $local[ $id ] ?? null;
			}
			$at = is_array( $row ) && is_int( $row['at'] ?? null ) ? $row['at'] : null;
			$valid = null !== $at && $at > 0 && $at <= $now && $now - $at < $this->ttl;
			$state = ! $valid ? ( null === $at ? 'pending' : 'expired' )
				: ( in_array( $row['result'] ?? '', array( 'ok', 'wrong_account', 'missing_permission', 'unverified', 'stopped', 'rejected', 'unavailable' ), true ) ? $row['result'] : 'unavailable' );
			$steps[] = array( 'id' => $id, 'state' => $state, 'at' => $at, 'expires_at' => $valid ? $at + $this->ttl : null );
		}
		$ready = array() === array_filter( $steps, static fn( array $step ): bool => 'ok' !== $step['state'] );
		return array( 'channel' => $scope['channel'], 'environment' => $scope['environment'], 'purpose' => $scope['purpose'],
			'account_ref' => substr( hash_hmac( 'sha256', $scope['account'], $fingerprint ), 0, 12 ),
			'steps' => $steps, 'ready' => $ready, 'can_configure' => $can_configure );
	}

	/** La autorización remota debe venir del controlador autenticado. Nunca envía mensajes. */
	public function verify_remote( array $scope, string $fingerprint, bool $can_configure, bool $authorized ): array {
		$scope = $this->scope( $scope, $fingerprint );
		if ( ! $can_configure || ! $authorized || 'web' === $scope['channel'] ) { throw new OperationRejected( 'forbidden' ); }
		try {
			// El adaptador debe comprobar que la configuración sigue ligada a esta huella.
			$results = ( $this->probe )( $scope, $fingerprint );
		} catch ( Throwable ) {
			$results = array();
		}
		$now = ( $this->now )();
		$rows = array();
		foreach ( self::REMOTE as $id ) {
			$result = $results[ $id ] ?? 'unavailable';
			$rows[ $id ] = array( 'at' => $now, 'result' => in_array( $result, array( 'ok', 'wrong_account', 'missing_permission', 'unverified', 'rejected', 'unavailable' ), true ) ? $result : 'unavailable' );
		}
		( $this->write )( $scope, $fingerprint, $rows );
		return $this->inspect( $scope, $fingerprint, true );
	}
}
