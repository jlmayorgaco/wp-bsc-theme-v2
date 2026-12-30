<?php
/**
 * Envío de plantillas de WhatsApp aprobadas.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Application\Data\DeliveryResult;
use BSC\Chat\Application\Data\InboundEvent;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Ports\ReferencedChannelAdapter;
use BSC\Chat\Ports\RichChannelAdapter;

/**
 * Añade al transporte las plantillas, y solo las de una lista cerrada.
 *
 * Fuera de la ventana de 24 h el único mensaje permitido es una plantilla aprobada. La política decide antes de llegar aquí y
 * esta lista es la segunda barrera: una plantilla que no figure con su idioma aprobado no genera ninguna petición.
 */
final readonly class TemplateSender implements ReferencedChannelAdapter, RichChannelAdapter {
	/**
	 * Envuelve el transporte con las plantillas aprobadas.
	 *
	 * @param Transport             $transport Transporte de WhatsApp.
	 * @param array<string,string>  $approved Idioma aprobado por nombre de plantilla.
	 */
	public function __construct( private Transport $transport, private array $approved ) {}

	/**
	 * Copia que adjunta el ID del trabajo de envío a cada petición.
	 *
	 * @param string $reference UUID del trabajo.
	 */
	public function with_reference( string $reference ): static {
		return new static( $this->transport->with_reference( $reference ), $this->approved );
	}

	/**
	 * Normaliza un evento con el transporte.
	 *
	 * @param array<string,mixed> $data Evento.
	 */
	public function normalize( array $data ): InboundEvent {
		return $this->transport->normalize( $data );
	}

	/**
	 * Envía texto libre. La política de la ventana ya lo autorizó.
	 *
	 * @param string $account Cuenta.
	 * @param string $sender Destinatario.
	 * @param string $body Texto.
	 */
	public function send( string $account, #[\SensitiveParameter] string $sender, #[\SensitiveParameter] string $body ): DeliveryResult {
		return $this->transport->send( $account, $sender, $body );
	}

	/**
	 * CAN06: envía un mensaje enriquecido (botones, tarjeta o lista numerada). La política de la ventana ya lo autorizó.
	 *
	 * @param string              $account Cuenta.
	 * @param string              $sender Destinatario.
	 * @param array<string,mixed> $encoded Carga del codificador.
	 */
	public function send_rich( string $account, #[\SensitiveParameter] string $sender, array $encoded ): DeliveryResult {
		return $this->transport->send_rich( $account, $sender, $encoded );
	}

	/**
	 * Envía una plantilla aprobada, o falla sin tocar la red.
	 *
	 * @param string $account Cuenta.
	 * @param string $sender Destinatario.
	 * @param string $template Nombre de la plantilla.
	 * @param list<string> $variables Valores de {{1}}, {{2}}... del cuerpo; vacío si la plantilla no tiene.
	 */
	public function send_template( string $account, #[\SensitiveParameter] string $sender, string $template, array $variables = array() ): DeliveryResult {
		$language = $this->approved[ $template ] ?? null;
		if ( ! is_string( $language ) ) {
			return new DeliveryResult( Delivery::Failed );
		}
		return $this->transport->send_template( $account, $sender, $template, $language, $variables );
	}
}
