<?php
/**
 * Reserva única de contacto compartida entre canales.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Ports;

/** Una fila por motivo, persona y período. Ganar la reserva es una sola escritura condicional. */
interface ContactReservations {
	/** Reserva tomada por quien la pide. */
	public const WON = 'won';
	/** Otro proceso la tiene y aún no cerró. */
	public const HELD = 'held';
	/** Ya salió un contacto en este período. */
	public const SENT = 'sent';
	/** Un envío anterior quedó incierto: nadie reenvía hasta conciliarlo. */
	public const RECONCILE = 'reconcile';

	/**
	 * Intenta tomar la reserva. Solo una fila liberada puede volver a tomarse.
	 *
	 * @param string $key Clave de 64 caracteres hexadecimales.
	 * @param string $channel Canal que la pide.
	 * @param string $token Identificador de quien la pide.
	 * @param string $person Clave de persona de 64 caracteres hexadecimales, para el límite de 7 días.
	 * @return string `won`, `held`, `sent` o `reconcile`.
	 */
	public function claim( string $key, string $channel, string $token, string $person ): string;

	/**
	 * Indica si la persona (o un alias suyo) tiene otra reserva comercial abierta, enviada o en conciliación en los últimos días.
	 * Una conciliación cuenta: pudo haber salido.
	 *
	 * @param string[] $persons Claves de persona de 64 caracteres hexadecimales.
	 * @param string   $except_key Clave de la reserva propia, que no cuenta.
	 * @param int      $days Días móviles.
	 * @return bool
	 */
	public function recent( array $persons, string $except_key, int $days ): bool;

	/**
	 * Cierra la reserva si todavía es de ese titular.
	 *
	 * @param string $key Clave.
	 * @param string $token Titular.
	 * @param string $state `sent`, `released` o `reconcile`.
	 * @return bool Verdadero si cambió una fila.
	 */
	public function settle( string $key, string $token, string $state ): bool;

	/**
	 * Pasa a conciliación las reservas abiertas hace más de `$seconds`. Además resuelve como enviadas las conciliaciones de más de
	 * 30 días (con una fila de rastro) y purga las liberadas o enviadas de más de 90 días.
	 *
	 * @param int $seconds Antigüedad mínima.
	 * @return int Reservas abiertas que pasaron a conciliación.
	 */
	public function expire_stale( int $seconds ): int;
}
