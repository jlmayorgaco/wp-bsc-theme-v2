<?php
/**
 * Explicación de políticas de devoluciones vigentes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Ports\ReplyComposer;
use DateTimeImmutable;

/** Explica la política general y deriva los casos particulares. */
final readonly class ExplainReturns {
	/**
	 * Recibe la política de negocio y la fecha de consulta.
	 *
	 * @param ReplyComposer        $copy Mensajes públicos.
	 * @param array<string, mixed> $policy Política con fuente, revisión y vigencia.
	 * @param DateTimeImmutable    $today Fecha de consulta del servidor.
	 */
	public function __construct( private ReplyComposer $copy, private array $policy, private DateTimeImmutable $today ) {}

	/**
	 * Explica condiciones generales o solicita atención privada.
	 *
	 * @param bool $specific_order Si la persona solicita devolver un pedido concreto.
	 * @throws \InvalidArgumentException Si falta el mensaje público de ayuda.
	 */
	public function handle( bool $specific_order = false ): string {
		if ( $specific_order || ! ExplainShipping::valid_policy( $this->policy, $this->today ) || ! is_string( $this->policy['text'] ?? null ) ) {
			return $this->copy->render( 'handoff' );
		}
		return $this->policy['text'];
	}
}
