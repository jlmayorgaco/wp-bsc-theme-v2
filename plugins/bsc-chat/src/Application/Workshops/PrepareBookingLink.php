<?php
/**
 * Enlace de reserva de un taller por carrito.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Workshops;

use BSC\Chat\Ports\Clock;
use BSC\Chat\Ports\WorkshopBookings;

/**
 * Separa el enlace (una cotización vigente, sin cupo apartado) de la reserva. El enlace solo vive unos minutos; el cupo no se
 * aparta al abrirlo ni al llegar al carrito, sino cuando Talleres crea el pedido y lo deja pendiente de pago.
 */
final readonly class PrepareBookingLink {
	/** Vigencia del enlace, en segundos. */
	public const LINK_TTL = 900;
	/** El enlace se preparó y no aparta cupo. */
	public const READY = 'ready';
	/** Las plazas entraron al carrito; el cupo sigue sin apartarse. */
	public const IN_CART = 'cart';
	/** El precio o la cotización cambió: hay que mostrar el enlace nuevo. */
	public const CHANGED = 'changed';
	/** El enlace venció. */
	public const EXPIRED = 'expired';
	/** El horario ya no cabe, está cerrado o no existe. */
	public const UNAVAILABLE = 'unavailable';
	/** El enlace no es el que se preparó. */
	public const INVALID = 'invalid';
	/** Falló la tienda. */
	public const FAILED = 'failed';

	/**
	 * Reúne la cotización de TAL01, el puerto de Talleres y el reloj.
	 *
	 * @param QuoteSeats       $quotes Cotización vigente sin apartar cupos.
	 * @param WorkshopBookings $bookings Carrito, términos y política de Talleres.
	 * @param Clock            $clock Reloj UTC.
	 */
	public function __construct( private QuoteSeats $quotes, private WorkshopBookings $bookings, private Clock $clock ) {}

	/**
	 * Prepara el enlace contra la cotización de este momento. No escribe nada.
	 *
	 * @param string $thread_id Hilo autorizado.
	 * @param int    $team_id Equipo del hilo.
	 * @param int    $workshop_id Taller.
	 * @param string $slot_key Horario.
	 * @param int    $seats Personas.
	 * @return array{status:string,link?:array{thread_id:string,team_id:int,workshop_id:int,slot_key:string,seats:int,unit_cents:int,total_cents:int,expires_at:int,binding:string},label?:string,terms?:string,policy?:string}
	 */
	public function handle( string $thread_id, int $team_id, int $workshop_id, string $slot_key, int $seats ): array {
		if ( '' === trim( $thread_id ) || $team_id < 1 ) {
			return array( 'status' => self::INVALID );
		}
		$quote = $this->quotes->quote( $workshop_id, $slot_key, $seats );
		if ( null === $quote ) {
			return array( 'status' => self::UNAVAILABLE );
		}
		$link = array(
			'thread_id'   => $thread_id,
			'team_id'     => $team_id,
			'workshop_id' => $workshop_id,
			'slot_key'    => $slot_key,
			'seats'       => $seats,
			'unit_cents'  => $quote['unit_price']->cents,
			'total_cents' => $quote['total']->cents,
			'expires_at'  => $this->clock->now()->getTimestamp() + self::LINK_TTL,
		);
		return array(
			'status' => self::READY,
			'link'   => $link + array( 'binding' => self::binding( $link ) ),
			'label'  => $quote['label'],
			// La clienta acepta los términos en el carrito: el chat no los acepta por ella.
			'terms'  => 'required',
			'policy' => $this->bookings->policy(),
		);
	}

	/**
	 * Canjea el enlace: revalida todo y solo entonces pide el carrito. Repetirlo no aparta cupos, solo repite la lectura.
	 *
	 * @param array<string,mixed> $link Enlace tal como lo devolvió `handle()`.
	 * @return array{status:string,terms_pending?:bool,quote?:array{unit_cents:int,total_cents:int,label:string}}
	 */
	public function apply( array $link ): array {
		$fields = self::fields( $link );
		if ( null === $fields || ! hash_equals( self::binding( $fields ), (string) ( $link['binding'] ?? '' ) ) ) {
			return array( 'status' => self::INVALID );
		}
		if ( $fields['expires_at'] <= $this->clock->now()->getTimestamp() ) {
			return array( 'status' => self::EXPIRED );
		}
		$quote = $this->quotes->quote( $fields['workshop_id'], $fields['slot_key'], $fields['seats'] );
		if ( null === $quote ) {
			return array( 'status' => self::UNAVAILABLE );
		}
		if ( $quote['unit_price']->cents !== $fields['unit_cents'] || $quote['total']->cents !== $fields['total_cents'] ) {
			return array(
				'status' => self::CHANGED,
				'quote'  => array(
					'unit_cents'  => $quote['unit_price']->cents,
					'total_cents' => $quote['total']->cents,
					'label'       => $quote['label'],
				),
			);
		}
		$result = $this->bookings->add( $fields['thread_id'], $fields['team_id'], $fields['workshop_id'], $fields['slot_key'], $fields['seats'] );
		return match ( $result ) {
			WorkshopBookings::CART                           => array(
				'status'        => self::IN_CART,
				'terms_pending' => ! $this->bookings->terms_accepted(),
			),
			WorkshopBookings::FULL, WorkshopBookings::CLOSED => array( 'status' => self::UNAVAILABLE ),
			default                                          => array( 'status' => self::FAILED ),
		};
	}

	/**
	 * Valida la forma del enlace.
	 *
	 * @param array<string,mixed> $link Enlace recibido.
	 * @return array{thread_id:string,team_id:int,workshop_id:int,slot_key:string,seats:int,unit_cents:int,total_cents:int,expires_at:int}|null
	 */
	private static function fields( array $link ): ?array {
		$out = array();
		foreach ( array( 'thread_id', 'slot_key' ) as $name ) {
			if ( ! is_string( $link[ $name ] ?? null ) || '' === $link[ $name ] ) {
				return null;
			}
			$out[ $name ] = $link[ $name ];
		}
		foreach ( array( 'team_id', 'workshop_id', 'seats', 'unit_cents', 'total_cents', 'expires_at' ) as $name ) {
			if ( ! is_int( $link[ $name ] ?? null ) || $link[ $name ] < 1 ) {
				return null;
			}
			$out[ $name ] = $link[ $name ];
		}
		return $out;
	}

	/**
	 * Huella de los datos del enlace: un campo cambiado no sirve.
	 *
	 * @param array<string,mixed> $fields Campos validados.
	 */
	private static function binding( array $fields ): string {
		return hash(
			'sha256',
			implode( '|', array( 'bsc-chat-workshop-link', $fields['thread_id'], $fields['team_id'], $fields['workshop_id'], $fields['slot_key'], $fields['seats'], $fields['unit_cents'], $fields['total_cents'], $fields['expires_at'] ) )
		);
	}
}
