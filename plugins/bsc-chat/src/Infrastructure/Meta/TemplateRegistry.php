<?php
/**
 * Registro de plantillas de Meta con su categoría y estado de aprobación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\TemplateStore;
use Closure;
use Throwable;

/**
 * Lleva, por nombre de plantilla, lo que Meta ha dicho de ella. No llama a la Graph API: quien sube la plantilla es
 * {@see \BSC\Chat\Application\Outreach\SubmitTemplate} con un transporte inyectado, y los cambios de estado llegan como
 * eventos ya autenticados por otra capa ({@see self::apply_meta_status()}).
 *
 * Estados propios: `submitting` (reservada, aún sin respuesta de Meta), `submit_failed` (el envío falló; se puede reintentar),
 * `pending_meta` (en revisión), `approved`, `rejected`, `paused` y `disabled`. Solo `approved` se puede usar para enviar
 * (denegar por omisión). `disabled` es final. Un evento más viejo que el último aplicado se ignora.
 *
 * Una campaña se vincula a su plantilla ({@see self::link_campaign()}). {@see self::gate_campaign()} dice si puede salir y, si
 * no, por qué: una plantilla rechazada, pausada o deshabilitada bloquea todas las campañas que la usan y se informa con el
 * motivo que dio Meta ({@see self::notices()}).
 *
 * La persistencia es opcional: `$persist( array $rows )` se invoca tras cada cambio; si lanza, el cambio se revierte y la
 * operación falla (`unavailable`), de modo que memoria y almacén no divergen.
 */
final class TemplateRegistry implements TemplateStore {
	public const SUBMITTING    = 'submitting';
	public const SUBMIT_FAILED = 'submit_failed';
	public const PENDING       = 'pending_meta';
	public const APPROVED      = 'approved';
	public const REJECTED      = 'rejected';
	public const PAUSED        = 'paused';
	public const DISABLED      = 'disabled';

	/** Estado de Meta (mayúsculas) → estado propio. */
	private const META_STATUS = array(
		'PENDING'   => self::PENDING,
		'IN_APPEAL' => self::PENDING,
		'APPROVED'  => self::APPROVED,
		'REJECTED'  => self::REJECTED,
		'PAUSED'    => self::PAUSED,
		'DISABLED'  => self::DISABLED,
	);

	/** Propósito de la política de salida → categorías que lo respaldan. */
	private const PURPOSES = array(
		'marketing' => array( 'MARKETING' ),
		'service'   => array( 'UTILITY' ),
		'order'     => array( 'UTILITY' ),
	);

	/** Largo máximo del motivo que se conserva de Meta. */
	private const MAX_REASON = 200;

	/**
	 * Plantillas por nombre.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $rows;

	/**
	 * Persistencia opcional.
	 *
	 * @var Closure|null
	 */
	private ?Closure $persist;

	/**
	 * Carga lo ya guardado.
	 *
	 * @param array<string,array<string,mixed>> $rows Plantillas guardadas, por nombre.
	 * @param callable|null                     $persist `fn( array $rows ): void`, o null si solo vive en memoria.
	 */
	public function __construct( array $rows = array(), ?callable $persist = null ) {
		$this->rows    = $rows;
		$this->persist = null === $persist ? null : Closure::fromCallable( $persist );
	}

	/**
	 * Nombre válido de plantilla de Meta: minúsculas, números y guion bajo.
	 *
	 * @param string $name Nombre.
	 */
	public static function valid_name( string $name ): bool {
		return 1 === preg_match( '/^[a-z][a-z0-9_]{2,99}$/D', $name );
	}

	/**
	 * Reserva el nombre antes de hablar con Meta. Repetir con el mismo borrador y el mismo contenido devuelve `exists` (o `retry`
	 * si falló antes). El mismo nombre con otro contenido no se da por conciliado: es `conflict` y pide revisión.
	 *
	 * @param array{name:string,category:string,language:string,draft_id:string,text:string,variables:list<string>} $template Plantilla.
	 * @param int                                                                                                   $now Instante UTC.
	 * @return string `reserved`, `retry` o `exists`.
	 * @throws OperationRejected `invalid_request`, `conflict` (otro borrador o contenido usa el nombre) o `unavailable`.
	 */
	public function reserve( array $template, int $now ): string {
		$name = $template['name'];
		if ( ! self::valid_name( $name ) || ! in_array( $template['category'], self::CATEGORIES, true ) || 1 !== preg_match( '/^[a-z]{2}(?:_[A-Z]{2})?$/D', $template['language'] )
			|| '' === $template['draft_id'] || '' === $template['text'] || $now < 1 ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$row = $this->rows[ $name ] ?? null;
		if ( null !== $row ) {
			if ( $row['draft_id'] !== $template['draft_id'] || $row['text'] !== $template['text'] || $row['language'] !== $template['language']
				|| $row['variables'] !== $template['variables'] || ( ! $row['category_changed'] && $row['category'] !== $template['category'] ) ) {
				throw new OperationRejected( 'conflict' );
			}
			if ( self::SUBMIT_FAILED !== $row['status'] ) {
				return 'exists';
			}
			$row['status']     = self::SUBMITTING;
			$row['updated_at'] = $now;
			$this->write( $name, $row );
			return 'retry';
		}
		$this->write(
			$name,
			array(
				'name'             => $name,
				'category'         => $template['category'],
				'language'         => $template['language'],
				'draft_id'         => $template['draft_id'],
				'text'             => $template['text'],
				'variables'        => $template['variables'],
				'status'           => self::SUBMITTING,
				'meta_id'          => null,
				'reason'           => null,
				'category_changed' => false,
				'created_at'       => $now,
				'updated_at'       => $now,
				'last_event_at'    => 0,
				'campaigns'        => array(),
			)
		);
		return 'reserved';
	}

	/**
	 * Anota la respuesta de Meta al envío.
	 *
	 * @param string      $name Plantilla reservada.
	 * @param string      $meta_id Identificador de Meta.
	 * @param string      $status Estado de Meta (`PENDING`, `APPROVED`, `REJECTED`…).
	 * @param string|null $category Categoría con la que Meta la dejó.
	 * @param int         $now Instante UTC.
	 * @throws OperationRejected `not_found`, `conflict` (no estaba reservada), `invalid_request` o `unavailable`.
	 */
	public function submitted( string $name, string $meta_id, string $status, ?string $category, int $now ): void {
		$row = $this->rows[ $name ] ?? null;
		if ( null === $row ) {
			throw new OperationRejected( 'not_found' );
		}
		if ( self::SUBMITTING !== $row['status'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$own = self::META_STATUS[ strtoupper( $status ) ] ?? null;
		if ( null === $own || 1 !== preg_match( '/^[A-Za-z0-9_-]{1,64}$/D', $meta_id ) || ( null !== $category && ! in_array( $category, self::CATEGORIES, true ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$row['status']           = $own;
		$row['meta_id']          = $meta_id;
		$row['category_changed'] = null !== $category && $category !== $row['category'];
		$row['category']         = $category ?? $row['category'];
		$row['updated_at']       = $now;
		$this->write( $name, $row );
	}

	/**
	 * Marca que el envío a Meta falló, para poder reintentarlo.
	 *
	 * @param string $name Plantilla reservada.
	 * @param int    $now Instante UTC.
	 * @throws OperationRejected `not_found`, `conflict` o `unavailable`.
	 */
	public function submit_failed( string $name, int $now ): void {
		$row = $this->rows[ $name ] ?? null;
		if ( null === $row ) {
			throw new OperationRejected( 'not_found' );
		}
		if ( self::SUBMITTING !== $row['status'] ) {
			throw new OperationRejected( 'conflict' );
		}
		$row['status']     = self::SUBMIT_FAILED;
		$row['updated_at'] = $now;
		$this->write( $name, $row );
	}

	/**
	 * Aplica un cambio de estado que Meta notificó (la autenticidad del evento se comprueba antes, en otra capa).
	 *
	 * @param string      $name Plantilla.
	 * @param string|null $meta_id Identificador que trae el evento; si la plantilla ya tiene uno, debe coincidir.
	 * @param string      $status Estado de Meta.
	 * @param string|null $reason Motivo que informa Meta.
	 * @param string|null $category Categoría vigente según Meta.
	 * @param int         $at Instante UTC del evento.
	 * @return string `applied`, `stale`, `unknown_template`, `unknown_status`, `id_mismatch`, `not_submitted` o `closed`.
	 * @throws OperationRejected `unavailable`.
	 */
	public function apply_meta_status( string $name, ?string $meta_id, string $status, ?string $reason, ?string $category, int $at ): string {
		$row = $this->rows[ $name ] ?? null;
		if ( null === $row ) {
			return 'unknown_template';
		}
		$own = self::META_STATUS[ strtoupper( $status ) ] ?? null;
		if ( null === $own || ( null !== $category && ! in_array( $category, self::CATEGORIES, true ) ) ) {
			return 'unknown_status'; // Un estado que no se conoce jamás se interpreta como aprobado.
		}
		if ( in_array( $row['status'], array( self::SUBMITTING, self::SUBMIT_FAILED ), true ) ) {
			return 'not_submitted';
		}
		if ( self::DISABLED === $row['status'] ) {
			return 'closed';
		}
		if ( null !== $row['meta_id'] && ( null === $meta_id || $meta_id !== $row['meta_id'] ) ) {
			return 'id_mismatch';
		}
		if ( $at <= $row['last_event_at'] ) {
			return 'stale';
		}
		$row['status']           = $own;
		$row['reason']           = self::clean_reason( $reason );
		$row['category_changed'] = $row['category_changed'] || ( null !== $category && $category !== $row['category'] );
		$row['category']         = $category ?? $row['category'];
		$row['last_event_at']    = $at;
		$row['updated_at']       = $at;
		$this->write( $name, $row );
		return 'applied';
	}

	/**
	 * Una plantilla, sin el texto de otras campañas ni datos privados.
	 *
	 * @param string $name Nombre.
	 * @return array<string,mixed>|null
	 */
	public function get( string $name ): ?array {
		return $this->rows[ $name ] ?? null;
	}

	/**
	 * Todo lo guardado, para persistir.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function export(): array {
		return $this->rows;
	}

	/**
	 * Nombres aprobados que respaldan un propósito de la política de salida ({@see ChannelPolicy}).
	 *
	 * @param string $purpose `marketing`, `service` u `order`.
	 * @return list<string>
	 */
	public function approved_names( string $purpose ): array {
		$names = array();
		foreach ( $this->rows as $name => $row ) {
			if ( self::APPROVED === $row['status'] && in_array( $row['category'], self::PURPOSES[ $purpose ] ?? array(), true ) ) {
				$names[] = (string) $name;
			}
		}
		sort( $names );
		return $names;
	}

	/**
	 * Vincula una campaña a la plantilla que usará.
	 *
	 * @param string $campaign_id Campaña (8 a 64 letras, números y guiones).
	 * @param string $name Plantilla existente.
	 * @throws OperationRejected `invalid_request`, `not_found`, `conflict` (plantilla deshabilitada) o `unavailable`.
	 */
	public function link_campaign( string $campaign_id, string $name ): void {
		if ( 1 !== preg_match( '/^[A-Za-z0-9-]{8,64}$/D', $campaign_id ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
		$row = $this->rows[ $name ] ?? null;
		if ( null === $row ) {
			throw new OperationRejected( 'not_found' );
		}
		if ( self::DISABLED === $row['status'] ) {
			throw new OperationRejected( 'conflict' );
		}
		foreach ( $this->rows as $other => $candidate ) {
			if ( $other !== $name && in_array( $campaign_id, $candidate['campaigns'], true ) ) {
				throw new OperationRejected( 'conflict' ); // Una campaña usa una sola plantilla.
			}
		}
		if ( ! in_array( $campaign_id, $row['campaigns'], true ) ) {
			$row['campaigns'][] = $campaign_id;
			$this->write( $name, $row );
		}
	}

	/**
	 * Si una campaña puede salir con su plantilla, y si no, por qué. Se consulta justo antes de cada envío.
	 *
	 * @param string      $campaign_id Campaña.
	 * @param string|null $body Texto vigente de la campaña; si se da y no es el aprobado, bloquea con `template_changed`.
	 * @return array{send:bool,code:string,template:string|null,status:string|null,reason:string|null}
	 */
	public function gate_campaign( string $campaign_id, ?string $body = null ): array {
		foreach ( $this->rows as $name => $row ) {
			if ( ! in_array( $campaign_id, $row['campaigns'], true ) ) {
				continue;
			}
			$status = (string) $row['status'];
			if ( self::APPROVED === $status && null !== $body && trim( $body ) !== trim( (string) $row['text'] ) ) {
				return array(
					'send'     => false,
					'code'     => 'template_changed',
					'template' => (string) $name,
					'status'   => $status,
					'reason'   => null,
				);
			}
			return array(
				'send'     => self::APPROVED === $status,
				'code'     => match ( $status ) {
					self::APPROVED => 'ok',
					self::REJECTED => 'template_rejected',
					self::PAUSED   => 'template_paused',
					self::DISABLED => 'template_disabled',
					default        => 'template_pending',
				},
				'template' => (string) $name,
				'status'   => $status,
				'reason'   => in_array( $status, array( self::REJECTED, self::PAUSED, self::DISABLED ), true ) ? $row['reason'] : null,
			);
		}
		return array(
			'send'     => false,
			'code'     => 'no_template',
			'template' => null,
			'status'   => null,
			'reason'   => null,
		);
	}

	/**
	 * Campañas bloqueadas por su plantilla, para mostrarlas al equipo.
	 *
	 * @return list<array{campaign:string,code:string,template:string,status:string,reason:string|null}>
	 */
	public function notices(): array {
		$notices = array();
		foreach ( $this->rows as $row ) {
			if ( ! in_array( $row['status'], array( self::REJECTED, self::PAUSED, self::DISABLED ), true ) ) {
				continue;
			}
			foreach ( $row['campaigns'] as $campaign ) {
				$gate      = $this->gate_campaign( $campaign );
				$notices[] = array(
					'campaign' => (string) $campaign,
					'code'     => $gate['code'],
					'template' => (string) $row['name'],
					'status'   => (string) $row['status'],
					'reason'   => $row['reason'],
				);
			}
		}
		usort( $notices, static fn( array $a, array $b ): int => array( $a['campaign'], $a['template'] ) <=> array( $b['campaign'], $b['template'] ) );
		return $notices;
	}

	/**
	 * Guarda una fila y persiste; si falla, deja todo como estaba.
	 *
	 * @param string              $name Plantilla.
	 * @param array<string,mixed> $row Fila nueva.
	 * @throws OperationRejected `unavailable`.
	 */
	private function write( string $name, array $row ): void {
		$before              = $this->rows;
		$this->rows[ $name ] = $row;
		if ( null === $this->persist ) {
			return;
		}
		try {
			( $this->persist )( $this->rows );
		} catch ( Throwable ) {
			$this->rows = $before;
			throw new OperationRejected( 'unavailable' );
		}
	}

	/**
	 * Motivo de Meta en una sola línea de texto plano y de largo acotado.
	 *
	 * @param string|null $reason Texto recibido.
	 */
	private static function clean_reason( ?string $reason ): ?string {
		if ( null === $reason ) {
			return null;
		}
		$text = trim( (string) preg_replace( '/[\s\x00-\x1F\x7F]+/u', ' ', $reason ) );
		$text = mb_substr( $text, 0, self::MAX_REASON );
		return '' === $text || 1 !== preg_match( '//u', $text ) ? null : $text;
	}
}
