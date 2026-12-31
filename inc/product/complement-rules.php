<?php
/**
 * Reglas del bloque «Complétalo con» (ficha de producto y bolsa).
 *
 * ESTE ES EL ÚNICO ARCHIVO QUE HAY QUE EDITAR PARA CAMBIAR LAS RECOMENDACIONES.
 *
 * Cómo funciona:
 * - Cada regla dice: «a quien mira o lleva el producto A, ofrécele el producto B».
 * - Las reglas van en un sentido. Si quieres que B también sugiera A, escribe otra
 *   regla al revés.
 * - Los productos se escriben por SKU (recomendado, por ejemplo 'BSC-0123') o por ID
 *   numérico de WooCommerce.
 * - Nunca se muestra un producto agotado, oculto, ya presente en la bolsa o con
 *   opciones BSC (talla, color, tono).
 * - Producto variable de WooCommerce: escribe en «complemento» el SKU o ID de la
 *   variación exacta (por ejemplo el tono 02). El botón añade esa variación y no otra;
 *   si se agota, desaparece. El producto variable sin variación nunca se ofrece.
 * - Se muestran entre «minimo» y «maximo» sugerencias (en la bolsa, como mucho 2,
 *   para no alejar el botón de pago). Si hay menos que el mínimo, el bloque no aparece.
 * - La clienta añade con «Añadir» y puede retirar con «Quitar»; nada se añade solo.
 * - Si la bolsa está por debajo del envío gratis, las sugerencias que ayudan a
 *   llegar a él pasan primero. Nunca se bloquea ni se limita la compra.
 * - El bloque solo se ve con el interruptor «Complétalo con» activo en
 *   BSC Admin → Configuración → Ficha de producto.
 *
 * Después de editar, guarda el archivo. No hay que tocar nada más.
 *
 * @package BSC2
 */

defined( 'ABSPATH' ) || exit;

return array(
	// Cuántas sugerencias se muestran como mínimo y como máximo (máximo permitido: 4).
	'minimo'  => 2,
	'maximo'  => 4,

	// Lista de reglas. Quita las barras // de un ejemplo y cambia los SKU por los reales.
	'reglas'  => array(
		// array(
		//     'producto'    => 'SKU-DEL-PRODUCTO-QUE-MIRA-LA-CLIENTA',
		//     'complemento' => 'SKU-DEL-PRODUCTO-QUE-SE-SUGIERE',
		//     'motivo'      => 'Se usa después del limpiador', // frase corta que ve la clienta
		// ),
	),
);
