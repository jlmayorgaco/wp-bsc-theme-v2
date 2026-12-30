<?php
/** Operaciones ficticias de la tienda. Ningún turno de clienta puede certificar un ingreso. */
declare(strict_types=1);

namespace BSC\Chat\Application\Simulation;

use BSC\Chat\Domain\Assistant\StoreReplies;
use InvalidArgumentException;

final class PracticeDesk {
	private const BANKS = array( 'nequi' => 'Nequi', 'bancolombia' => 'Bancolombia', 'breb' => 'llave Bre-B' );
	private const ACTIONS = array(
		'photo_catalog' => array( 'Foto de sérum', 'customer' ),
		'photo_external' => array( 'Foto fuera de catálogo', 'customer' ),
		'voice_sample' => array( 'Nota de voz', 'customer' ),
		'reminder_allow' => array( 'Autorizar un recordatorio', 'customer' ),
		'reminder_stop' => array( 'Cancelar recordatorio', 'customer' ),
		'reminder_test' => array( 'Simular abandono y recordatorio', 'supervisor' ),
		'bank_exact' => array( 'Simular ingreso completo verificado', 'supervisor' ),
		'bank_short' => array( 'Simular faltante de $900', 'supervisor' ),
		'bank_tenth' => array( 'Simular pago de la décima parte', 'supervisor' ),
		'bank_proof' => array( 'Enviar comprobante ficticio', 'customer' ),
		'special_request' => array( 'Pedir cotización por encargo', 'customer' ),
		'special_reply' => array( 'Enviar cotización de prueba', 'agent' ),
		'special_accept' => array( 'Coordinar el encargo con la asesora', 'customer' ),
		'consult_request' => array( 'Agendar asesoría · $30.000', 'customer' ),
		'consult_paid' => array( 'Simular pago verificado de asesoría', 'supervisor' ),
		'consult_form' => array( 'Simular formulario y fotos recibidos', 'customer' ),
		'consult_pdf' => array( 'Entregar rutina de ejemplo y reanudar', 'agent' ),
		'desk_cancel' => array( 'Volver a la compra', 'customer' ),
	);

	public static function interpret( array $s, string $q ): ?string {
		$yes = (bool) preg_match( '/^(?:si|dale|listo|de acuerdo|ok|claro|si claro|si dale)(?: por favor)?$/', $q );
		if ( ! empty( $s['special_quoted'] ) && ( $yes || in_array( $q, array( 'lo quiero', 'me interesa', 'acepto el encargo', 'quiero el encargo' ), true ) ) ) {
			return 'special_accept';
		}
		if ( $yes && ! empty( $s['ask_special'] ) ) {
			return 'special_request';
		}
		if ( $yes && 'advice' === ( $s['desk'] ?? '' ) ) {
			return 'consult_request';
		}
		if ( $yes && in_array( $s['stage'], array( 'wa_permission', 'wa_saved' ), true ) ) {
			return match ( $s['stage'] ) {
				'wa_permission' => 'wa_consent',
				'wa_saved' => 'saved_address',
			};
		}
		return match ( true ) {
			(bool) preg_match( '/^(?:no me recuerdes|no me escribas|cancelar recordatorio|no quiero recordatorios|baja|stop)$/', $q ) => 'reminder_stop',
			(bool) preg_match( '/^(?:recuerdame (?:este |el )?carrito|quiero un recordatorio)$/', $q ) => 'reminder_allow',
			(bool) preg_match( '/^(?:tengo cuenta|ya (?:he )?compre(?: antes)?|ya soy client[ae]|soy client[ae] antigu[oa])$/', $q ) => 'member',
			(bool) preg_match( '/^(?:soy nuev[oa]|no tengo cuenta|(?:es )?mi primera compra|invitad[ao])$/', $q ) => 'guest',
			(bool) preg_match( '/^(?:quiero pagar|terminar (?:la )?compra|eso es todo|cuanto es|cuanto seria|listo cuanto es|cuanto es en total|vamos a pagar)$/', $q ) && 'cart' === $s['stage'] => 'quote',
			(bool) preg_match( '/^(?:si )?(?:confirmo|confirmar pedido|confirmo la compra)$/', $q ) => 'wa_summary' === $s['stage'] ? 'wa_review' : 'confirm',
			(bool) preg_match( '/^(?:medellin|datos de prueba|usar datos de prueba|medellin calle de prueba)$/', $q ) => 'new_address',
			(bool) preg_match( '/^(?:como va mi pedido|(?:tienes |me pasas |me mandas |cual es )?(?:la |mi )?(?:numero de )?guia(?: de envio)?(?: por favor)?)$/', $q ) => 'tracking',
			(bool) preg_match( '/^(?:ya (?:lo )?recibi|me llego|llego todo bien)$/', $q ) => 'received',
			(bool) preg_match( '/^(?:prefiero |por |pago (?:con |por )?|quiero pagar (?:por |con )?|con |transferencia (?:a )?)?(nequi|bancolombia|(?:llave )?bre ?-?b|llave|wompi)(?: por favor)?$/', $q, $m ) => in_array( $m[1], array( 'wompi', 'nequi', 'bancolombia' ), true ) ? $m[1] : 'breb',
			(bool) preg_match( '/^(?:el |la )?mism[ao](?: direccion)?$/', $q ) => 'saved_address',
			(bool) preg_match( '/^(?:quiero |solicitar )?(?:cotizar )?(?:por )?encargo$/', $q ) => 'special_request',
			default => null,
		};
	}

	public static function route( array &$s, array $rule, string &$answer ): void {
		$topic = $rule['topic'];
		if ( ! empty( $s['desk'] ) && 'advice' !== $s['desk'] && empty( $rule['handoff'] ) ) {
			return;
		}
		unset( $s['desk'] );
		if ( 'advice' === $topic ) {
			$s['desk'] = 'advice';
		} elseif ( 'consult' === $topic ) {
			$s['desk'] = 'consult_payment';
			$answer = 'Tu asesoría personalizada cuesta $30.000, redimibles en productos 💖 Al confirmar el pago de prueba te compartiremos las preguntas. No envíes información personal en esta práctica.';
		} elseif ( ! empty( $rule['handoff'] ) ) {
			$s['desk'] = $topic;
			$s['owner'] = 'waiting';
		}
	}

	public static function actions( array $s, array &$ids, array &$defs ): void {
		$defs += self::ACTIONS;
		$desk = $s['desk'] ?? '';
		if ( 'agent' === $s['owner'] ) {
			if ( in_array( $desk, array( 'special', 'consult_review' ), true ) ) {
				$ids = array( 'special' === $desk ? 'special_reply' : 'consult_pdf', 'note', 'reply' );
			}
			return;
		}
		if ( 'bot' !== $s['owner'] ) {
			return;
		}
		if ( 'identity' === $s['stage'] ) {
			$ids = array( 'member', 'guest', 'human' );
		}
		if ( in_array( $s['stage'], array( 'browse', 'catalog', 'cart' ), true ) ) {
			array_push( $ids, 'photo_catalog', 'photo_external', 'voice_sample' );
		}
		if ( in_array( $s['stage'], array( 'cart', 'quoted' ), true ) && ! $desk && empty( $s['store_closed'] ) ) {
			if ( 'allowed' === ( $s['followup'] ?? '' ) ) {
				array_push( $ids, 'reminder_stop', 'reminder_test' );
			} elseif ( ! isset( $s['followup'] ) ) {
				$ids[] = 'reminder_allow';
			}
		}
		if ( in_array( $s['stage'], array( 'checkout', 'payment_failed' ), true ) && ! empty( $s['account'] ) ) {
			foreach ( self::BANKS as $id => $label ) {
				$defs[ $id ] = array( 'Pagar con ' . $label, 'customer' );
				$ids[] = $id;
			}
		}
		if ( 'payment_pending' === $s['stage'] && isset( self::BANKS[ $s['method'] ?? '' ] ) ) {
			$ids = array( 'bank_proof', 'bank_exact', 'human', 'change_order' );
			if ( ! isset( $s['shortfall'] ) ) {
				if ( $s['total'] > 900 ) {
					$ids[] = 'bank_short';
				}
				$ids[] = 'bank_tenth';
				$ids[] = 'payment_reject';
			}
		}
		if ( ! empty( $s['unavailable'] ) ) {
			$ids[] = 'special_request';
		}
		if ( ! empty( $s['special_quoted'] ) ) {
			$ids[] = 'special_accept';
		}
		if ( 'advice' === $desk ) {
			$ids[] = 'consult_request';
		}
		if ( 'consult_payment' === $desk || 'consult_form' === $desk ) {
			$ids = array( 'consult_payment' === $desk ? 'consult_paid' : 'consult_form', 'desk_cancel', 'human' );
		}
	}

	public static function apply( array &$s, string $action, ?int $quoteCop = null ): array {
		$total = '$' . number_format( $s['total'], 0, ',', '.' );
		if ( isset( self::BANKS[ $action ] ) ) {
			$s['stage'] = 'payment_pending';
			$s['method'] = $action;
			$s['payment'] = 'pending';
			$s['order'] = 'DEMO-1001';
			$bank = self::BANKS[ $action ];
			return array( 'Pago con ' . $bank, "¡Listo! ✨ El total es $total COP por $bank. Es una simulación, no transfieras dinero. Puedes probar el envío de un comprobante.", 'bot' );
		}
		switch ( $action ) {
			case 'bank_proof':
				return array( 'Te comparto mi comprobante de prueba.', StoreReplies::RECEIPT, 'bot' );
			case 'bank_short':
			case 'bank_tenth':
				$s['shortfall'] = 'bank_short' === $action ? 900 : $s['total'] - intdiv( $s['total'], 10 );
				$missing = '$' . number_format( $s['shortfall'], 0, ',', '.' );
				$s['effects'][] = 'Ingreso parcial. No se libera el pedido.';
				return array( '', "El total es $total y faltan $missing COP. Una asesora debe revisar la diferencia antes del despacho. No repitas el pago completo.", 'bot' );
			case 'special_request':
				$s['owner'] = 'waiting';
				$s['desk'] = 'special';
				return array( '¿Me lo pueden conseguir por encargo?', 'Vamos a revisar si podemos traerlo 💖 Te confirmaremos precio y plazo por aquí.', 'bot' );
			case 'special_reply':
				$s['owner'] = 'bot';
				$s['special_quoted'] = true;
				unset( $s['desk'], $s['unavailable'] );
				$amount = '$' . number_format( $quoteCop ?? 85000, 0, ',', '.' );
				return array( '', '¡Listo! La cotización de ejemplo para tu encargo es de ' . $amount . ', antes del envío. ¿Quieres que coordinemos el encargo con la asesora?', 'agent' );
			case 'special_accept':
				$s['owner'] = 'waiting';
				$s['desk'] = 'coordination';
				return array( 'Quiero coordinar el encargo.', '¡Perfecto! 💖 Le aviso a la asesora para confirmar el plazo y el envío contigo antes de pagar. El encargo sigue separado del carrito de la tienda.', 'bot' );
			case 'consult_request':
				$s['desk'] = 'consult_payment';
				return array( 'Quiero agendar la asesoría.', '¡Perfecto! 😊 La asesoría vale $30.000, redimibles en productos. En Supervisión puedes simular la confirmación del pago.', 'bot' );
			case 'consult_paid':
				$s['desk'] = 'consult_form';
				return array( '', "Pago de asesoría simulado. Usa solo el botón de datos ficticios.\n" . StoreReplies::FORM, 'bot' );
			case 'consult_form':
				$s['desk'] = 'consult_review';
				$s['owner'] = 'waiting';
				return array( 'Formulario y fotos de ejemplo enviados.', StoreReplies::RECEIVED, 'bot' );
			case 'consult_pdf':
				$s['owner'] = 'bot';
				unset( $s['desk'] );
				return array( '', '¡Listo! 💖 Tu asesora preparó la rutina. En esta práctica se simula la entrega del PDF. ¿Quieres que revisemos los productos?', 'agent' );
			case 'desk_cancel':
				unset( $s['desk'] );
				return array( 'Volver a la compra', '¡Claro! Conservé tu carrito. ¿Qué te gustaría revisar?', 'bot' );
		}
		throw new InvalidArgumentException( 'Paso de práctica no disponible.' );
	}

	public static function summary( array $s ): ?string {
		return match ( true ) {
			'consult_payment' === ( $s['desk'] ?? '' ) => 'Simula el pago de la asesoría en Supervisión.',
			'consult_form' === ( $s['desk'] ?? '' ) => 'Usa el formulario de ejemplo sin introducir datos personales.',
			isset( $s['shortfall'] ) => 'Pago incompleto. Revisa la diferencia en Supervisión.',
			'payment_pending' === $s['stage'] && isset( self::BANKS[ $s['method'] ?? '' ] ) => 'Simula el ingreso bancario en Supervisión.',
			'checkout' === $s['stage'] => 'Elige el medio de pago de prueba.',
			default => null,
		};
	}
}
