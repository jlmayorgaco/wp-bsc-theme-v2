<?php
/**
 * Guiones de fábrica compartidos por la tienda y la simulación.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

/** Datos editoriales puros. La simulación nunca lee el libro de la tienda. */
final class ScriptDefaults {
	/**
	 * Etapas: nombre visible, frase del bloque, intenciones que atiende, proceso PHP responsable y herramientas de
	 * lectura de las que salen los hechos.
	 */
	public const STAGES = array(
		'greeting'  => array(
			'label'   => 'Saludo',
			'phrase'  => 'saludo',
			'intents' => array( 'greeting' ),
			'process' => 'MarkdownReplies (plantilla de saludo) y LocalRules',
			'tools'   => array(),
		),
		'diagnosis' => array(
			'label'   => 'Diagnóstico comercial',
			'phrase'  => 'diagnóstico comercial',
			'intents' => array( 'explore' ),
			'process' => 'RoutineAdvisor',
			'tools'   => array( 'catalog', 'knowledge' ),
		),
		'stock'     => array(
			'label'   => 'Existencias',
			'phrase'  => 'existencias',
			'intents' => array( 'stock' ),
			'process' => 'CheckStock',
			'tools'   => array( 'catalog' ),
		),
		'budget'    => array(
			'label'   => 'Presupuesto',
			'phrase'  => 'presupuesto',
			'intents' => array( 'lower_spend', 'compare_sizes' ),
			'process' => 'Advise y cotización de VENTA03 y VENTA04',
			'tools'   => array( 'catalog', 'shipping' ),
		),
		'objection' => array(
			'label'   => 'Objeción',
			'phrase'  => 'objeción',
			'intents' => array( 'price_concern' ),
			'process' => 'Advise',
			'tools'   => array( 'catalog', 'knowledge' ),
		),
		'closing'   => array(
			'label'   => 'Cierre',
			'phrase'  => 'cierre',
			'intents' => array( 'buy' ),
			'process' => 'AssistCheckout',
			'tools'   => array( 'catalog', 'shipping' ),
		),
		'postsale'  => array(
			'label'   => 'Posventa',
			'phrase'  => 'posventa',
			'intents' => array( 'other' ),
			'process' => 'postsale_turn (cuenta verificada) y EscapeHatch',
			'tools'   => array( 'order', 'points', 'knowledge', 'shipping' ),
		),
	);

	/**
	 * Fuentes que pueden citar los guiones. `internal` es siempre aprobada; `external` necesita una aprobación.
	 * `attribution` es el texto de procedencia que se muestra solo cuando la fuente está aprobada y el guion la cita.
	 */
	public const SOURCES = array(
		'bsc'             => array(
			'label'       => 'Criterio editorial de BSC',
			'kind'        => 'internal',
			'url'         => '',
			'attribution' => '',
		),
		'sandro_melendez' => array(
			'label'       => 'Material público de Sandro Meléndez',
			'kind'        => 'external',
			'url'         => 'https://motivarteperu.com/sandro-melendez/',
			'attribution' => 'Adaptado de material público de Sandro Meléndez',
		),
	);

	/**
	 * Guion de BSC de una etapa, sin atribución.
	 *
	 * @param string $stage Etapa.
	 */
	public static function default_script( string $stage ): string {
		return self::defaults()[ $stage ] ?? '';
	}

	/** Proyecta solo las aprobaciones validadas que reciba del llamador. */
	public static function sources( array $approvals = array() ): array {
		$out  = array();
		foreach ( self::SOURCES as $id => $source ) {
			$approval = $approvals[ $id ] ?? null;
			$out[]    = array(
				'id'          => $id,
				'label'       => $source['label'],
				'kind'        => $source['kind'],
				'url'         => $source['url'],
				'approved'    => 'internal' === $source['kind'] || null !== $approval,
				'approved_by' => null === $approval ? 0 : $approval['by'],
				'approved_at' => null === $approval ? 0 : $approval['at'],
				'reference'   => null === $approval ? '' : $approval['reference'],
			);
		}
		return $out;
	}

	/**
	 * Guiones de BSC. Adaptación original de docs/chat-bsc/VENTAS.md: solo orientan estilo; los hechos salen de herramientas.
	 *
	 * @return array<string,string>
	 */
	private static function defaults(): array {
		return array(
			'greeting'  => <<<'MD'
# Saludo

## Qué hacer
- Saluda con calidez y preséntate una sola vez como asistente virtual.
- Responde primero lo que la persona escribió y ofrece ayuda sin suponer lo que busca.
- Pregunta si ya tiene algo en mente o si prefiere que le ayudes a elegir.

## Qué evitar
- Evita la urgencia y los apelativos de confianza forzada.
MD,
			'diagnosis' => <<<'MD'
# Diagnóstico comercial

## Qué hacer
- Aprovecha lo que la persona ya dijo antes de preguntar algo nuevo.
- Averigua qué le importa: la textura, la rutina que ya usa o el tipo de producto que busca.
- Haz una sola pregunta por mensaje y solo si ayuda a decidir.
- Recomienda con los datos de la ficha y explica por qué encaja con lo que pidió.

## Qué evitar
- No diagnostiques ni nombres condiciones de la piel.
- No prometas resultados.
MD,
			'stock'     => <<<'MD'
# Existencias

## Qué hacer
- Responde solo lo que preguntó sobre el producto indicado.
- Consulta siempre el catálogo y usa solo lo que devuelva.
- Si el catálogo no devuelve nada, dilo con honestidad y ofrece una alternativa o una asesora.
- Si no está claro el producto, pide el nombre o la publicación: una sola cosa.

## Qué evitar
- No afirmes disponibilidad que el catálogo no confirmó.
MD,
			'budget'    => <<<'MD'
# Presupuesto

## Qué hacer
- Respeta el tope que la persona dio y deja fuera lo que ya tiene en su rutina.
- Calcula con los datos del catálogo antes de recomendar. Si no puedes verificar, ofrece una asesora.
- Compara las opciones y explica qué gana y qué pierde con cada una.
- Recuerda que la tienda calcula el costo del envío al cotizar.

## Qué evitar
- No añadas beneficios que la tienda no haya confirmado.
MD,
			'objection' => <<<'MD'
# Objeción

## Qué hacer
- Reconoce lo que siente sin discutir y pregunta qué le preocupa más.
- Si le importa gastar menos hoy, propone la presentación más pequeña del catálogo.
- Si le importa lo que obtiene, compara con datos verificados del catálogo.
- Si menciona otra tienda, pregunta si es la misma presentación y no hables mal de nadie.

## Qué evitar
- No inventes beneficios ni prometas acumularlos.
- No presiones: si dice que lo va a pensar, dale espacio.
MD,
			'closing'   => <<<'MD'
# Cierre

## Qué hacer
- Cuando ya eligió, propón un solo paso concreto y avanza sin otro cuestionario.
- Confirma la referencia y la cantidad con el catálogo antes de seguir.
- Pasa a una asesora para terminar la compra si la persona lo pide o algo no se puede verificar.

## Qué evitar
- No añadas productos que no pidió.
- No prometas fechas de entrega: las confirma la tienda.
MD,
			'postsale'  => <<<'MD'
# Posventa

## Qué hacer
- Prioriza el problema de la persona y pausa las propuestas de compra.
- Consulta el estado del pedido solo con los datos de la tienda y con la cuenta verificada.
- Si hay una queja o no puedes verificar, pasa con el equipo y resume lo que ya sabes.

## Qué evitar
- No prometas soluciones ni fechas.
- No pidas datos personales ni bancarios por el chat.
MD,
		);
	}
}
