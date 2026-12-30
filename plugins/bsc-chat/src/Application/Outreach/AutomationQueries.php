<?php
/**
 * Automatizaciones de seguimiento: lista con interruptor, espera, plantilla y embudo (ADM08).
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Ports\FollowupStore;
use Closure;
use Throwable;

/**
 * Once automatizaciones, todas apagadas de origen. Esta clase no conoce la base de datos ni a Meta: recibe cuatro piezas por
 * función, que el módulo conecta (plan en docs/chat-bsc/evidencia/ADM08.md):
 *
 * - `settings( scope )`: `array{version:int,items:array<string,array{enabled:bool,delay_minutes:int,template_name:?string}>}`.
 * - `save( scope, state )`: guarda el estado completo (la versión ya viene incrementada).
 * - `template_status( scope, name )`: `approved`, `pending_meta`, `rejected` o null si no existe.
 * - `cancel( scope, key )`: cancela lo agendado de esa automatización y devuelve cuántos trabajos canceló.
 * - `funnel( scope )` (opcional): `array<string,array{sent,delivered,replies,sales}>`; un valor null significa «sin dato».
 *
 * Reglas: encender exige plantilla aprobada cuando el canal la pide (WhatsApp); apagar cancela lo agendado en la misma
 * transacción; un dato que no existe nunca se entrega como cero; las respuestas no llevan datos de una persona.
 */
final class AutomationQueries {
	/** Espera mínima y máxima, en minutos (15 minutos a 90 días). */
	public const DELAY_MIN = 15;
	public const DELAY_MAX = 129600;

	/**
	 * Catálogo: etiqueta, disparador, propósito de la agenda y espera inicial en minutos.
	 *
	 * @var array<string,array{label:string,trigger:string,purpose:string,delay:int}>
	 */
	public const CATALOG = array(
		'cart'            => array(
			'label'   => 'Carrito abandonado',
			'trigger' => 'Dejó productos en el carrito y no pagó.',
			'purpose' => 'cart',
			'delay'   => 60,
		),
		'payment_failed'  => array(
			'label'   => 'Pago fallido',
			'trigger' => 'El pago no se completó.',
			'purpose' => 'payment',
			'delay'   => 30,
		),
		'repurchase'      => array(
			'label'   => 'Recompra',
			'trigger' => 'Pasaron los días de uso de lo que compró.',
			'purpose' => 'replenish',
			'delay'   => 43200,
		),
		'not_bought'      => array(
			'label'   => 'Preguntó y no compró',
			'trigger' => 'Consultó y no compró en las siguientes 20 a 23 horas.',
			'purpose' => 'replenish',
			'delay'   => 1200,
		),
		'welcome'         => array(
			'label'   => 'Bienvenida',
			'trigger' => 'Hizo su primera compra.',
			'purpose' => 'replenish',
			'delay'   => 2880,
		),
		'reactivation'    => array(
			'label'   => 'Reactivación',
			'trigger' => 'Lleva mucho tiempo sin comprar.',
			'purpose' => 'replenish',
			'delay'   => 129600,
		),
		'points_expiring' => array(
			'label'   => 'Puntos por vencer',
			'trigger' => 'Tiene puntos que vencen pronto.',
			'purpose' => 'replenish',
			'delay'   => 20160,
		),
		'birthday'        => array(
			'label'   => 'Cumpleaños',
			'trigger' => 'Es su cumpleaños.',
			'purpose' => 'replenish',
			'delay'   => 15,
		),
		'review'          => array(
			'label'   => 'Reseña',
			'trigger' => 'Recibió su pedido y aún no opinó.',
			'purpose' => 'review',
			'delay'   => 7200,
		),
		'restock'         => array(
			'label'   => 'Reposición',
			'trigger' => 'Un producto que pidió volvió a tener existencias.',
			'purpose' => 'replenish',
			'delay'   => 15,
		),
		'cod'             => array(
			'label'   => 'Contraentrega',
			'trigger' => 'Pidió contraentrega: confirmar antes de enviar.',
			'purpose' => 'shipping',
			'delay'   => 30,
		),
	);

	/**
	 * Lee el estado guardado.
	 *
	 * @var Closure
	 */
	private Closure $settings;
	/**
	 * Guarda el estado.
	 *
	 * @var Closure
	 */
	private Closure $save;
	/**
	 * Consulta el estado de una plantilla.
	 *
	 * @var Closure
	 */
	private Closure $template_status;
	/**
	 * Cancela lo agendado.
	 *
	 * @var Closure
	 */
	private Closure $cancel;
	/**
	 * Calcula el embudo.
	 *
	 * @var Closure|null
	 */
	private ?Closure $funnel;

	/**
	 * Recibe la agenda (solo para su transacción) y las piezas que conecta el módulo.
	 *
	 * @param FollowupStore $store Agenda: aporta la transacción.
	 * @param callable      $settings `fn( array $scope ): array{version:int,items:array}`.
	 * @param callable      $save `fn( array $scope, array $state ): void`.
	 * @param callable      $template_status `fn( array $scope, string $name ): ?string`.
	 * @param callable      $cancel `fn( array $scope, string $key ): int`.
	 * @param callable|null $funnel `fn( array $scope ): array<string,array<string,?int>>`.
	 */
	public function __construct( private readonly FollowupStore $store, callable $settings, callable $save, callable $template_status, callable $cancel, ?callable $funnel = null ) {
		$this->settings        = Closure::fromCallable( $settings );
		$this->save            = Closure::fromCallable( $save );
		$this->template_status = Closure::fromCallable( $template_status );
		$this->cancel          = Closure::fromCallable( $cancel );
		$this->funnel          = null === $funnel ? null : Closure::fromCallable( $funnel );
	}

	/**
	 * Lista las once automatizaciones con su estado y su embudo.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado.
	 * @return array{version:int,items:list<array<string,mixed>>}
	 * @throws OperationRejected `unavailable` si el estado guardado no tiene la forma esperada.
	 */
	public function list( array $scope ): array {
		$state  = $this->state( $scope );
		$funnel = $this->funnel_for( $scope );
		$items  = array();
		foreach ( self::CATALOG as $key => $entry ) {
			$item    = $this->item( $state['items'][ $key ] ?? array(), $entry );
			$missing = $this->missing( $scope, $item );
			$items[] = array(
				'key'             => $key,
				'label'           => $entry['label'],
				'trigger'         => $entry['trigger'],
				'channel'         => $scope['channel'],
				'enabled'         => $item['enabled'],
				'delay_minutes'   => $item['delay_minutes'],
				'template_name'   => $item['template_name'],
				'template_status' => null === $item['template_name'] ? null : ( $this->status_of( $scope, $item['template_name'] ) ),
				'requires'        => $this->requires_template( $scope ),
				'can_enable'      => array() === $missing,
				'missing'         => $missing,
				'funnel'          => $this->funnel_item( $funnel[ $key ] ?? null ),
			);
		}
		return array(
			'version' => $state['version'],
			'items'   => $items,
		);
	}

	/**
	 * Cambia el interruptor, la espera o la plantilla de una automatización.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito autorizado.
	 * @param string                                     $key Automatización.
	 * @param array<string,mixed>                        $changes `version` y al menos uno de `enabled`, `delay_minutes`, `template_name`.
	 * @return array{version:int,item:array<string,mixed>,cancelled:int}
	 * @throws OperationRejected `not_found`, `invalid_request`, `conflict` (versión vieja o falta la plantilla aprobada) o `unavailable`.
	 */
	public function update( array $scope, string $key, array $changes ): array {
		if ( ! isset( self::CATALOG[ $key ] ) ) {
			throw new OperationRejected( 'not_found' );
		}
		$this->validate( $changes );
		$result = $this->store->transaction(
			function () use ( $scope, $key, $changes ): array {
				$state = $this->state( $scope );
				if ( $state['version'] !== $changes['version'] ) {
					throw new OperationRejected( 'conflict' );
				}
				$before = $this->item( $state['items'][ $key ] ?? array(), self::CATALOG[ $key ] );
				$after  = $before;
				foreach ( array( 'enabled', 'delay_minutes', 'template_name' ) as $field ) {
					if ( array_key_exists( $field, $changes ) ) {
						$after[ $field ] = $changes[ $field ];
					}
				}
				if ( $after['enabled'] && array() !== $this->missing( $scope, $after ) ) {
					throw new OperationRejected( 'conflict' );
				}
				$state['items'][ $key ] = $after;
				++$state['version'];
				$this->write( $scope, $state );
				$cancelled = 0;
				if ( $before['enabled'] && ! $after['enabled'] ) {
					try {
						$cancelled = (int) ( $this->cancel )( $scope, $key );
					} catch ( OperationRejected $error ) {
						throw $error;
					} catch ( Throwable ) {
						throw new OperationRejected( 'unavailable' );
					}
				}
				return array(
					'version'   => $state['version'],
					'item'      => $after,
					'cancelled' => max( 0, $cancelled ),
				);
			}
		);
		return $result;
	}

	/**
	 * Cancela los trabajos pendientes de un propósito exclusivo de la agenda. Ayuda para el módulo: solo sirve para propósitos que
	 * ninguna otra automatización comparte (`cart`, `payment`, `review`, `shipping`); los demás los separa quien conecta `cancel`.
	 *
	 * @param FollowupStore                              $store Agenda.
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $purpose Propósito de la agenda.
	 * @return int Trabajos cancelados.
	 */
	public static function cancel_pending( FollowupStore $store, array $scope, string $purpose ): int {
		$count = 0;
		foreach ( array( 'scheduled', 'held', 'blocked' ) as $status ) {
			$cursor = null;
			do {
				$query = array(
					'status' => $status,
					'limit'  => 50,
				);
				if ( null !== $cursor ) {
					$query['cursor'] = $cursor;
				}
				$page = $store->jobs( $scope, $query );
				foreach ( $page['items'] as $job ) {
					if ( ( $job['purpose'] ?? null ) !== $purpose ) {
						continue;
					}
					$job['status']  = 'cancelled';
					$job['reason']  = 'cancelled_by_operator';
					$job['version'] = (int) $job['version'] + 1;
					$store->save_job( $scope, $job );
					++$count;
				}
				$cursor = $page['next_cursor'] ?? null;
			} while ( null !== $cursor );
		}
		return $count;
	}

	/**
	 * Valida la forma del cambio.
	 *
	 * @param array<string,mixed> $changes Cambio pedido.
	 * @throws OperationRejected Si la forma es inválida.
	 */
	private function validate( array $changes ): void {
		$fields = array( 'enabled', 'delay_minutes', 'template_name' );
		if ( array() !== array_diff( array_keys( $changes ), array_merge( array( 'version' ), $fields ) )
			|| ! is_int( $changes['version'] ?? null ) || $changes['version'] < 1
			|| array() === array_intersect( array_keys( $changes ), $fields )
			|| ( array_key_exists( 'enabled', $changes ) && ! is_bool( $changes['enabled'] ) )
			|| ( array_key_exists( 'delay_minutes', $changes ) && ( ! is_int( $changes['delay_minutes'] ) || $changes['delay_minutes'] < self::DELAY_MIN || $changes['delay_minutes'] > self::DELAY_MAX ) )
			|| ( array_key_exists( 'template_name', $changes ) && null !== $changes['template_name']
				&& ( ! is_string( $changes['template_name'] ) || 1 !== preg_match( '/^[a-z0-9_]{1,128}$/D', $changes['template_name'] ) ) ) ) {
			throw new OperationRejected( 'invalid_request' );
		}
	}

	/**
	 * Lo que falta para poder encender: plantilla elegida y aprobada, si el canal la pide.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $item Estado de la automatización.
	 * @return list<string> `template_missing`, `template_not_found`, `template_pending` o `template_rejected`.
	 */
	private function missing( array $scope, array $item ): array {
		if ( ! $this->requires_template( $scope ) ) {
			return array();
		}
		if ( null === $item['template_name'] ) {
			return array( 'template_missing' );
		}
		return match ( $this->status_of( $scope, $item['template_name'] ) ) {
			'approved' => array(),
			'pending_meta' => array( 'template_pending' ),
			'rejected' => array( 'template_rejected' ),
			default => array( 'template_not_found' ),
		};
	}

	/**
	 * Estado de una plantilla, limitado a los valores conocidos.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param string                                     $name Nombre.
	 * @return string|null `approved`, `pending_meta`, `rejected` o null.
	 * @throws OperationRejected `unavailable` si la consulta falla.
	 */
	private function status_of( array $scope, string $name ): ?string {
		try {
			$status = ( $this->template_status )( $scope, $name );
		} catch ( Throwable ) {
			throw new OperationRejected( 'unavailable' );
		}
		return in_array( $status, array( 'approved', 'pending_meta', 'rejected' ), true ) ? $status : null;
	}

	/**
	 * WhatsApp exige plantilla aprobada para escribir primero; Instagram no tiene plantillas.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 */
	private function requires_template( array $scope ): bool {
		return 'whatsapp' === $scope['channel'];
	}

	/**
	 * Estado guardado, validado y con los valores iniciales (apagado).
	 *
	 * @param array<string,mixed> $stored Entrada guardada o vacía.
	 * @param array<string,mixed> $entry Entrada del catálogo.
	 * @return array{enabled:bool,delay_minutes:int,template_name:?string}
	 */
	private function item( array $stored, array $entry ): array {
		$delay = $stored['delay_minutes'] ?? null;
		$name  = $stored['template_name'] ?? null;
		return array(
			'enabled'       => true === ( $stored['enabled'] ?? false ),
			'delay_minutes' => is_int( $delay ) && $delay >= self::DELAY_MIN && $delay <= self::DELAY_MAX ? $delay : $entry['delay'],
			'template_name' => is_string( $name ) && 1 === preg_match( '/^[a-z0-9_]{1,128}$/D', $name ) ? $name : null,
		);
	}

	/**
	 * Lee el estado guardado.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @return array{version:int,items:array<string,array<string,mixed>>}
	 * @throws OperationRejected `unavailable` si la fuente falla o responde fuera de contrato.
	 */
	private function state( array $scope ): array {
		try {
			$state = ( $this->settings )( $scope );
		} catch ( Throwable ) {
			throw new OperationRejected( 'unavailable' );
		}
		if ( ! is_array( $state ) || ! is_int( $state['version'] ?? null ) || $state['version'] < 1 || ! is_array( $state['items'] ?? null ) ) {
			throw new OperationRejected( 'unavailable' );
		}
		return array(
			'version' => $state['version'],
			'items'   => array_intersect_key( $state['items'], self::CATALOG ),
		);
	}

	/**
	 * Guarda el estado.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @param array<string,mixed>                        $state Estado completo.
	 * @throws OperationRejected `unavailable` si no se pudo guardar.
	 */
	private function write( array $scope, array $state ): void {
		try {
			( $this->save )( $scope, $state );
		} catch ( OperationRejected $error ) {
			throw $error;
		} catch ( Throwable ) {
			throw new OperationRejected( 'unavailable' );
		}
	}

	/**
	 * Embudo por automatización; una fuente caída o ausente no rompe la lista.
	 *
	 * @param array{account:int,team:int,channel:string} $scope Ámbito.
	 * @return array<string,mixed>
	 */
	private function funnel_for( array $scope ): array {
		if ( null === $this->funnel ) {
			return array();
		}
		try {
			$data = ( $this->funnel )( $scope );
		} catch ( Throwable ) {
			return array();
		}
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Embudo de una automatización: enteros no negativos o null («sin dato»), nunca cero por ausencia.
	 *
	 * @param mixed $raw Valores recibidos.
	 * @return array{sent:?int,delivered:?int,replies:?int,sales:?int}
	 */
	private function funnel_item( mixed $raw ): array {
		$raw = is_array( $raw ) ? $raw : array();
		$out = array();
		foreach ( array( 'sent', 'delivered', 'replies', 'sales' ) as $field ) {
			$value         = $raw[ $field ] ?? null;
			$out[ $field ] = is_int( $value ) && $value >= 0 ? $value : null;
		}
		return $out;
	}
}
