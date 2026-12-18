<?php
/**
 * Explicación de políticas de envío vigentes.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Ports\ReplyComposer;
use DateTimeImmutable;

/** Responde con texto revisado y vigente suministrado por el servidor. */
final readonly class ExplainShipping {
	/**
	 * Recibe una política de negocio verificada y la fecha de consulta.
	 *
	 * @param ReplyComposer        $copy Mensajes públicos.
	 * @param array<string, mixed> $policy Política con fuente, revisión, vigencia y textos.
	 * @param DateTimeImmutable    $today Fecha de consulta del servidor.
	 */
	public function __construct( private ReplyComposer $copy, private array $policy, private DateTimeImmutable $today ) {}

	/**
	 * Responde una consulta general o por destino. Los pedidos concretos requieren ayuda privada.
	 *
	 * @param string|null $destination Destino solicitado, si existe.
	 * @param bool        $specific_order Si se consulta un pedido concreto.
	 * @param bool        $needs_destination Si el costo solicitado depende del destino.
	 * @throws \InvalidArgumentException Si falta el mensaje público de ayuda.
	 */
	public function handle( ?string $destination = null, bool $specific_order = false, bool $needs_destination = false ): string {
		if ( $specific_order || ! self::valid_policy( $this->policy, $this->today ) || ! is_string( $this->policy['text'] ?? null ) ) {
			return $this->copy->render( 'handoff' );
		}
		if ( null === $destination || '' === trim( $destination ) ) {
			return $needs_destination ? $this->copy->render( 'shipping' ) : $this->policy['text'];
		}
		$destinations = $this->policy['destinations'] ?? array();
		$text         = is_array( $destinations ) ? ( $destinations[ trim( $destination ) ] ?? null ) : null;
		return is_string( $text ) && self::public_text( $text ) ? $text : $this->copy->render( 'handoff' );
	}

	/**
	 * Comprueba la procedencia y vigencia de una política entregada por negocio.
	 *
	 * @param array<string, mixed> $policy Política confiable del servidor.
	 * @param DateTimeImmutable    $today Fecha de consulta.
	 */
	public static function valid_policy( array $policy, DateTimeImmutable $today ): bool {
		foreach ( array( 'source', 'reviewed_by', 'reviewed_at', 'starts_on', 'ends_on', 'text' ) as $field ) {
			if ( ! self::public_text( $policy[ $field ] ?? null ) ) {
				return false;
			}
		}
		if ( ! is_string( $policy['source'] ) ) {
			return false;
		}
		$url = filter_var( $policy['source'], FILTER_VALIDATE_URL );
		if ( false === $url || ! str_starts_with( strtolower( $url ), 'https://' ) ) {
			return false;
		}
		foreach ( array( 'reviewed_at', 'starts_on', 'ends_on' ) as $field ) {
			if ( ! is_string( $policy[ $field ] ) ) {
				return false;
			}
			$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $policy[ $field ] );
			if ( false === $date || $date->format( 'Y-m-d' ) !== $policy[ $field ] ) {
				return false;
			}
		}
		$day = $today->format( 'Y-m-d' );
		return $policy['reviewed_at'] <= $day && $policy['starts_on'] <= $day && $day <= $policy['ends_on'];
	}

	/**
	 * Admite exclusivamente texto público plano no vacío.
	 *
	 * @param mixed $text Texto a validar.
	 */
	public static function public_text( mixed $text ): bool {
		return is_string( $text ) && '' !== trim( $text ) && 1 === preg_match( '//u', $text )
			&& 0 === preg_match( '/[<>\x00-\x1F\x7F]|\{\{|\}\}/', $text );
	}
}
