<?php
/**
 * Identidad de canal.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

use DateTimeImmutable;
use InvalidArgumentException;

/** Vínculo entre una identidad del canal y un cliente verificado. */
final readonly class Identity {
	/** Duración de autorización de lectura para WhatsApp. */
	public const WHATSAPP_READ_TTL = 86400;
	/**
	 * Construye una identidad independiente por canal y cuenta.
	 *
	 * @param string                 $channel     Canal.
	 * @param string                 $account     Cuenta empresarial.
	 * @param string                 $subject     Remitente opaco.
	 * @param int|null               $customer_id Cliente vinculado.
	 * @param DateTimeImmutable|null $verified_at Verificación del vínculo.
	 * @param string|null            $id Identificador interno, si ya existe.
	 * @throws InvalidArgumentException Si el vínculo o la identidad son inválidos.
	 */
	public function __construct(
		public string $channel,
		public string $account,
		public string $subject,
		public ?int $customer_id = null,
		public ?DateTimeImmutable $verified_at = null,
		public ?string $id = null
	) {
		if ( ! in_array( $channel, array( 'whatsapp', 'instagram', 'web' ), true ) || '' === trim( $account ) || '' === trim( $subject ) || ( null !== $id && '' === trim( $id ) ) ) {
			throw new InvalidArgumentException( 'invalid_identity' );
		}
		if ( ( null === $customer_id ) !== ( null === $verified_at ) || ( null !== $customer_id && $customer_id < 1 ) ) {
			throw new InvalidArgumentException( 'invalid_customer_link' );
		}
	}

	/**
	 * Comprueba la fecha de verificación contra el instante consultado.
	 *
	 * @param DateTimeImmutable $now Instante de consulta.
	 * @return bool Si existe un vínculo verificado hasta ese instante.
	 */
	public function is_verified_at( DateTimeImmutable $now ): bool {
		return null !== $this->verified_at && $this->verified_at <= $now &&
			( 'whatsapp' !== $this->channel || $now->getTimestamp() - $this->verified_at->getTimestamp() < self::WHATSAPP_READ_TTL );
	}
}
