<?php
/** Presupuesto multimedia compartido con la admisión de texto. */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Application\Assistant\Admission;
use BSC\Chat\Ports\UsageStore;
use Throwable;

/** Reserva primero en las cuotas globales y después en el libro de uso. */
final class MediaUsageStore implements UsageStore {
	/** Operaciones reservadas por esta instancia, para impedir conciliaciones ajenas. */
	private array $owned = array();

	public function __construct( private readonly UsageStore $inner, private readonly Admission $admission, private readonly bool $voice = false ) {}

	public function reserve( string $thread, string $request, string $period, int $amount, int $daily, int $limit, int $failures ): bool {
		$op = $this->operation( $thread, $request );
		try {
			if ( isset( $this->owned[ $op ] ) || ! $this->admission->reserve_media( $thread, $op, $amount, $limit ) ) {
				return false;
			}
			// Un rechazo explícito no inició una llamada al proveedor. La conciliación
			// ajusta únicamente esta admisión a lo que conste en el libro durable.
			if ( ! $this->inner->reserve( $thread, $op, $period, $amount, $daily, $limit, $this->voice ? PHP_INT_MAX : $failures ) ) {
				$this->admission->settle( $thread, $op );
				return false;
			}
			$this->owned[ $op ] = true;
			return true;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	public function settle( string $thread, string $request, ?int $cost, ?int $input, ?int $output, int $latency, string $model, string $version, bool $failed ): void {
		$op = $this->operation( $thread, $request );
		if ( ! isset( $this->owned[ $op ] ) ) {
			return;
		}
		// Una excepción conserva ambas reservas. Solo se libera después de persistir el uso.
		$this->inner->settle( $thread, $op, $failed && $this->voice ? null : $cost, $input, $output, $latency, $model, $version, $this->voice ? false : $failed );
		unset( $this->owned[ $op ] );
		$this->admission->settle( $thread, $op );
	}

	private function operation( string $thread, string $request ): string {
		return 'media-budget:' . hash( 'sha256', pack( 'N', strlen( $thread ) ) . $thread . $request );
	}
}
