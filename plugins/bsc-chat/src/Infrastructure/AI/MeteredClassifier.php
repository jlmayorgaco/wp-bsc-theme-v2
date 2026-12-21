<?php
/**
 * Clasificación con cuota previa y conciliación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Application\Assistant\GuardBudget;
use BSC\Chat\Domain\Assistant\AssistantPolicy;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\IntentClassifier;
use BSC\Chat\Ports\UsageStore;
use Closure;
use Throwable;

/** Envuelve el proveedor con límites persistentes y respuesta humana ante fallos. */
final readonly class MeteredClassifier implements IntentClassifier {
	/**
	 * Asocia una única solicitud medible con el modelo, la conversación y el día de negocio.
	 *
	 * @param IntentClassifier $provider Clasificador remoto.
	 * @param UsageStore       $store Registro compartido.
	 * @param Clock            $clock Reloj de negocio.
	 * @param GuardBudget      $budget Límites configurados.
	 * @param string           $thread Conversación interna.
	 * @param string           $request Identificador estable del turno.
	 * @param string           $model Modelo configurado.
	 * @param string           $version Versión del contrato.
	 * @param Closure|null     $usage Lector de tokens del proveedor.
	 * @phpstan-param (Closure(): (?array{prompt_tokens:int,completion_tokens:int}))|null $usage
	 */
	public function __construct(
		private IntentClassifier $provider,
		private UsageStore $store,
		private Clock $clock,
		private GuardBudget $budget,
		private string $thread,
		private string $request,
		private string $model,
		private string $version,
		private ?Closure $usage = null
	) {}

	/**
	 * Resuelve reglas locales antes de reservar cuota.
	 *
	 * @param SafeContext $context Texto autorizado.
	 */
	public function classify( #[\SensitiveParameter] SafeContext $context ): Intent {
		if ( ( new AssistantPolicy() )->is_opt_out( $context ) ) {
			return Intent::Human;
		}
		$local = ( new LocalRules() )->classify( $context );
		if ( null !== $local ) {
			return $local;
		}
		try {
			if ( ! $this->budget->enabled() || ! $this->store->reserve(
				$this->thread,
				$this->request,
				$this->budget->period( $this->clock->now() ),
				$this->budget->reservation,
				$this->budget->daily,
				$this->budget->thread,
				$this->budget->failures
			) ) {
				return Intent::Human;
			}
			$start  = hrtime( true );
			$cost   = null;
			$input  = null;
			$output = null;
			$failed = false;
			try {
				$intent = $this->provider->classify( $context );
				$usage  = null !== $this->usage ? ( $this->usage )() : null;
				$failed = null === $usage;
				if ( null !== $usage ) {
					$input  = $usage['prompt_tokens'];
					$output = $usage['completion_tokens'];
					$cost   = $this->budget->cost( $input, $output );
				}
			} catch ( Throwable $error ) {
				// Costo incierto: la reserva completa permanece y no se repite la llamada.
				$failed = true;
				$intent = Intent::Human;
				$cost   = null;
				$input  = null;
				$output = null;
			}
			$this->store->settle(
				$this->thread,
				$this->request,
				$cost,
				$input,
				$output,
				(int) ceil( ( hrtime( true ) - $start ) / 1000000 ),
				$this->model,
				$this->version,
				$failed
			);
			return $intent;
		} catch ( Throwable $error ) {
			// Una reserva sin conciliar permanece consumida y no se reintenta.
			return Intent::Human;
		}
	}
}
