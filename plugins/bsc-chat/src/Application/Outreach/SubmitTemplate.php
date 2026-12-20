<?php
/**
 * Registra como plantilla de Meta un borrador aprobado por una persona.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Infrastructure\Meta\TemplateRegistry;
use Closure;
use Throwable;

/**
 * Pasos: (1) el borrador debe estar aprobado y con el sello intacto ({@see DraftCopy::verified()}); (2) se reserva el nombre en
 * el registro; (3) se envía a Meta por un transporte inyectado; (4) se anota la respuesta. La plantilla queda `pending_meta`
 * (en espera de Meta) y no se puede usar hasta que Meta la apruebe ({@see TemplateRegistry::apply_meta_status()}).
 *
 * Esta clase no conoce la Graph API ni credenciales: el transporte es `Closure( array $payload ): array{id:string,status:string,category?:string}`
 * y el adaptador real debe enviar el payload a `/{waba}/message_templates`. Si el transporte falla o responde algo fuera de
 * contrato, la reserva queda `submit_failed` (se puede reintentar con el mismo borrador) y nada se da por registrado en Meta.
 *
 * Reglas: solo `MARKETING` o `UTILITY`; una plantilla con cupón o vigencia (promoción) no puede declararse `UTILITY`. El nombre
 * es determinista (`bsc_<objetivo>_<id del borrador>`), de modo que repetir el envío es idempotente.
 */
final class SubmitTemplate {
	/** Idioma de las plantillas. */
	public const LANGUAGE = 'es_CO';

	/**
	 * Transporte hacia Meta.
	 *
	 * @var Closure(array<string,mixed>):mixed
	 */
	private Closure $transport;

	/**
	 * Inyecta las dependencias.
	 *
	 * @param DraftCopy        $drafts Redacción y verificación de la aprobación.
	 * @param TemplateRegistry $registry Registro de plantillas.
	 * @param callable         $transport `fn( array $payload ): array{id:string,status:string,category?:string}`.
	 */
	public function __construct(
		private readonly DraftCopy $drafts,
		private readonly TemplateRegistry $registry,
		callable $transport
	) {
		$this->transport = Closure::fromCallable( $transport );
	}

	/**
	 * Envía el borrador aprobado.
	 *
	 * @param array<string,mixed> $draft Borrador aprobado por una persona.
	 * @param string              $category `MARKETING` o `UTILITY`.
	 * @param int                 $now Instante UTC.
	 * @return array{status:string,template:string|null,reason:string}
	 *         `status`: `submitted`, `exists` (ya registrada), `rejected` (no cumple) o `unavailable` (Meta o el almacén fallaron).
	 */
	public function submit( array $draft, string $category, int $now ): array {
		$meta = $this->drafts->meta_text( $draft );
		if ( null === $meta ) {
			return $this->result( 'rejected', null, 'not_approved' );
		}
		if ( ! in_array( $category, TemplateRegistry::CATEGORIES, true ) ) {
			return $this->result( 'rejected', null, 'invalid_category' );
		}
		if ( 'UTILITY' === $category && array() !== array_intersect( $draft['variables'], array( 'code', 'expires', 'recommendation' ) ) ) {
			return $this->result( 'rejected', null, 'category_mismatch' ); // Una promoción es marketing; Meta la reclasificaría.
		}
		$name = 'bsc_' . $draft['goal'] . '_' . substr( (string) preg_replace( '/[^a-f0-9]/', '', $draft['id'] ), 0, 12 );
		try {
			$state = $this->registry->reserve(
				array(
					'name'      => $name,
					'category'  => $category,
					'language'  => self::LANGUAGE,
					'draft_id'  => $draft['id'],
					'text'      => $meta['text'],
					'variables' => $draft['variables'],
				),
				$now
			);
		} catch ( OperationRejected $rejected ) {
			return $this->result( 'conflict' === $rejected->reason ? 'rejected' : 'unavailable', null, $rejected->reason );
		}
		if ( 'exists' === $state ) {
			return $this->result( 'exists', $name, 'already_registered' );
		}
		$payload = array(
			'name'       => $name,
			'language'   => self::LANGUAGE,
			'category'   => $category,
			'components' => array(
				array_filter(
					array(
						'type'    => 'BODY',
						'text'    => $meta['text'],
						'example' => array() === $meta['examples'] ? null : array( 'body_text' => array( $meta['examples'] ) ),
					),
					static fn( mixed $value ): bool => null !== $value
				),
			),
		);
		try {
			$reply = ( $this->transport )( $payload );
		} catch ( Throwable ) {
			$reply = null;
		}
		$id     = is_array( $reply ) ? ( $reply['id'] ?? null ) : null;
		$status = is_array( $reply ) ? ( $reply['status'] ?? null ) : null;
		$cat    = is_array( $reply ) ? ( $reply['category'] ?? null ) : null;
		if ( ! is_string( $id ) || ! is_string( $status ) || ( null !== $cat && ! is_string( $cat ) ) ) {
			$this->fail( $name, $now );
			return $this->result( 'unavailable', $name, 'meta_unavailable' );
		}
		try {
			$this->registry->submitted( $name, $id, $status, $cat, $now );
		} catch ( OperationRejected ) {
			$this->fail( $name, $now );
			return $this->result( 'unavailable', $name, 'meta_unavailable' );
		}
		return $this->result( 'submitted', $name, 'ok' );
	}

	/**
	 * Deja la reserva en `submit_failed`; si ni eso se puede guardar, el nombre queda reservado y un reintento lo reconcilia.
	 *
	 * @param string $name Plantilla.
	 * @param int    $now Instante UTC.
	 */
	private function fail( string $name, int $now ): void {
		try {
			$this->registry->submit_failed( $name, $now );
		} catch ( OperationRejected ) {
			return; // El registro ya la tiene en otro estado: no hay nada que revertir.
		}
	}

	/**
	 * Resultado público.
	 *
	 * @param string      $status Estado.
	 * @param string|null $template Nombre de la plantilla.
	 * @param string      $reason Motivo.
	 * @return array{status:string,template:string|null,reason:string}
	 */
	private function result( string $status, ?string $template, string $reason ): array {
		return array(
			'status'   => $status,
			'template' => $template,
			'reason'   => $reason,
		);
	}
}
