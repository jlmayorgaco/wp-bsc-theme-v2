<?php
/**
 * SIM07: ciclo de vida de una población sintética con y sin automatizaciones.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Simulation;

use BSC\Chat\Application\Outreach\ArbitrateSend;
use BSC\Chat\Application\Outreach\ReplenishmentClock;
use BSC\Chat\Application\Simulation\Run;
use BSC\Chat\Domain\Outreach\ControlGroup;
use BSC\Chat\Domain\Outreach\FrequencyCap;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Recorre día a día, con reloj virtual, una población seudónima: primera compra → reposición → recuperación de carrito →
 * reactivación → cumpleaños → baja o pérdida. Compara el grupo tratado con el grupo de control y con un mundo contrafactual.
 *
 * Piezas reutilizadas, sin copiarlas:
 *
 * - `Run::draw()` (SIM01/SIM08) para todo el azar: misma semilla, mismo orden de eventos y mismas métricas.
 * - `World` (SIM01) para reloj, libro de pedidos, pasarela ficticia y red denegada. Cada mundo es propio: dos ejecuciones o
 *   dos semillas nunca comparten estado y nada toca WordPress, WooCommerce, la base ni la red.
 * - `SeedShop::practice_offers()` (SIM08) para el catálogo ficticio y sus precios.
 * - `ReplenishmentClock::runout()` y `lead_days()` para saber cuándo se acaba lo comprado y cuándo avisar.
 * - `ArbitrateSend` + `FrequencyCap` (tope, horas de silencio y prioridad entre orígenes) para decidir cada envío.
 * - `ControlGroup` (MKT10) para el grupo de control estable por persona.
 *
 * Tres mundos con los mismos números aleatorios por persona y día (números comunes):
 *
 * - `experiment`: automatizaciones encendidas salvo para el grupo de control. Es lo que mediría la tienda.
 * - `counterfactual`: la misma población sin ninguna automatización. Solo existe en simulación y da el efecto «verdadero».
 *
 * El efecto observado (tratado − control) lleva intervalo del 95 % por aproximación normal. El efecto verdadero (tratado en
 * `experiment` − las mismas personas en `counterfactual`) permite ver si el intervalo lo cubre. Ninguna cifra estima la tienda
 * real: los supuestos de comportamiento son fijos e inventados y van en el resultado.
 */
final class LifecycleScenario {
	/** Versión del modelo. Cambia si cambian supuestos o salidas. */
	public const VERSION = 1;
	/** Clave del reparto de control para todo el ciclo de vida. */
	public const HOLDOUT = 'sim07-ciclo';
	/** Campaña de cumpleaños. */
	public const BIRTHDAY = 'sim07-cumple';
	/** Menor grupo con el que se publica un intervalo sin advertencia. */
	public const MIN_ARM = 30;
	/** Cuantil normal de dos colas al 95 %. */
	public const Z = 1.959963984540054;
	/** Días por mes simulado. */
	public const MONTH_DAYS = 30;

	/** Valores por defecto. */
	public const DEFAULTS = array(
		'people'     => 800,
		'months'     => 6,
		'control_bp' => 2000,
		'start'      => '2027-01-04T15:00:00Z',
	);

	/**
	 * Supuestos de comportamiento. Inventados, fijos y publicados con el resultado.
	 * Probabilidades en partes por cien mil por día (o por evento cuando se indica).
	 */
	public const ASSUMPTIONS = array(
		'consent_pct'             => 88,    // Personas con permiso de mensajes promocionales.
		'first_purchase_days'     => 30,    // La primera compra cae en el primer mes.
		'buy_before_runout'       => 200,   // Compra diaria mientras aún queda producto (más de 7 días).
		'buy_near_runout'         => 1200,  // Compra diaria entre 7 días antes y 14 días después de acabarse.
		'buy_after_runout'        => 300,   // Compra diaria después, hasta tres duraciones sin comprar.
		'buy_lapsed'              => 100,   // Compra diaria de una persona perdida (más de tres duraciones).
		'cart_abandon'            => 500,   // Carrito abandonado por día cerca de acabarse el producto.
		'cart_organic'            => 20000, // El carrito se completa solo al día siguiente (por evento).
		'cart_recovered'          => 45000, // El carrito se completa al día siguiente si recibió recuperación (por evento).
		'refund'                  => 5000,  // Pedido devuelto y reembolsado completo 10 días después (por pedido).
		'unsubscribe'             => 1500,  // Baja tras un mensaje promocional entregado (por mensaje).
		'boost_days'              => 14,    // Días que dura el efecto de un mensaje.
		'boost_replenish_pct'     => 180,   // Multiplicador de la compra diaria tras el aviso de reposición.
		'boost_inactive_pct'      => 250,   // Tras el mensaje de reactivación.
		'boost_campaign_pct'      => 140,   // Tras el saludo de cumpleaños.
		'recent_purchase_days'    => 3,     // Una compra reciente excluye promociones que no sean de carrito.
		'inactive_after_spans'    => 2,     // Reactivación al cumplir dos duraciones sin comprar.
		'lapsed_after_spans'      => 3,     // Perdida al cumplir tres duraciones sin comprar.
		'delivery_days'           => 3,     // Entrega (mensaje de servicio con guía) tres días después de pagar.
		'cap_limit'               => 1,     // Promociones por persona en la ventana (FrequencyCap).
		'cap_window_days'         => 7,
	);

	/** Duración en días de una unidad por familia del catálogo ficticio (supuesto). */
	public const SPANS = array(
		'aceite'     => 60,
		'espuma'     => 45,
		'tonico'     => 60,
		'esencia'    => 75,
		'serum'      => 60,
		'ampolla'    => 45,
		'crema'      => 60,
		'contorno'   => 90,
		'solar'      => 45,
		'mascarilla' => 30,
		'noche'      => 75,
		'exfoliante' => 90,
		'balsamo'    => 60,
		'parches'    => 30,
	);

	/** Métricas comparadas: clave => unidad. */
	private const METRICS = array(
		'repurchase' => 'proporción',
		'net_cop'    => 'COP por persona',
		'contacts'   => 'mensajes promocionales por persona',
		'opted_out'  => 'proporción',
		'lapsed'     => 'proporción',
	);

	private const SOURCES = array( 'cart' => 0, 'replenish' => 1, 'inactive' => 2, 'campaign' => 3, 'repurchase' => 4 );

	/** @var array<string,mixed> */
	private array $o;
	/** @var list<array{sku:string,family:string,price:int}> */
	private array $offers;
	/** @var list<array<string,mixed>> */
	private array $people = array();
	private ControlGroup $control;
	private ArbitrateSend $arbiter;
	private FrequencyCap $cap;
	private int $t0;

	/**
	 * @param array<string,mixed> $o Opciones validadas.
	 */
	private function __construct( private int $seed, array $o ) {
		$this->o       = $o;
		$this->t0      = ( new DateTimeImmutable( $o['start'] ) )->getTimestamp();
		$this->control = new ControlGroup( 'sim07|' . hash( 'sha256', 'sim07-holdout|' . $seed ), $o['control_bp'] );
		$this->cap     = new FrequencyCap( self::ASSUMPTIONS['cap_limit'], self::ASSUMPTIONS['cap_window_days'] );
		// El reparto de control del ciclo se aplica aparte (a toda automatización); el árbitro no reparte de nuevo.
		$this->arbiter = new ArbitrateSend( $this->cap, new ControlGroup( 'sim07|sin-control-interno', 0 ) );
		$this->offers  = array_values(
			array_map(
				static fn( array $offer ): array => array( 'sku' => $offer['sku'], 'family' => $offer['family'], 'price' => $offer['price'] ),
				SeedShop::practice_offers( $seed, 'full' )
			)
		);
		if ( array() === $this->offers ) {
			throw new InvalidArgumentException( 'empty_catalog' );
		}
		$this->build_people();
	}

	/**
	 * Ejecuta la simulación completa. Función pura de (semilla, opciones).
	 *
	 * @param int                 $seed Semilla (0..2147483647).
	 * @param array<string,mixed> $options `people` (40..5000), `months` (2..12), `control_bp` (500..5000), `start` (ISO UTC).
	 * @param bool                $trace Añade la bitácora del experimento (día|persona|evento), fuera de la huella.
	 * @return array<string,mixed>
	 * @throws InvalidArgumentException Si algún valor sale de rango.
	 */
	public static function run( int $seed, array $options = array(), bool $trace = false ): array {
		if ( $seed < 0 || $seed > Run::MAX_SEED || array() !== array_diff( array_keys( $options ), array_keys( self::DEFAULTS ) ) ) {
			throw new InvalidArgumentException( 'invalid_lifecycle' );
		}
		$o = $options + self::DEFAULTS;
		if ( ! is_int( $o['people'] ) || $o['people'] < 40 || $o['people'] > 5000 || ! is_int( $o['months'] ) || $o['months'] < 2 || $o['months'] > 12
			|| ! is_int( $o['control_bp'] ) || $o['control_bp'] < 500 || $o['control_bp'] > ControlGroup::MAX_BASIS_POINTS
			|| ! is_string( $o['start'] ) || 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $o['start'] ) ) {
			throw new InvalidArgumentException( 'invalid_lifecycle' );
		}
		return ( new self( $seed, $o ) )->simulate( $trace );
	}

	/** JSON canónico del resultado. */
	public static function encode( array $result ): string {
		return SeedShop::encode( $result );
	}

	// ---------------------------------------------------------------------------------------------------------------------

	private function build_people(): void {
		$n = count( $this->offers );
		for ( $i = 0; $i < $this->o['people']; $i++ ) {
			$offer          = $this->offers[ $this->d( 'lc.offer', $i, 0, $n - 1 ) ];
			$id             = sprintf( 'p%04d', $i + 1 );
			$this->people[] = array(
				'i'        => $i,
				'id'       => $id,
				'sku'      => $offer['sku'],
				'price'    => $offer['price'],
				'span'     => self::SPANS[ $offer['family'] ] ?? 60,
				'consent'  => $this->d( 'lc.consent', $i, 0, 99 ) < self::ASSUMPTIONS['consent_pct'],
				'first'    => $this->d( 'lc.first', $i, 0, self::ASSUMPTIONS['first_purchase_days'] - 1 ),
				'birthday' => $this->d( 'lc.birthday', $i, 0, 364 ),
				'arm'      => $this->control->holds_out( self::HOLDOUT, $id ) ? 'control' : 'treatment',
			);
		}
	}

	/** @return array<string,mixed> */
	private function simulate( bool $trace ): array {
		$worlds = array(
			'experiment'     => $this->world( 'experiment' ),
			'counterfactual' => $this->world( 'counterfactual' ),
		);
		$exp    = $worlds['experiment'];
		$cf     = $worlds['counterfactual'];
		$arms   = array();
		$truth  = array();
		foreach ( array( 'treatment', 'control' ) as $arm ) {
			$arms[ $arm ] = $this->summary( $exp['people'], $arm );
		}
		foreach ( array_keys( self::METRICS ) as $metric ) {
			foreach ( array( 'treatment', 'control' ) as $arm ) {
				$sum = 0;
				$cnt = 0;
				foreach ( $this->people as $p ) {
					if ( $p['arm'] === $arm ) {
						$sum += $exp['people'][ $p['id'] ][ $metric ] - $cf['people'][ $p['id'] ][ $metric ];
						++$cnt;
					}
				}
				$truth[ $arm ][ $metric ] = $cnt > 0 ? $sum / $cnt : null;
			}
		}
		$comparison = array();
		foreach ( self::METRICS as $metric => $unit ) {
			$comparison[ $metric ] = $this->compare( $exp['people'], $metric, $unit, $truth['treatment'][ $metric ] );
		}
		$warnings = array(
			'Simulación con población sintética y supuestos inventados: no estima el efecto en la tienda real.',
			'Intervalos del 95 % por aproximación normal (Welch); con proporciones pequeñas o grupos chicos son poco fiables.',
			'El efecto verdadero solo existe aquí, porque se conoce el mundo sin automatizaciones. En la tienda no se observa.',
			'Los ingresos son cobros menos reembolsos de la pasarela ficticia, con envío; no son margen.',
		);
		if ( min( $arms['treatment']['people'], $arms['control']['people'] ) < self::MIN_ARM ) {
			$warnings[] = 'Grupo con menos de ' . self::MIN_ARM . ' personas: los intervalos no son interpretables.';
		}
		$result = array(
			'meta'           => array(
				'ticket'     => 'SIM07',
				'version'    => self::VERSION,
				'synthetic'  => true,
				'seed'       => $this->seed,
				'people'     => $this->o['people'],
				'months'     => $this->o['months'],
				'days'       => $this->days(),
				'start'      => gmdate( Run::FORMAT, $this->t0 ),
				'until'      => gmdate( Run::FORMAT, $this->t0 + $this->days() * 86400 ),
				'control_bp' => $this->o['control_bp'],
				'currency'   => 'COP',
			),
			'assumptions'    => self::ASSUMPTIONS + array( 'spans_days' => self::SPANS ),
			'warnings'       => $warnings,
			'arms'           => $arms,
			'comparison'     => $comparison,
			'truth_control'  => $truth['control'],
			'counterfactual' => array(
				'treatment' => $this->summary( $cf['people'], 'treatment' ),
				'control'   => $this->summary( $cf['people'], 'control' ),
			),
			'monthly'        => $exp['monthly'],
			'decisions'      => $exp['decisions'],
			'month_one'      => $exp['month_one'],
			'reconciliation' => array(
				'experiment'     => $exp['reconciliation'],
				'counterfactual' => $cf['reconciliation'],
			),
			'effects'        => array(
				'experiment'     => $exp['effects'],
				'counterfactual' => $cf['effects'],
			),
			'event_digest'   => array(
				'experiment'     => $exp['digest'],
				'counterfactual' => $cf['digest'],
			),
			'events'         => array(
				'experiment'     => $exp['events'],
				'counterfactual' => $cf['events'],
			),
		);
		$result['content_hash'] = hash( 'sha256', self::encode( $result ) );
		return $trace ? $result + array( 'trace' => $exp['log'] ) : $result;
	}

	/**
	 * Un mundo completo sobre adaptadores falsos propios.
	 *
	 * @return array<string,mixed>
	 */
	private function world( string $mode ): array {
		$slots    = ( new World(
			array(
				'run_id'     => 'sim07-' . $mode,
				'site'       => 'sim07',
				'actor'      => 1,
				'seed'       => $this->seed,
				'timezone'   => FrequencyCap::ZONE,
				'generation' => 1,
				'start'      => gmdate( Run::FORMAT, $this->t0 ),
				'now'        => gmdate( Run::FORMAT, $this->t0 ),
			)
		) )->slots();
		$woo      = $slots['woo']['adapter'];
		$payments = $slots['payments']['adapter'];
		$set      = $slots['clock']['set'];
		$a        = self::ASSUMPTIONS;
		$days     = $this->days();
		$state    = array();
		$monthly  = array();
		$log      = array();
		$counts   = array();
		$refunds  = array();
		$decided  = array();
		$one      = array(
			'eligible'    => array(),
			'held'        => array(),
			'excluded'    => array(),
			'sample'      => null,
		);
		$ledger   = array( 'charged_cop' => 0, 'refunded_cop' => 0, 'orders' => 0, 'refunds' => 0, 'charge_ids' => array() );
		foreach ( $this->people as $p ) {
			$state[ $p['id'] ] = array(
				'purchases' => array(),
				'last_day'  => null,
				'history'   => array(),
				'boost'     => array(),
				'cart'      => null,
				'opted_out' => null,
				'contacts'  => 0,
				'service'   => 0,
				'net'       => 0,
				'held'      => 0,
				'orders'    => 0,
			);
		}
		for ( $m = 0; $m < $this->o['months']; $m++ ) {
			foreach ( array( 'treatment', 'control' ) as $arm ) {
				$monthly[ $m + 1 ][ $arm ] = array( 'orders' => 0, 'net_cop' => 0, 'contacts' => 0, 'opt_outs' => 0, 'refunds' => 0 );
			}
		}
		$event = static function ( int $day, string $person, string $kind, string $detail = '' ) use ( &$log, &$counts ): void {
			$log[]           = $day . '|' . $person . '|' . $kind . ( '' === $detail ? '' : '|' . $detail );
			$counts[ $kind ] = ( $counts[ $kind ] ?? 0 ) + 1;
		};

		for ( $d = 0; $d < $days; $d++ ) {
			$now = $this->t0 + $d * 86400;
			$set( new DateTimeImmutable( '@' . $now ) );
			$month = intdiv( $d, self::MONTH_DAYS ) + 1;
			foreach ( $refunds[ $d ] ?? array() as $due ) {
				$payments->refund( 'lc-ref-' . $due['order'], $due['charge'], $due['amount'] );
				$woo->mark( $due['order'], 'refunded' );
				$state[ $due['person'] ]['net'] -= $due['amount'];
				$ledger['refunded_cop']        += $due['amount'];
				++$ledger['refunds'];
				$monthly[ $month ][ $due['arm'] ]['net_cop'] -= $due['amount'];
				++$monthly[ $month ][ $due['arm'] ]['refunds'];
				$event( $d, $due['person'], 'reembolso', (string) $due['order'] );
			}
			foreach ( $this->people as $p ) {
				$id = $p['id'];
				$s  = &$state[ $id ];
				$i  = $p['i'];
				if ( $d < $p['first'] ) {
					unset( $s );
					continue;
				}
				$buy    = false;
				$reason = '';
				if ( $d === $p['first'] ) {
					$buy    = true;
					$reason = 'primera_compra';
				} else {
					// Candidatos del día.
					$runout_day = intdiv( ReplenishmentClock::runout( $s['purchases'], $p['span'] ) - $this->t0, 86400 );
					$since      = $d - $s['last_day'];
					$candidates = array();
					if ( $d === $runout_day - ReplenishmentClock::lead_days( $p['span'] ) ) {
						$candidates[] = 'replenish';
					}
					if ( $since === $a['inactive_after_spans'] * $p['span'] ) {
						$candidates[] = 'inactive';
					}
					if ( null !== $s['cart'] && $s['cart'] === $d - 1 ) {
						$candidates[] = 'cart';
					}
					if ( $d === $p['birthday'] ) {
						$candidates[] = 'campaign';
					}
					if ( $since === $a['delivery_days'] ) {
						// Mensaje de servicio con la guía del último pedido: pasa sin contar ni bloquearse.
						$candidates[] = 'repurchase';
					}
					$plan = array();
					foreach ( $candidates as $source ) {
						$service  = 'repurchase' === $source;
						$excluded = null;
						if ( ! $service ) {
							if ( ! $p['consent'] ) {
								$excluded = 'sin_permiso';
							} elseif ( null !== $s['opted_out'] ) {
								$excluded = 'baja';
							} elseif ( 'cart' !== $source && $since < $a['recent_purchase_days'] ) {
								$excluded = 'compra_reciente';
							}
						}
						$plan[] = array(
							'ref'      => $id . ':' . $source . ':' . $d,
							'source'   => $source,
							'class'    => $service ? FrequencyCap::SERVICE : FrequencyCap::MARKETING,
							'person'   => $id,
							'due_at'   => $now,
							'campaign' => 'campaign' === $source ? self::BIRTHDAY : null,
						) + ( null === $excluded ? array() : array( 'excluded' => $excluded ) );
					}
					$decisions = array() === $plan ? array() : $this->arbiter->plan( $plan, array( $id => $s['history'] ), $now );
					foreach ( $decisions as $ref => $decision ) {
						$source = explode( ':', $ref )[1];
						$key    = $decision['outcome'] . ':' . $decision['reason'];
						if ( ArbitrateSend::SERVICE === $decision['outcome'] ) {
							++$s['service'];
							$event( $d, $id, 'entrega', 'guia SIM-GUIA-' . $s['orders'] . '-' . substr( hash( 'sha256', $this->seed . '|' . $id . '|' . $s['orders'] ), 0, 8 ) );
							continue;
						}
						if ( ArbitrateSend::SEND === $decision['outcome'] ) {
							if ( 'counterfactual' === $mode ) {
								$key = 'held:automatizaciones_apagadas';
							} elseif ( 'control' === $p['arm'] ) {
								$key = 'held:grupo_control';
							}
						}
						$decided[ $source ][ $key ] = ( $decided[ $source ][ $key ] ?? 0 ) + 1;
						if ( $d < self::MONTH_DAYS ) {
							if ( str_starts_with( $key, 'held:' ) ) {
								$one['held'][ $id ] = true;
							} elseif ( ArbitrateSend::SEND === $decision['outcome'] ) {
								$one['eligible'][ $id ] = true;
							} else {
								$one['excluded'][ $decision['reason'] ] = ( $one['excluded'][ $decision['reason'] ] ?? 0 ) + 1;
							}
						}
						if ( str_starts_with( $key, 'held:' ) ) {
							// Retenido: cuenta para el tope como si hubiera salido, así el control es exactamente quien lo habría recibido.
							$s['history'][] = $now;
							++$s['held'];
							continue;
						}
						if ( ArbitrateSend::SEND !== $decision['outcome'] ) {
							continue;
						}
						$s['history'][]       = $now;
						$s['boost'][ $source ] = $d + $a['boost_days'];
						++$s['contacts'];
						++$monthly[ $month ][ $p['arm'] ]['contacts'];
						$event( $d, $id, 'mensaje', $source );
						if ( $this->d( 'lc.unsub', $i * 1000 + $d, 0, 99999 ) < $a['unsubscribe'] ) {
							$s['opted_out'] = $d;
							++$monthly[ $month ][ $p['arm'] ]['opt_outs'];
							$event( $d, $id, 'baja' );
						}
					}

					// Compra del día: carrito pendiente o compra espontánea.
					if ( null !== $s['cart'] && $s['cart'] === $d - 1 ) {
						$recovered = isset( $s['boost']['cart'] ) && $s['boost']['cart'] >= $d;
						$u         = $this->d( 'lc.cartok', $i * 1000 + $d, 0, 99999 );
						$s['cart'] = null;
						if ( $u < ( $recovered ? $a['cart_recovered'] : $a['cart_organic'] ) ) {
							$buy    = true;
							$reason = $recovered ? 'carrito_recuperado' : 'carrito_completado';
						}
					}
					if ( ! $buy ) {
						$to_runout = $runout_day - $d;
						if ( $since >= $a['lapsed_after_spans'] * $p['span'] ) {
							$h = $a['buy_lapsed'];
						} elseif ( $to_runout > 7 ) {
							$h = $a['buy_before_runout'];
						} elseif ( $to_runout >= -14 ) {
							$h = $a['buy_near_runout'];
						} else {
							$h = $a['buy_after_runout'];
						}
						$mult = 100;
						foreach ( array( 'replenish' => 'boost_replenish_pct', 'inactive' => 'boost_inactive_pct', 'campaign' => 'boost_campaign_pct' ) as $source => $key ) {
							if ( isset( $s['boost'][ $source ] ) && $s['boost'][ $source ] >= $d ) {
								$mult = max( $mult, $a[ $key ] );
							}
						}
						if ( $this->d( 'lc.buy', $i * 1000 + $d, 0, 99999 ) < intdiv( $h * $mult, 100 ) ) {
							$buy    = true;
							$reason = 'compra';
						} elseif ( $to_runout <= 14 && null === $s['cart'] && $this->d( 'lc.cart', $i * 1000 + $d, 0, 99999 ) < $a['cart_abandon'] ) {
							$s['cart'] = $d;
							$event( $d, $id, 'carrito_abandonado' );
						}
					}
				}

				if ( $buy ) {
					$k        = $s['orders'];
					$ship     = $p['price'] < ScenarioData::FREE_SHIPPING_FROM ? ScenarioData::CITIES[0]['fee'] : 0;
					$lines    = array( array( 'sku' => $p['sku'], 'qty' => 1, 'price_cop' => $p['price'] ) );
					if ( $ship > 0 ) {
						$lines[] = array( 'sku' => 'ENVIO', 'qty' => 1, 'price_cop' => $ship );
					}
					$order  = $woo->place( 'lc-' . $id . '-' . $k, $lines );
					$charge = $payments->charge( 'lc-pay-' . $order['id'], $order['id'], $order['total_cop'] );
					$woo->mark( $order['id'], 'processing' );
					$s['purchases'][]                  = array( 'at' => $now, 'quantity' => 1 );
					$s['last_day']                     = $d;
					$s['net']                         += $order['total_cop'];
					$s['cart']                         = null;
					++$s['orders'];
					$ledger['charged_cop']            += $order['total_cop'];
					$ledger['charge_ids'][]            = $charge['id'];
					++$ledger['orders'];
					++$monthly[ $month ][ $p['arm'] ]['orders'];
					$monthly[ $month ][ $p['arm'] ]['net_cop'] += $order['total_cop'];
					$event( $d, $id, 'pedido', $reason . '|' . $order['total_cop'] );
					if ( $this->d( 'lc.refund', $i * 100 + min( 99, $k ), 0, 99999 ) < $a['refund'] && $d + 10 < $days ) {
						$refunds[ $d + 10 ][] = array( 'order' => $order['id'], 'charge' => $charge['id'], 'amount' => $order['total_cop'], 'person' => $id, 'arm' => $p['arm'] );
					}
					if ( null === $one['sample'] && 'experiment' === $mode && $d < self::MONTH_DAYS ) {
						$one['sample'] = array(
							'order'     => $order['id'],
							'person'    => $id,
							'total_cop' => $order['total_cop'],
							'guide'     => 'SIM-GUIA-' . ( $k + 1 ) . '-' . substr( hash( 'sha256', $this->seed . '|' . $id . '|' . ( $k + 1 ) ), 0, 8 ),
							'charge'    => $charge['id'],
						);
					}
				}
				unset( $s );
			}
		}

		$people = array();
		foreach ( $this->people as $p ) {
			$s                    = $state[ $p['id'] ];
			$lapsed               = null !== $s['last_day'] && ( $days - $s['last_day'] ) >= $a['lapsed_after_spans'] * $p['span'];
			$people[ $p['id'] ]   = array(
				'arm'        => $p['arm'],
				'orders'     => $s['orders'],
				'repurchase' => $s['orders'] >= 2 ? 1 : 0,
				'net_cop'    => $s['net'],
				'contacts'   => $s['contacts'],
				'service'    => $s['service'],
				'held'       => $s['held'],
				'opted_out'  => null === $s['opted_out'] ? 0 : 1,
				'lapsed'     => $lapsed ? 1 : 0,
			);
		}
		$net_gateway = 0;
		foreach ( $ledger['charge_ids'] as $charge_id ) {
			$net_gateway += $payments->net( $charge_id );
		}
		if ( null !== $one['sample'] ) {
			$one['sample']['net_cop'] = $payments->net( $one['sample']['charge'] );
			unset( $one['sample']['charge'] );
		}
		ksort( $decided );
		foreach ( $decided as &$row ) {
			ksort( $row );
		}
		unset( $row );
		ksort( $one['excluded'] );
		ksort( $counts );
		$effects = array();
		foreach ( Run::SLOTS as $slot ) {
			$effects[ $slot ] = ( $slots[ $slot ]['effects'] )();
		}
		return array(
			'people'         => $people,
			'monthly'        => $monthly,
			'decisions'      => $decided,
			'month_one'      => array(
				'eligible_people' => count( $one['eligible'] ),
				'held_people'     => count( $one['held'] ),
				'excluded'        => $one['excluded'],
				'sample'          => $one['sample'],
			),
			'reconciliation' => array(
				'orders'          => $ledger['orders'],
				'refunds'         => $ledger['refunds'],
				'charged_cop'     => $ledger['charged_cop'],
				'refunded_cop'    => $ledger['refunded_cop'],
				'expected_net'    => $ledger['charged_cop'] - $ledger['refunded_cop'],
				'gateway_net'     => $net_gateway,
				'people_net'      => array_sum( array_column( $people, 'net_cop' ) ),
				'ledger_orders'   => $woo->effects(),
			),
			'effects'        => $effects,
			'events'         => $counts,
			'digest'         => hash( 'sha256', implode( "\n", $log ) ),
			'log'            => $log,
		);
	}

	/**
	 * Totales de un grupo.
	 *
	 * @param array<string,array<string,int|string>> $people Resultado por persona.
	 * @return array<string,int>
	 */
	private function summary( array $people, string $arm ): array {
		$rows = array_values( array_filter( $people, static fn( array $r ): bool => $r['arm'] === $arm ) );
		$sum  = static fn( string $k ): int => (int) array_sum( array_column( $rows, $k ) );
		return array(
			'people'      => count( $rows ),
			'orders'      => $sum( 'orders' ),
			'repurchasers' => $sum( 'repurchase' ),
			'net_cop'     => $sum( 'net_cop' ),
			'contacts'    => $sum( 'contacts' ),
			'held'        => $sum( 'held' ),
			'service'     => $sum( 'service' ),
			'opted_out'   => $sum( 'opted_out' ),
			'lapsed'      => $sum( 'lapsed' ),
		);
	}

	/**
	 * Diferencia de medias tratado − control con intervalo del 95 % y el efecto verdadero sobre el tratado.
	 *
	 * @param array<string,array<string,int|string>> $people Resultado por persona del mundo `experiment`.
	 * @return array<string,mixed>
	 */
	private function compare( array $people, string $metric, string $unit, ?float $truth ): array {
		$stats = array();
		foreach ( array( 'treatment', 'control' ) as $arm ) {
			$values = array();
			foreach ( $people as $row ) {
				if ( $row['arm'] === $arm ) {
					$values[] = (float) $row[ $metric ];
				}
			}
			$n    = count( $values );
			$mean = $n > 0 ? array_sum( $values ) / $n : 0.0;
			$ss   = 0.0;
			foreach ( $values as $v ) {
				$ss += ( $v - $mean ) ** 2;
			}
			$stats[ $arm ] = array( 'n' => $n, 'mean' => $mean, 'var' => $n > 1 ? $ss / ( $n - 1 ) : 0.0 );
		}
		$t     = $stats['treatment'];
		$c     = $stats['control'];
		$diff  = $t['mean'] - $c['mean'];
		$se    = ( $t['n'] > 1 && $c['n'] > 1 ) ? sqrt( $t['var'] / $t['n'] + $c['var'] / $c['n'] ) : null;
		$low   = null === $se ? null : $diff - self::Z * $se;
		$high  = null === $se ? null : $diff + self::Z * $se;
		$round = static fn( ?float $x ): ?float => null === $x ? null : round( $x, 'net_cop' === $metric ? 0 : 4 );
		return array(
			'unit'        => $unit,
			'treatment'   => $round( $t['mean'] ),
			'control'     => $round( $c['mean'] ),
			'difference'  => $round( $diff ),
			'low'         => $round( $low ),
			'high'        => $round( $high ),
			'confidence'  => 0.95,
			'clear'       => null !== $low && ( $low > 0 || $high < 0 ),
			'truth'       => $round( $truth ),
			'covers'      => null !== $low && null !== $truth && $truth >= $low && $truth <= $high,
			'small_arm'   => min( $t['n'], $c['n'] ) < self::MIN_ARM,
		);
	}

	private function days(): int {
		return $this->o['months'] * self::MONTH_DAYS;
	}

	private function d( string $stream, int $index, int $min, int $max ): int {
		return Run::draw( $this->seed, $stream, $index, $min, $max );
	}

	/**
	 * Informe legible en Markdown. Solo agregados y claves seudónimas.
	 *
	 * @param array<string,mixed> $r Resultado de `run()`.
	 */
	public static function markdown( array $r ): string {
		$cop   = static fn( $v ): string => null === $v ? '—' : '$' . number_format( (float) $v, 0, ',', '.' );
		$pct   = static fn( $v ): string => null === $v ? '—' : number_format( 100 * (float) $v, 1, ',', '.' ) . ' %';
		$num   = static fn( $v ): string => null === $v ? '—' : number_format( (float) $v, 2, ',', '.' );
		$fmt   = static fn( string $metric, $v ): string => 'net_cop' === $metric ? $cop( $v ) : ( 'contacts' === $metric ? $num( $v ) : $pct( $v ) );
		$names = array(
			'repurchase' => 'Recompra (2+ pedidos)',
			'net_cop'    => 'Ingreso neto por persona',
			'contacts'   => 'Mensajes promocionales por persona',
			'opted_out'  => 'Bajas',
			'lapsed'     => 'Perdidas al cierre',
		);
		$m     = $r['meta'];
		$out   = array();
		$out[] = '> **Simulación.** Población sintética, supuestos inventados y reloj virtual. No describe la tienda real.';
		$out[] = '';
		$out[] = sprintf( 'Semilla %d · %d personas seudónimas · %d meses (%d días) desde %s · control %s · huella `%s`', $m['seed'], $m['people'], $m['months'], $m['days'], $m['start'], $pct( $m['control_bp'] / 10000 ), substr( $r['content_hash'], 0, 16 ) );
		$out[] = '';
		$out[] = '| Métrica | Tratado | Control | Diferencia | IC 95 % | Efecto verdadero | ¿Lo cubre? |';
		$out[] = '|---|---:|---:|---:|---|---:|---|';
		foreach ( $r['comparison'] as $metric => $c ) {
			$out[] = sprintf( '| %s | %s | %s | %s | %s a %s | %s | %s |', $names[ $metric ], $fmt( $metric, $c['treatment'] ), $fmt( $metric, $c['control'] ), $fmt( $metric, $c['difference'] ), $fmt( $metric, $c['low'] ), $fmt( $metric, $c['high'] ), $fmt( $metric, $c['truth'] ), $c['covers'] ? 'sí' : 'no' );
		}
		$out[] = '';
		$out[] = '| Grupo | Personas | Pedidos | Con recompra | Ingreso neto | Mensajes | Retenidos (control o apagadas) | Bajas | Perdidas |';
		$out[] = '|---|---:|---:|---:|---:|---:|---:|---:|---:|';
		foreach ( array( 'treatment' => 'Tratado', 'control' => 'Control' ) as $arm => $label ) {
			$a     = $r['arms'][ $arm ];
			$out[] = sprintf( '| %s | %d | %d | %d | %s | %d | %d | %d | %d |', $label, $a['people'], $a['orders'], $a['repurchasers'], $cop( $a['net_cop'] ), $a['contacts'], $a['held'], $a['opted_out'], $a['lapsed'] );
		}
		foreach ( array( 'treatment' => 'Tratado sin automatizaciones', 'control' => 'Control sin automatizaciones' ) as $arm => $label ) {
			$a     = $r['counterfactual'][ $arm ];
			$out[] = sprintf( '| %s | %d | %d | %d | %s | %d | %d | %d | %d |', $label, $a['people'], $a['orders'], $a['repurchasers'], $cop( $a['net_cop'] ), $a['contacts'], $a['held'], $a['opted_out'], $a['lapsed'] );
		}
		$out[] = '';
		$out[] = '| Mes | Pedidos T | Pedidos C | Neto T | Neto C | Mensajes T | Bajas T | Reembolsos T+C |';
		$out[] = '|---:|---:|---:|---:|---:|---:|---:|---:|';
		foreach ( $r['monthly'] as $month => $row ) {
			$out[] = sprintf( '| %d | %d | %d | %s | %s | %d | %d | %d |', $month, $row['treatment']['orders'], $row['control']['orders'], $cop( $row['treatment']['net_cop'] ), $cop( $row['control']['net_cop'] ), $row['treatment']['contacts'], $row['treatment']['opt_outs'], $row['treatment']['refunds'] + $row['control']['refunds'] );
		}
		$out[] = '';
		$out[] = '| Origen | Decisión del árbitro | Veces |';
		$out[] = '|---|---|---:|';
		foreach ( $r['decisions'] as $source => $rows ) {
			foreach ( $rows as $key => $count ) {
				$out[] = sprintf( '| %s | %s | %d |', $source, $key, $count );
			}
		}
		$one   = $r['month_one'];
		$out[] = '';
		$out[] = sprintf( 'Primer mes: %d personas recibirían al menos un mensaje, %d quedan retenidas por el grupo de control.', $one['eligible_people'], $one['held_people'] );
		foreach ( $one['excluded'] as $reason => $count ) {
			$out[] = sprintf( '- Excluidas por `%s`: %d decisiones', $reason, $count );
		}
		if ( null !== $one['sample'] ) {
			$s     = $one['sample'];
			$out[] = sprintf( '- Pedido de muestra %d de %s: total %s, guía `%s`, neto en pasarela %s', $s['order'], $s['person'], $cop( $s['total_cop'] ), $s['guide'], $cop( $s['net_cop'] ) );
		}
		$rec   = $r['reconciliation']['experiment'];
		$out[] = '';
		$out[] = sprintf( 'Cuadre (experimento): cobrado %s − reembolsado %s = %s; pasarela ficticia %s; suma por persona %s.', $cop( $rec['charged_cop'] ), $cop( $rec['refunded_cop'] ), $cop( $rec['expected_net'] ), $cop( $rec['gateway_net'] ), $cop( $rec['people_net'] ) );
		$fx    = $r['effects']['experiment'];
		$out[] = sprintf( 'Efectos fuera del libro: red %d, Meta %d, IA %d, correo %d, analítica %d.', $fx['network'], $fx['meta'], $fx['ai'], $fx['mail'], $fx['analytics'] );
		$out[] = '';
		$out[] = 'Advertencias:';
		foreach ( $r['warnings'] as $warning ) {
			$out[] = '- ' . $warning;
		}
		return implode( "\n", $out ) . "\n";
	}
}
