<?php
/**
 * Registro cerrado de acciones del asistente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Domain\Inbox\Conversation;
use Closure;

/** Solo ejecuta manejadores registrados por el servidor. */
final class ActionRegistry {
	/**
	 * Acciones comerciales autorizadas.
	 *
	 * @var array<string,Closure(SafeContext,Conversation):?string>
	 */
	private array $actions = array();

	/**
	 * Registra acciones que verifican sus propios hechos comerciales.
	 *
	 * @param array<string,callable(SafeContext,Conversation):?string> $actions Acciones por intención.
	 */
	public function __construct( array $actions = array() ) {
		foreach ( $actions as $name => $action ) {
			if ( null !== Intent::tryFrom( $name ) && Intent::Human->value !== $name ) {
				$this->actions[ $name ] = Closure::fromCallable( $action );
			}
		}
	}

	/**
	 * Devuelve texto aprobado o ausencia de acción verificable.
	 *
	 * @param Intent       $intent Intención local o validada.
	 * @param SafeContext  $context Texto autorizado.
	 * @param Conversation $thread Hilo vigente.
	 */
	public function execute( Intent $intent, SafeContext $context, Conversation $thread ): ?string {
		return isset( $this->actions[ $intent->value ] ) ? ( $this->actions[ $intent->value ] )( $context, $thread ) : null;
	}
}
