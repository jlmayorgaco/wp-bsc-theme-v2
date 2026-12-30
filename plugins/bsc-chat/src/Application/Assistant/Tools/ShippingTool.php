<?php
/**
 * Herramienta de lectura: política de envío vigente.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant\Tools;

use BSC\Chat\Application\Actions\ExplainShipping;
use BSC\Chat\Ports\ReplyComposer;
use InvalidArgumentException;

/** Entrega el texto de envío aprobado y vigente de CAT04. */
final readonly class ShippingTool {
	public const NAME = 'shipping';

	/**
	 * Recibe la explicación de envíos y los mensajes aprobados.
	 *
	 * @param ExplainShipping $shipping Política de envío con fuente y vigencia.
	 * @param ReplyComposer   $copy Mensajes, para reconocer el traspaso.
	 */
	public function __construct( private ExplainShipping $shipping, private ReplyComposer $copy ) {}

	/**
	 * Lee la política general o la de un destino. Sin política vigente devuelve vacío.
	 *
	 * @param array<string,string> $args Solo `destination`.
	 * @return array{tool:string,empty:bool,confidence:float,items:list<array<string,mixed>>}
	 */
	public function run( array $args ): array {
		$empty = array(
			'tool'       => self::NAME,
			'empty'      => true,
			'confidence' => 0.0,
			'items'      => array(),
		);
		try {
			$text = $this->shipping->handle( $args['destination'] ?? null );
			if ( $text === $this->copy->render( 'handoff' ) || ToolRegistry::is_injected( $text ) ) {
				return $empty;
			}
		} catch ( InvalidArgumentException $error ) {
			return $empty;
		}
		return array(
			'tool'       => self::NAME,
			'empty'      => false,
			'confidence' => 1.0,
			'items'      => array(
				array(
					'ref'         => 's1',
					'kind'        => 'shipping',
					'label'       => 'Envíos',
					'price_cents' => null,
					'available'   => null,
					'text'        => $text,
					'source'      => null,
					'url'         => null,
					'entry_id'    => null,
				),
			),
		);
	}
}
