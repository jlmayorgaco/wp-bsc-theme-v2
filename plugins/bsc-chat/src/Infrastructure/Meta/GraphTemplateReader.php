<?php
/**
 * Inventario de plantillas de una WABA mediante GET.
 *
 * @package BSC\Chat
 */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Workshops\SeatTemplate;
use Closure;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/** Lee exclusivamente nombres permitidos. No registra ni envía mensajes. */
final class GraphTemplateReader {
	public const TTL = 300;
	private const MAX_PAGES = 10;
	private const STATUSES = array( 'APPROVED', 'PENDING', 'IN_APPEAL', 'REJECTED', 'PAUSED', 'DISABLED', 'PENDING_DELETION', 'DELETED', 'LIMIT_EXCEEDED', 'ARCHIVED' );

	/** @param Closure $request fn(string $url, string $token): array Transporte GET inyectado. */
	public function __construct( private readonly Closure $request ) {}

	/**
	 * Lee una instantánea completa o falla sin devolver resultados parciales.
	 *
	 * @param string $waba ID de la cuenta empresarial.
	 * @param string $version Versión de Graph configurada.
	 * @param string $token Credencial de servidor con whatsapp_business_management.
	 * @param array<string,array{id?:string,language:string,category:string}> $allowlist Nombres y metadatos esperados.
	 * @param int $now Instante UTC Unix.
	 * @return array{waba_id:string,checked_at:int,expires_at:int,templates:array<string,array<string,mixed>>}
	 */
	public function read( string $waba, string $version, #[SensitiveParameter] string $token, array $allowlist, int $now ): array {
		if ( 1 !== preg_match( '/^[0-9]{1,30}$/D', $waba ) || 1 !== preg_match( '/^v[0-9]{1,2}\.[0-9]{1,2}$/D', $version )
			|| '' === $token || 1 === preg_match( '/[\x00-\x20\x7F]/', $token ) || $now < 1
			|| array() === $allowlist || count( $allowlist ) > 50 ) {
			throw new RuntimeException( 'invalid_template_read_config' );
		}
		foreach ( $allowlist as $name => $expected ) {
			if ( ! is_string( $name ) || ! TemplateRegistry::valid_name( $name ) || ! is_array( $expected )
				|| ! is_string( $expected['language'] ?? null ) || 1 !== preg_match( '/^[a-z]{2}(?:_[A-Z]{2})?$/D', $expected['language'] )
				|| ! in_array( $expected['category'] ?? null, array( 'UTILITY', 'MARKETING' ), true )
				|| ( isset( $expected['id'] ) && ( ! is_string( $expected['id'] ) || 1 !== preg_match( '/^[0-9]{1,30}$/D', $expected['id'] ) ) ) ) {
				throw new RuntimeException( 'invalid_template_allowlist' );
			}
		}
		$templates = array();
		try {
			foreach ( $allowlist as $name => $expected ) {
				$after = null;
				$cursors = array();
				$found = null;
				for ( $page = 0; $page < self::MAX_PAGES; ++$page ) {
					$query = array( 'fields' => 'id,name,language,category,status,components,parameter_format', 'name' => $name, 'limit' => 100 );
					if ( null !== $after ) { $query['after'] = $after; }
					$url = 'https://graph.facebook.com/' . $version . '/' . $waba . '/message_templates?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 );
					$response = ( $this->request )( $url, $token );
					if ( ! is_array( $response ) || 200 !== ( $response['status'] ?? null ) || ! is_array( $response['body']['data'] ?? null )
						|| isset( $response['body']['error'] ) ) {
						throw new RuntimeException( 'graph_template_read_failed' );
					}
					foreach ( $response['body']['data'] as $row ) {
						if ( ! is_array( $row ) ) { throw new RuntimeException( 'graph_template_read_failed' ); }
						if ( ( $row['name'] ?? null ) !== $name || ( $row['language'] ?? null ) !== $expected['language'] ) { continue; }
						if ( null !== $found || ! is_string( $row['id'] ?? null ) || 1 !== preg_match( '/^[0-9]{1,30}$/D', $row['id'] )
							|| ! is_string( $row['category'] ?? null ) || 1 !== preg_match( '/^[A-Z_]{2,40}$/D', $row['category'] )
							|| ! in_array( $row['status'] ?? null, self::STATUSES, true ) ) {
							throw new RuntimeException( 'graph_template_read_failed' );
						}
						$body = $row['components'] ?? null;
						$seat = SeatTemplate::NAME === $name && SeatTemplate::CATEGORY === $row['category']
							&& 'es_CO' === $row['language'] && 'POSITIONAL' === ( $row['parameter_format'] ?? null )
							&& is_array( $body ) && 1 === count( $body )
							&& 'BODY' === ( $body[0]['type'] ?? null ) && SeatTemplate::BODY === ( $body[0]['text'] ?? null );
						$found = array(
							'name' => $name, 'meta_id' => $row['id'], 'language' => $row['language'], 'category' => $row['category'],
							'status' => strtolower( $row['status'] ),
							'send_allowed' => $seat && 'APPROVED' === $row['status']
								&& $expected['category'] === $row['category'] && ( $expected['id'] ?? null ) === $row['id'],
						);
					}
					$paging = $response['body']['paging'] ?? array();
					if ( ! is_array( $paging ) ) { throw new RuntimeException( 'graph_template_read_failed' ); }
					if ( ! isset( $paging['next'] ) ) { break; }
					$after = $paging['cursors']['after'] ?? null;
					if ( ! is_string( $after ) || '' === $after || strlen( $after ) > 512 || isset( $cursors[ $after ] ) || self::MAX_PAGES - 1 === $page ) {
						throw new RuntimeException( 'graph_template_read_failed' );
					}
					$cursors[ $after ] = true;
				}
				if ( null !== $found ) { $templates[ $name ] = $found; }
			}
		} catch ( Throwable ) {
			// Nunca propaga URL, credencial ni respuesta de Graph.
			throw new RuntimeException( 'graph_template_read_failed' );
		}
		return array( 'waba_id' => $waba, 'checked_at' => $now, 'expires_at' => $now + self::TTL, 'templates' => $templates );
	}
}
