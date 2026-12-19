<?php
/**
 * Adaptador REST de la autonomía por intención y canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Http;

use BSC\Chat\Application\Assistant\AutonomyPolicy;
use BSC\Chat\Application\Data\Actor;
use BSC\Chat\Application\OperationRejected;
use BSC\Chat\Domain\Assistant\AutonomyLevel;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Ports\AutonomyStore;
use BSC\Chat\Ports\Clock;
use Closure;
use DateInterval;
use DateTimeImmutable;

/**
 * Conecta la política de autonomía de IA15 a la pantalla de ADM02.
 *
 * La pantalla nunca decide: el umbral, la lista de permitidas y el cambio los resuelve `AutonomyPolicy`. Este
 * adaptador solo añade lo propio de una interfaz: permiso y equipo del actor, control de versión por celda,
 * confirmación explícita al subir y una lista cerrada de campos públicos.
 */
final readonly class AutonomyController {
	/** Capacidad que exigen la lectura y la escritura. */
	private const CAPABILITY = 'bsc_chat_configure';

	/** Ejemplos que se muestran antes de confirmar una subida. */
	private const EXAMPLES = 3;

	/** Largo máximo de un ejemplo, en caracteres. */
	private const EXAMPLE_LENGTH = 280;

	/** Cambios recientes que devuelve el historial. */
	private const HISTORY = 30;

	/** Motivos de cambio que la pantalla sabe nombrar. */
	private const REASONS = array( 'manual', 'discard_streak', 'low_acceptance' );

	/**
	 * Fija el ámbito y las fuentes antes de registrar las rutas.
	 *
	 * El historial y los ejemplos no existen en `AutonomyStore`: el montaje los aporta con dos funciones de lectura.
	 *
	 * @param AutonomyPolicy $policy Política de IA15. Aplica el umbral, la lista de permitidas y el cambio.
	 * @param AutonomyStore  $store Niveles y desenlaces, solo para leer.
	 * @param Clock          $clock Reloj. Debe ser el mismo que usa la política.
	 * @param Closure        $ledger Historial: (int $limit) => array{versions:array<string,int>,changes:list<array{intent:string,channel:string,from:string,to:string,reason:string,actor_name:string|null,at:string}>}. `versions` cuenta los cambios por «intención:canal».
	 * @param Closure        $examples Ejemplos recientes aceptados: (string $intent, string $channel, int $limit) => list<array{text:string,outcome:string,at:string}>.
	 * @param string[]       $channels Canales que se muestran, por ejemplo whatsapp, instagram y web.
	 * @param array          $thresholds Los mismos umbrales con que se construyó la política.
	 * @phpstan-param array{min_sample:int,min_rate:int,window_days:int,sample_every:int} $thresholds
	 * @param Closure        $actor Persona autenticada con sus capacidades: (int) => Actor.
	 * @param int            $account Cuenta autorizada.
	 * @param int            $team Equipo autorizado. El actor debe pertenecer a él.
	 * @param string         $channel Canal que acota la autorización.
	 */
	public function __construct(
		private AutonomyPolicy $policy,
		private AutonomyStore $store,
		private Clock $clock,
		private Closure $ledger,
		private Closure $examples,
		private array $channels,
		private array $thresholds,
		private Closure $actor,
		private int $account,
		private int $team,
		private string $channel
	) {}

	/**
	 * Registra las tres rutas de la autonomía.
	 *
	 * @param Routes $routes Registro de rutas.
	 * @throws Errors Si una operación no puede conectarse.
	 */
	public function bind( Routes $routes ): void {
		$scope    = fn(): array => array(
			'account'  => $this->account,
			'team'     => $this->team,
			'channel'  => $this->channel,
			'assignee' => null,
		);
		$identity = static fn( array $data ): array => $data;
		$routes->bind( 'Autonomy_matrix', $scope, fn( int $user ): array => $this->matrix( $user ), $identity, $identity );
		$routes->bind(
			'Autonomy_examples',
			$scope,
			fn( int $user, array $params, array $body, array $query ): array => $this->examples( $user, $query ),
			$identity,
			static fn( array $query ): array => $query
		);
		$routes->bind(
			'Autonomy_change',
			$scope,
			fn( int $user, array $params, array $body ): array => $this->change( $user, $body ),
			$identity,
			$identity
		);
	}

	/**
	 * Niveles, aceptación, motivos de bloqueo e historial.
	 *
	 * @param int $user Persona autenticada.
	 * @return array<string,mixed>
	 * @throws Errors Con `forbidden` o `unavailable`.
	 */
	public function matrix( int $user ): array {
		$this->person( $user );
		return $this->snapshot();
	}

	/**
	 * Cambia el nivel de una intención en un canal.
	 *
	 * Subir exige `confirmed`, una versión vigente y que la política de IA15 lo acepte. Bajar se aplica siempre.
	 * La versión se compara antes de llamar a la política. Con la fila ya bloqueada, la política vuelve a comprobar
	 * que el nivel sigue siendo el que se leyó y decide la confirmación con ese nivel: un cambio ajeno en medio da 409.
	 *
	 * @param int                 $user Persona autenticada.
	 * @param array<string,mixed> $body Cuerpo validado por el descriptor.
	 * @return array<string,mixed> Estado vigente tras el cambio.
	 * @throws Errors Con `forbidden`, `invalid_request`, `conflict` o `unavailable`.
	 */
	public function change( int $user, array $body ): array {
		$actor   = $this->person( $user );
		$intent  = (string) ( $body['intent'] ?? '' );
		$channel = (string) ( $body['channel'] ?? '' );
		$to      = AutonomyLevel::tryFrom( (string) ( $body['level'] ?? '' ) );
		$version = $body['version'] ?? null;
		if ( null === Intent::tryFrom( $intent ) || ! in_array( $channel, $this->channels, true ) || null === $to || ! is_int( $version ) || ! is_bool( $body['confirmed'] ?? null ) ) {
			throw new Errors( 'invalid_request' );
		}
		$allowed = in_array( $intent, AutonomyPolicy::ALLOWED, true );
		if ( ! $allowed && AutonomyLevel::Suggest !== $to ) {
			throw new Errors( 'invalid_request' );
		}
		if ( ! $allowed ) {
			// Una intención bloqueada siempre está en sugerencia: no hay nada que comparar ni que escribir.
			return $this->snapshot();
		}
		// Primero el nivel y después la versión: un cambio ajeno entre ambas lecturas altera la versión.
		$from = $this->store->level( $intent, $channel ) ?? AutonomyLevel::Suggest;
		if ( ( $this->read_ledger()['versions'][ $intent . ':' . $channel ] ?? 0 ) !== $version ) {
			throw new Errors( 'conflict' );
		}
		try {
			// El nivel visto y la confirmación se vuelven a comprobar dentro de la transacción, con la fila bloqueada.
			$this->policy->change( $intent, $channel, $to, $actor->id, $from, true === $body['confirmed'] );
		} catch ( OperationRejected $error ) {
			throw new Errors(
				match ( $error->reason ) {
					'locked_intent', 'unknown_intent', 'invalid_channel', 'confirmation_required' => 'invalid_request',
					'insufficient_sample', 'rate_below_threshold', 'level_changed' => 'conflict',
					default => 'unavailable',
				}
			);
		}
		return $this->snapshot();
	}

	/**
	 * Hasta tres sugerencias recientes que una asesora aceptó, para revisar antes de subir.
	 *
	 * @param int                 $user Persona autenticada.
	 * @param array<string,mixed> $query Parámetros `intent` y `via`.
	 * @return array{intent:string,channel:string,examples:list<array{text:string,outcome:string,at:string}>}
	 * @throws Errors Con `forbidden`, `invalid_request` o `unavailable`.
	 */
	public function examples( int $user, array $query ): array {
		$this->person( $user );
		$intent  = (string) ( $query['intent'] ?? '' );
		$channel = (string) ( $query['via'] ?? '' );
		if ( ! in_array( $intent, AutonomyPolicy::ALLOWED, true ) || ! in_array( $channel, $this->channels, true ) ) {
			throw new Errors( 'invalid_request' );
		}
		$rows = ( $this->examples )( $intent, $channel, self::EXAMPLES );
		$out  = array();
		foreach ( array_slice( array_values( $rows ), 0, self::EXAMPLES ) as $row ) {
			$out[] = array(
				'text'    => mb_substr( (string) ( $row['text'] ?? '' ), 0, self::EXAMPLE_LENGTH, 'UTF-8' ),
				'outcome' => (string) ( $row['outcome'] ?? '' ),
				'at'      => substr( (string) ( $row['at'] ?? '' ), 0, 32 ),
			);
		}
		return array(
			'intent'   => $intent,
			'channel'  => $channel,
			'examples' => $out,
		);
	}

	/**
	 * Estado público completo, con una lista explícita de campos.
	 *
	 * @return array<string,mixed>
	 */
	private function snapshot(): array {
		$rows     = array();
		$start    = $this->since();
		$order    = array_merge(
			AutonomyPolicy::ALLOWED,
			array_values( array_diff( array_map( static fn( Intent $item ): string => $item->value, Intent::cases() ), AutonomyPolicy::ALLOWED ) )
		);
		$ledger   = $this->read_ledger();
		$versions = $ledger['versions'];
		foreach ( $order as $intent ) {
			$allowed = in_array( $intent, AutonomyPolicy::ALLOWED, true );
			$cells   = array();
			foreach ( $allowed ? $this->channels : array() as $channel ) {
				$cells[] = $this->cell( $intent, $channel, $start, $versions[ $intent . ':' . $channel ] ?? 0 );
			}
			$rows[] = array(
				'intent'  => $intent,
				'allowed' => $allowed,
				'cells'   => $cells,
			);
		}
		$sample_every = $this->thresholds['sample_every'];
		return array(
			'channels'   => array_values( $this->channels ),
			'thresholds' => array(
				'min_sample'           => $this->thresholds['min_sample'],
				'min_rate'             => $this->thresholds['min_rate'],
				'window_days'          => $this->thresholds['window_days'],
				'sample_every'         => $sample_every,
				'max_consecutive_auto' => $sample_every > 0 ? $sample_every - 1 : null,
			),
			'intents'    => $rows,
			'history'    => $ledger['history'],
		);
	}

	/**
	 * Una celda: nivel, versión, aceptación y, si no puede subir, el motivo.
	 *
	 * Replica la medición de `AutonomyPolicy::change()`: ventana de días y, tras una bajada automática, solo
	 * la muestra posterior a ella. Una prueba contrasta ambas respuestas.
	 *
	 * @param string            $intent Intención permitida.
	 * @param string            $channel Canal.
	 * @param DateTimeImmutable $start Inicio de la ventana.
	 * @param int               $version Cambios registrados de la celda.
	 * @return array<string,mixed>
	 */
	private function cell( string $intent, string $channel, DateTimeImmutable $start, int $version ): array {
		$demoted = $this->store->last_auto_demotion( $intent, $channel );
		$since   = null !== $demoted && $demoted->modify( '+1 usec' ) > $start ? $demoted->modify( '+1 usec' ) : $start;
		$stats   = $this->store->stats( $intent, $channel, $since );
		$total   = $stats['accepted'] + $stats['edited'] + $stats['discarded'];
		$blocked = null;
		if ( $total < $this->thresholds['min_sample'] ) {
			$blocked = 'insufficient_sample';
		} elseif ( $stats['accepted'] * 100 < $this->thresholds['min_rate'] * $total ) {
			$blocked = 'rate_below_threshold';
		}
		return array(
			'channel'       => $channel,
			'level'         => ( $this->store->level( $intent, $channel ) ?? AutonomyLevel::Suggest )->value,
			'version'       => $version,
			'accepted'      => $stats['accepted'],
			'edited'        => $stats['edited'],
			'discarded'     => $stats['discarded'],
			'sample'        => $total,
			'rate'          => $total > 0 ? intdiv( $stats['accepted'] * 100, $total ) : null,
			'raise_blocked' => $blocked,
		);
	}

	/**
	 * Versiones por «intención:canal» y cambios recientes, saneados.
	 *
	 * @return array{versions:array<string,int>,history:list<array<string,mixed>>}
	 */
	private function read_ledger(): array {
		$raw      = ( $this->ledger )( self::HISTORY );
		$versions = array();
		foreach ( (array) ( $raw['versions'] ?? array() ) as $key => $count ) {
			$versions[ (string) $key ] = (int) $count;
		}
		$history = array();
		foreach ( array_slice( array_values( (array) ( $raw['changes'] ?? array() ) ), 0, self::HISTORY ) as $change ) {
			$name      = $change['actor_name'] ?? null;
			$history[] = array(
				'intent'     => (string) ( $change['intent'] ?? '' ),
				'channel'    => (string) ( $change['channel'] ?? '' ),
				'from'       => (string) ( $change['from'] ?? '' ),
				'to'         => (string) ( $change['to'] ?? '' ),
				'reason'     => in_array( $change['reason'] ?? '', self::REASONS, true ) ? (string) $change['reason'] : 'manual',
				'actor_name' => is_string( $name ) && '' !== $name ? mb_substr( $name, 0, 80, 'UTF-8' ) : null,
				'at'         => substr( (string) ( $change['at'] ?? '' ), 0, 32 ),
			);
		}
		return array(
			'versions' => $versions,
			'history'  => $history,
		);
	}

	/** Inicio de la ventana de medición. */
	private function since(): DateTimeImmutable {
		return $this->clock->now()->sub( new DateInterval( 'P' . $this->thresholds['window_days'] . 'D' ) );
	}

	/**
	 * Persona autenticada con permiso de configuración en el equipo autorizado.
	 *
	 * @param int $user Usuario.
	 * @throws Errors Con `forbidden` o `unavailable`.
	 */
	private function person( int $user ): Actor {
		$actor = ( $this->actor )( $user );
		if ( ! $actor instanceof Actor ) {
			throw new Errors( 'unavailable' );
		}
		if ( $actor->team_id !== $this->team || ! in_array( self::CAPABILITY, $actor->capabilities, true ) ) {
			throw new Errors( 'forbidden' );
		}
		return $actor;
	}
}
