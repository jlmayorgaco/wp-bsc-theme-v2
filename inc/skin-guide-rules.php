<?php
/**
 * WEB-13: reglas de la guía de piel. ESTE es el único archivo que hay que editar
 * para cambiar qué respuesta lleva a qué categorías del catálogo y los topes de presupuesto.
 *
 * Devuelve un arreglo simple. inc/skin-guide.php lo lee y no tiene ninguna regla propia.
 * También se puede ajustar sin tocar este archivo con el filtro `bsc_skin_guide_rules`.
 *
 * Cómo editar:
 * - La clave de cada respuesta (p. ej. 'sensible') es lo que viaja en la URL; no uses tildes ni espacios.
 * - 'label' es el texto que ve la clienta en el formulario y en el mensaje de WhatsApp.
 * - 'terms' son los SLUGS de categorías de producto (product_cat) que ya existen en la tienda.
 *   Si pones varios, el producto entra con que tenga al menos uno. Si un slug no existe, se ignora.
 */
defined( 'ABSPATH' ) || exit;

return array(

	// Pregunta 1: "Mi piel". Tipo de piel.
	'piel'         => array(
		'grasa'    => array( 'label' => 'Piel grasa', 'terms' => array( 'sk-tipo-piel-grasa' ) ),
		'seca'     => array( 'label' => 'Piel seca', 'terms' => array( 'sk-tipo-piel-seca' ) ),
		'mixta'    => array( 'label' => 'Piel mixta', 'terms' => array( 'sk-tipo-piel-mixta' ) ),
		'normal'   => array( 'label' => 'Piel normal', 'terms' => array( 'sk-tipo-piel-normal' ) ),
		// El catálogo no tiene un tipo "sensible": se busca por la necesidad "Rojez".
		'sensible' => array( 'label' => 'Piel sensible', 'terms' => array( 'sk-necesidad-rojez' ) ),
	),

	// Pregunta 2: "Lo que busco". Necesidad principal.
	'necesidad'    => array(
		// Hidratación -> categoría "Resequedad".
		'hidratacion' => array( 'label' => 'Hidratación', 'terms' => array( 'sk-necesidad-resequedad' ) ),
		// Manchas (el slug del catálogo tiene un error de digitación: "machas").
		'manchas'     => array( 'label' => 'Manchas', 'terms' => array( 'sk-necesidad-machas' ) ),
		// Acné y poros -> "Acné" + "Puntos negros".
		'acne'        => array( 'label' => 'Acné y poros', 'terms' => array( 'sk-necesidad-acne', 'sk-necesidad-puntos-negros' ) ),
		// Barrera de la piel -> ingrediente "Ceramidas".
		'barrera'     => array( 'label' => 'Barrera de la piel', 'terms' => array( 'sk-ingredient-ceramidas' ) ),
		// Protección solar -> protectores solares en crema.
		'solar'       => array( 'label' => 'Protección solar', 'terms' => array( 'sk-rutina-s10-protectores-solares-crema' ) ),
	),

	// Pregunta 3 (opcional y secundaria): presupuesto por producto, en pesos (COP).
	// Por defecto NO hay tope ("Sin tope"): el presupuesto nunca limita la compra si la clienta no lo elige.
	'topes'        => array( 50000, 80000, 120000, 200000 ),

	// Si la clienta eligió un tope, también mostramos, aparte y con suavidad ("Si puedes estirarte un poco"),
	// productos hasta este porcentaje por encima del tope. Pon 0 para desactivar esa sección.
	'holgura_pct'  => 30,

	// Máximo de productos dentro del tope (o sin tope) y máximo en la sección "estirarte un poco".
	'max_resultados' => 12,
	'max_holgura'    => 4,
);
