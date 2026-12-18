<?php
/**
 * Recepción durable de hechos normalizados.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Application\Data\ChannelEvent;
use BSC\Chat\Ports\EventStore;
use Closure;

/** Persiste cada hecho y su trabajo antes de confirmar el lote. */
final class IngestBatch {
	/**
	 * Recibe el registro de eventos y su codificador.
	 *
	 * @param EventStore $events Registro durable con trabajo transaccional.
	 * @param Closure    $encode Codificador del hecho autenticado.
	 * @phpstan-param Closure(ChannelEvent):string $encode
	 */
	public function __construct( private readonly EventStore $events, private readonly Closure $encode ) {}

	/**
	 * Un fallo deja que el proveedor repita el lote. Los hechos ya confirmados se deduplican.
	 *
	 * @param ChannelEvent[] $batch Hechos autenticados por el adaptador.
	 * @return list<string> Referencias confirmadas, incluidas las repetidas.
	 */
	public function handle( array $batch ): array {
		$ids = array();
		foreach ( $batch as $item ) {
			$event = $item->event;
			$ids[] = $this->events->record(
				$event->channel,
				$event->account,
				$event->event_id,
				$item->kind,
				( $this->encode )( $item ),
				'meta_ingest_' . $event->channel
			);
		}
		return $ids;
	}
}
