<?php
/** Señales locales y prueba manual de acceso a modelos. Nunca inicia conversaciones. */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Admin\App;
use BSC\Chat\Application\Operations\ConnectionCheck;
use Closure;
use Throwable;

final readonly class ConnectionDiagnostics {
	public function __construct(
		private int $account,
		private Closure $evidence,
		private Closure $meta_scope,
		private Closure $key,
		private Closure $web_enabled
	) {}

	/** Solo se guardan resultados por configuración. Al rotar la clave dejan de coincidir. */
	public function checks(): ConnectionCheck {
		return new ConnectionCheck(
			$this->read( ... ),
			static fn( array $scope, string $hash, array $rows ) => set_transient( 'bsc_chat_probe_' . $hash, $rows, DAY_IN_SECONDS ),
			$this->local( ... ),
			$this->probe( ... ),
			time( ... )
		);
	}

	public function context( string $channel ): ?array {
		if ( ! function_exists( 'wp_salt' ) || ! function_exists( 'wp_get_environment_type' ) ) {
			return null;
		}
		try {
			$environment = wp_get_environment_type();
			if ( ! in_array( $environment, array( 'local', 'staging', 'production' ), true ) ) {
				return null;
			}
			$model = 'deepseek' === $channel;
			$key = $model ? ( $this->key )() : null;
			$meta = in_array( $channel, array( 'whatsapp', 'instagram' ), true ) ? ( $this->meta_scope )( $channel ) : null;
			$scope = array(
				'account' => (string) ( $meta['account'] ?? $this->account ),
				'channel' => $channel, 'environment' => $environment,
				'purpose' => $model ? 'assistant' : 'support',
			);
			$hash = ConnectionCheck::fingerprint(
				$scope + array(
					'site' => home_url( '/' ), 'provider' => $meta['fingerprint'] ?? (string) $key,
					'model' => $model ? DeepSeekClassifier::MODEL : '',
				),
				wp_salt( 'auth' )
			);
			return array(
				'scope' => $scope, 'fingerprint' => $hash,
				'remote_action' => $model && ! empty( $key ) && App::can_manage_keys() && current_user_can( 'bsc_chat_configure' ),
			);
		} catch ( Throwable ) {
			return null;
		}
	}

	private function local( array $scope ): array {
		$now = time();
		$last = (int) get_option( 'bsc_chat_watchdog_last_run', 0 );
		$alive = $last > 0 && $last <= $now && $now - $last <= 300;
		return array(
			'environment' => array( 'at' => $now, 'result' => 'ok' ),
			'queue'       => array( 'at' => $now, 'result' => $alive ? 'ok' : 'stopped' ),
		);
	}

	private function read( array $scope, string $hash ): array {
		$channel = $scope['channel'];
		if ( 'deepseek' === $channel ) {
			$rows = get_transient( 'bsc_chat_probe_' . $hash );
			return is_array( $rows ) ? $rows : array();
		}
		$facts = ( $this->evidence )( $channel );
		$rows = array();
		if ( 'web' === $channel && ( $this->web_enabled )() ) {
			$rows['identity'] = array( 'at' => time(), 'result' => 'ok' );
		}
		foreach ( array( 'callback' => 'challenge_at', 'inbound' => 'inbound_at', 'outbound' => 'outbound_at' ) as $step => $name ) {
			$date = $facts[ $name ] ?? $facts[ 'last_' . $name ] ?? null;
			$at = is_string( $date ) ? strtotime( $date ) : $date;
			if ( is_int( $at ) && $at > 0 ) {
				$rows[ $step ] = array( 'at' => $at, 'result' => 'ok' );
			}
		}
		return $rows;
	}

	private function probe( array $scope, string $hash ): array {
		$context = $this->context( $scope['channel'] );
		if ( empty( $context['remote_action'] ) || 'deepseek' !== $scope['channel']
			|| $context['scope'] !== $scope || ! hash_equals( $context['fingerprint'], $hash ) ) {
			return array();
		}
		$response = wp_safe_remote_get(
			'https://api.deepseek.com/models',
			array(
				'timeout' => 6, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 65536,
				'headers' => array( 'Authorization' => 'Bearer ' . ( $this->key )() ),
			)
		);
		$status = wp_remote_retrieve_response_code( $response );
		if ( 401 === $status || 403 === $status ) {
			return array( 'credentials' => 401 === $status ? 'rejected' : 'missing_permission' );
		}
		if ( 200 !== $status ) {
			return array();
		}
		$list = json_decode( wp_remote_retrieve_body( $response ), true, 12 );
		if ( ! is_array( $list['data'] ?? null ) ) {
			return array();
		}
		$found = in_array( DeepSeekClassifier::MODEL, array_column( $list['data'], 'id' ), true );
		// El inventario confirma acceso de lectura. No acredita titularidad, saldo ni permiso para generar texto.
		return array(
			'credentials' => 'ok',
			'identity'    => 'unverified',
			'permissions' => $found ? 'unverified' : 'missing_permission',
		);
	}
}
