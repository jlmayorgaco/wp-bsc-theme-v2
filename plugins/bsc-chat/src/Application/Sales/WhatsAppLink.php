<?php
/** El historial solo guarda etapa, generación, fecha y referencia a la selección. */
declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Sales\Cart;

final class WhatsAppLink {
	public const PREFIX = 'Cuenta WA · ';
	public const ASK = 'Si ya tienes cuenta en BSC, envíame solo su correo para recibir un enlace de verificación. No compartas la clave ni el enlace por aquí. Si prefieres, pide una asesora.';
	public const CHECK = 'Revisa tu correo. Si recibes el enlace, confirma que el número sea el tuyo y vuelve a escribir «continuar» aquí. Vence en 15 minutos. Si no llega, pide una asesora.';
	public const LINKED = 'Tu cuenta está vinculada a este chat. ¿Quieres cotizar productos o consultar un pedido?';

	public static function requested( string $text ): bool {
		return 1 === preg_match( '/^(?:quiero )?(?:verificar|vincular|conectar) (?:mi |la )?cuenta(?: de bsc)?[.!]?$/iuD', trim( $text ) );
	}

	public static function marker( Conversation $thread, int $now, ?Cart $cart = null, string $step = 'email' ): string {
		return self::PREFIX . json_encode( array(
			'g' => $thread->generation, 'at' => $now, 'step' => $step,
			'cart' => $cart?->id, 'version' => $cart?->version,
		), JSON_THROW_ON_ERROR );
	}

	/** Un único texto tras la pregunta entregada, en la misma generación. */
	public static function answer( Conversation $thread, array $history, int $now ): ?array {
		$inputs = array();
		while ( $history && 'customer' === end( $history )->author ) {
			$inputs[] = array_pop( $history );
		}
		$prompt = array_pop( $history );
		$marker = array_pop( $history );
		if ( 'system' !== $marker?->author || 'event' !== $marker->kind || ! str_starts_with( $marker->body, self::PREFIX ) ) {
			return null;
		}
		$state = json_decode( substr( $marker->body, strlen( self::PREFIX ) ), true, 8, JSON_THROW_ON_ERROR );
		$ask = 'email' === $state['step'];
		if ( 1 !== count( $inputs ) || 'text' !== $inputs[0]->kind || Delivery::Received !== $inputs[0]->delivery ||
			'bot' !== $prompt?->author || 'text' !== $prompt->kind || ( $ask ? self::ASK : self::CHECK ) !== $prompt->body ||
			! in_array( $prompt->delivery, array( Delivery::Sent, Delivery::Delivered, Delivery::Read ), true ) ||
			$state['g'] !== $thread->generation || $now < $state['at'] || $now - $state['at'] >= 900 ) {
			return array( 'review' => true );
		}
		$text = trim( $inputs[0]->body );
		if ( $ask ) {
			if ( strlen( $text ) > 254 || ! filter_var( $text, FILTER_VALIDATE_EMAIL ) ) {
				return array( 'review' => true );
			}
			$state['email'] = $text;
		} elseif ( 'check' !== $state['step'] || ! preg_match( '/^(?:continuar|ya verifiqu[eé]|ya confirm[eé])[.!]?$/iuD', $text ) ) {
			return array( 'review' => true );
		}
		return $state;
	}
}
