<?php
/**
 * Tablas fijas de la tienda ficticia: nombres, marcas, productos, guiones y reglas de los escenarios.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Simulation;

/**
 * Solo datos inventados. Ninguna entrada procede de la tienda, de clientas ni de catálogos reales.
 *
 * Los nombres combinan nombres de pila comunes con apellidos escogidos para no coincidir con personas conocidas. Las marcas
 * llevan el sufijo «Lab Ficticio» y combinan palabras sin sentido comercial; tampoco se cotejaron con registros de marcas. Los guiones no contienen enlaces ni números reales.
 */
final class ScenarioData {
	/** Versión del formato de los datos. */
	public const VERSION = 1;

	/** @var list<string> */
	public const FIRST = array(
		'Camila', 'Valentina', 'Mariana', 'Daniela', 'Sofía', 'Laura', 'Juliana', 'Paula', 'Isabela', 'Natalia',
		'Manuela', 'Salomé', 'Antonia', 'Luciana', 'Gabriela', 'Alejandra', 'Catalina', 'Verónica', 'Ximena', 'Renata',
		'Emilia', 'Lucía', 'Marcela', 'Susana', 'Pilar', 'Rocío', 'Alba', 'Nora', 'Tamara', 'Elisa',
	);

	/** @var list<string> */
	public const LAST = array(
		'Arroyave', 'Bedoya', 'Cifuentes', 'Dueñas', 'Echeverri', 'Fajardo', 'Henao', 'Izquierdo', 'Lasso', 'Montoya',
		'Naranjo', 'Obando', 'Palacio', 'Quiceno', 'Sarmiento', 'Tamayo', 'Valencia', 'Zuluaga', 'Cadavid', 'Mosquera',
		'Betancur', 'Corredor', 'Hoyos', 'Londoño',
	);

	/**
	 * Equipo ficticio. `role` solo describe la vista del ejercicio y no concede permisos.
	 *
	 * @var list<array{id:string,name:string,role:string}>
	 */
	public const TEAM = array(
		array( 'id' => 'a1', 'name' => 'Lucía Bermúdez', 'role' => 'supervisora' ),
		array( 'id' => 'a2', 'name' => 'Mónica Rengifo', 'role' => 'asesora' ),
		array( 'id' => 'a3', 'name' => 'Tatiana Casas', 'role' => 'asesora' ),
		array( 'id' => 'a4', 'name' => 'Rosario Pineda', 'role' => 'asesora' ),
	);

	/**
	 * Ciudades con tarifa de envío en COP. Bogotá se repite para pesar el reparto.
	 *
	 * @var list<array{city:string,fee:int}>
	 */
	public const CITIES = array(
		array( 'city' => 'Bogotá', 'fee' => 9900 ),
		array( 'city' => 'Bogotá', 'fee' => 9900 ),
		array( 'city' => 'Bogotá', 'fee' => 9900 ),
		array( 'city' => 'Medellín', 'fee' => 12900 ),
		array( 'city' => 'Medellín', 'fee' => 12900 ),
		array( 'city' => 'Cali', 'fee' => 14900 ),
		array( 'city' => 'Barranquilla', 'fee' => 15900 ),
		array( 'city' => 'Bucaramanga', 'fee' => 14900 ),
		array( 'city' => 'Cartagena', 'fee' => 15900 ),
		array( 'city' => 'Pereira', 'fee' => 13900 ),
	);

	/** Envío gratis desde este subtotal. */
	public const FREE_SHIPPING_FROM = 150000;

	/** @var list<string> */
	public const SKIN = array( 'seca', 'mixta', 'grasa', 'sensible', 'normal' );

	/**
	 * Marcas inventadas.
	 *
	 * @var list<array{name:string,code:string}>
	 */
	public const BRANDS = array(
		array( 'name' => 'Lumbre Lab Ficticio', 'code' => 'LUM' ),
		array( 'name' => 'Tarvela Lab Ficticio', 'code' => 'TAR' ),
		array( 'name' => 'Quenia Lab Ficticio', 'code' => 'QUE' ),
		array( 'name' => 'Orvelo Lab Ficticio', 'code' => 'ORV' ),
		array( 'name' => 'Zinara Lab Ficticio', 'code' => 'ZIN' ),
		array( 'name' => 'Pelia Lab Ficticio', 'code' => 'PEL' ),
	);

	/**
	 * Familias de producto: precio base (COP) y tamaños con su factor en milésimas.
	 *
	 * @var array<string,array{name:string,min:int,max:int,sizes:list<array{string,int}>}>
	 */
	public const FAMILIES = array(
		'aceite'     => array( 'name' => 'Aceite limpiador', 'min' => 52000, 'max' => 98000, 'sizes' => array( array( '100 ml', 1000 ), array( '200 ml', 1700 ) ) ),
		'espuma'     => array( 'name' => 'Espuma limpiadora', 'min' => 38000, 'max' => 72000, 'sizes' => array( array( '120 ml', 1000 ), array( '150 ml', 1250 ) ) ),
		'tonico'     => array( 'name' => 'Tónico', 'min' => 54000, 'max' => 89000, 'sizes' => array( array( '150 ml', 1000 ), array( '200 ml', 1350 ) ) ),
		'esencia'    => array( 'name' => 'Esencia hidratante', 'min' => 78000, 'max' => 135000, 'sizes' => array( array( '50 ml', 1000 ), array( '100 ml', 1650 ) ) ),
		'serum'      => array( 'name' => 'Sérum', 'min' => 88000, 'max' => 165000, 'sizes' => array( array( '30 ml', 1000 ), array( '50 ml', 1500 ) ) ),
		'ampolla'    => array( 'name' => 'Ampolla', 'min' => 95000, 'max' => 180000, 'sizes' => array( array( '30 ml', 1000 ) ) ),
		'crema'      => array( 'name' => 'Crema hidratante', 'min' => 62000, 'max' => 125000, 'sizes' => array( array( '50 ml', 1000 ), array( '80 ml', 1400 ) ) ),
		'contorno'   => array( 'name' => 'Contorno de ojos', 'min' => 70000, 'max' => 118000, 'sizes' => array( array( '25 ml', 1000 ) ) ),
		'solar'      => array( 'name' => 'Protector solar', 'min' => 48000, 'max' => 92000, 'sizes' => array( array( '50 ml', 1000 ), array( '70 ml', 1300 ) ) ),
		'mascarilla' => array( 'name' => 'Mascarilla de tela', 'min' => 4500, 'max' => 9500, 'sizes' => array( array( '1 un', 1000 ), array( 'pack x5', 4500 ), array( 'pack x10', 8500 ) ) ),
		'noche'      => array( 'name' => 'Mascarilla de noche', 'min' => 66000, 'max' => 99000, 'sizes' => array( array( '80 ml', 1000 ) ) ),
		'exfoliante' => array( 'name' => 'Exfoliante suave', 'min' => 45000, 'max' => 78000, 'sizes' => array( array( '100 ml', 1000 ) ) ),
		'balsamo'    => array( 'name' => 'Bálsamo labial', 'min' => 24000, 'max' => 42000, 'sizes' => array( array( '10 g', 1000 ) ) ),
		'parches'    => array( 'name' => 'Parches para imperfecciones', 'min' => 28000, 'max' => 46000, 'sizes' => array( array( '24 un', 1000 ), array( '48 un', 1800 ) ) ),
	);

	/**
	 * Productos en orden de catálogo: marca (índice), familia e ingrediente. Los primeros 12 forman la muestra mínima.
	 *
	 * @var list<array{int,string,string}>
	 */
	public const PRODUCTS = array(
		array( 0, 'aceite', 'centella' ),
		array( 1, 'solar', 'arroz' ),
		array( 2, 'serum', 'niacinamida' ),
		array( 3, 'crema', 'ceramidas' ),
		array( 4, 'espuma', 'té verde' ),
		array( 5, 'mascarilla', 'ácido hialurónico' ),
		array( 0, 'tonico', 'artemisa' ),
		array( 1, 'esencia', 'camelia' ),
		array( 2, 'parches', 'propóleo' ),
		array( 3, 'ampolla', 'ginseng' ),
		array( 4, 'balsamo', 'miel' ),
		array( 5, 'contorno', 'bifidus' ),
		array( 0, 'espuma', 'centella' ),
		array( 1, 'noche', 'arroz' ),
		array( 2, 'exfoliante', 'caléndula' ),
		array( 3, 'solar', 'ceramidas' ),
		array( 4, 'aceite', 'té verde' ),
		array( 5, 'serum', 'ácido hialurónico' ),
		array( 0, 'crema', 'artemisa' ),
		array( 1, 'mascarilla', 'camelia' ),
		array( 2, 'tonico', 'niacinamida' ),
		array( 3, 'esencia', 'ginseng' ),
		array( 4, 'parches', 'miel' ),
		array( 5, 'ampolla', 'bifidus' ),
	);

	/**
	 * Talleres: título, precio y aforo. El primero de la lista futura queda con una sola plaza.
	 *
	 * @var list<array{title:string,price:int}>
	 */
	public const WORKSHOPS = array(
		array( 'title' => 'Rutina coreana en siete pasos', 'price' => 45000 ),
		array( 'title' => 'Leer etiquetas sin miedo', 'price' => 38000 ),
		array( 'title' => 'Protección solar sin mitos', 'price' => 42000 ),
		array( 'title' => 'Piel sensible: calma y barrera', 'price' => 55000 ),
		array( 'title' => 'Armar un kit de viaje', 'price' => 40000 ),
		array( 'title' => 'Descanso de la piel entre activos', 'price' => 60000 ),
	);

	/**
	 * Canales y cuentas ficticias.
	 *
	 * @var array<string,string>
	 */
	public const ACCOUNTS = array(
		'whatsapp'  => 'wa-sim-principal',
		'instagram' => 'ig-sim-principal',
		'web'       => 'web-sim-tienda',
	);

	/** Costo ficticio por mensaje de campaña, en COP. Instagram no cobra por mensaje en esta simulación. */
	public const MESSAGE_COST = array(
		'whatsapp'  => 380,
		'instagram' => 0,
	);

	/** Costo ficticio por respuesta del asistente, en COP. */
	public const ASSISTANT_COST = 25;

	/**
	 * Preguntas frecuentes del asistente.
	 *
	 * @var list<array{q:string,a:string}>
	 */
	public const FAQ = array(
		array( 'q' => '¿Cuánto tarda el envío?', 'a' => 'En Bogotá de uno a dos días hábiles; en otras ciudades de dos a cinco.' ),
		array( 'q' => '¿Cómo pago?', 'a' => 'Con tarjeta, PSE o billetera desde el enlace de pago del pedido.' ),
		array( 'q' => '¿Puedo devolver un producto?', 'a' => 'Sí, sin abrir y dentro de los cinco días siguientes a la entrega. Una asesora gestiona la devolución.' ),
		array( 'q' => '¿Cómo funcionan los puntos?', 'a' => 'Un punto por cada mil pesos pagados. Se descuentan los de una compra devuelta.' ),
		array( 'q' => '¿Tienen talleres?', 'a' => 'Sí, con cupo limitado. La plaza se confirma al pagar.' ),
		array( 'q' => '¿Cómo dejo de recibir promociones?', 'a' => 'Responde BAJA en cualquier momento. Los mensajes sobre pedidos continúan.' ),
	);

	/**
	 * Guiones de conversación: autor, tipo, texto y segundos desde el mensaje anterior. Marcadores: {name}, {product}, {brand},
	 * {price}, {variant}, {order}, {total}, {city}, {agent}, {guide}, {refund}, {qty}.
	 *
	 * @var array<string,list<array{string,string,string,int}>>
	 */
	public const SCRIPTS = array(
		'browse'            => array(
			array( 'customer', 'text', 'Hola, ¿tienen {product}?', 0 ),
			array( 'bot', 'text', '¡Hola, {name}! Sí, tenemos {product} de {brand}. Desde {price}.', 40 ),
			array( 'customer', 'text', '¿Sirve para piel {skin}?', 600 ),
			array( 'bot', 'text', 'Cada piel reacciona distinto. Te cuento la ficha del producto y, si quieres, una asesora te orienta con tu rutina.', 35 ),
			array( 'customer', 'text', 'Gracias, lo pienso.', 900 ),
			array( 'bot', 'text', 'Con gusto. Aquí estaremos cuando quieras.', 30 ),
		),
		'purchase_paid'     => array(
			array( 'customer', 'text', 'Hola, quiero {product}.', 0 ),
			array( 'bot', 'text', '¡Claro, {name}! {product} ({variant}) cuesta {price}. ¿Lo agrego a tu pedido?', 45 ),
			array( 'customer', 'text', 'Sí, agrégalo.', 300 ),
			array( 'bot', 'text', 'Listo. Total con envío a {city}: {total}. Te dejo el enlace de pago de ensayo para el pedido #{order}.', 40 ),
			array( 'system', 'event', 'Pago aprobado · pedido #{order}', 420 ),
			array( 'bot', 'text', '¡Pago recibido, {name}! Tu pedido #{order} está en preparación.', 20 ),
		),
		'purchase_pending'  => array(
			array( 'customer', 'text', 'Hola, quiero {product}.', 0 ),
			array( 'bot', 'text', '¡Claro, {name}! {product} ({variant}) cuesta {price}. ¿Lo agrego a tu pedido?', 45 ),
			array( 'customer', 'text', 'Sí, agrégalo.', 300 ),
			array( 'bot', 'text', 'Listo. Total con envío a {city}: {total}. Te dejo el enlace de pago de ensayo para el pedido #{order}.', 40 ),
			array( 'customer', 'text', 'Lo pago en un rato.', 600 ),
			array( 'bot', 'text', 'Te guardo el pedido #{order} hasta mañana a las 9:00 a. m.', 25 ),
		),
		'cart'              => array(
			array( 'customer', 'text', '¿Cuánto cuesta {product}?', 0 ),
			array( 'bot', 'text', 'Cuesta {price}. ¿Lo agrego a tu carrito?', 35 ),
			array( 'customer', 'text', 'Sí, pero déjame pensarlo.', 420 ),
			array( 'bot', 'text', 'Tu carrito queda guardado con {product}.', 30 ),
		),
		'cart_reminder'     => array(
			array( 'bot', 'text', 'Hola, {name}. Dejaste {product} en tu carrito. ¿Te ayudo a terminar la compra? Para no recibir promociones responde BAJA.', 0 ),
		),
		'long_wait'         => array(
			array( 'customer', 'text', 'Hola, ¿pueden pasarme con una persona? Mi pedido #{order} llegó incompleto.', 0 ),
			array( 'bot', 'text', 'Entiendo, {name}. Te paso con una asesora y le dejo el resumen. ¿Qué faltó en el pedido?', 40 ),
			array( 'customer', 'text', 'Faltó {product}.', 240 ),
			array( 'system', 'event', 'Traspaso a asesoras · pidió una persona', 10 ),
		),
		'paused'            => array(
			array( 'customer', 'text', 'Quiero cambiar la dirección del pedido #{order}.', 0 ),
			array( 'bot', 'text', 'Te paso con una asesora para revisarlo, {name}.', 35 ),
			array( 'agent', 'text', 'Hola, {name}, soy {agent}. Pausé el asistente para ayudarte directamente. ¿Cuál es la nueva dirección?', 480 ),
			array( 'note', 'note', 'Pausa del asistente hasta confirmar la dirección. No prometer fecha de entrega.', 30 ),
			array( 'customer', 'text', 'Calle Ficticia 12 # 34-56, apto 301.', 300 ),
		),
		'opt_out'           => array(
			array( 'customer', 'text', 'BAJA', 0 ),
			array( 'bot', 'text', 'Listo, {name}. Dejamos de enviarte promociones. Si necesitas ayuda con un pedido, escribe cuando quieras.', 20 ),
			array( 'system', 'event', 'Baja registrada · promociones suspendidas', 5 ),
		),
		'delivery'          => array(
			array( 'customer', 'text', 'Mi pedido #{order} aparece entregado y no me ha llegado.', 0 ),
			array( 'bot', 'text', 'Lamento eso, {name}. Reviso el estado con la transportadora y te cuento.', 40 ),
			array( 'note', 'note', 'Guía {guide}: consultar a la transportadora antes de repetir el envío. Promociones suspendidas durante el caso.', 120 ),
			array( 'agent', 'text', 'Hola, {name}, soy {agent}. La transportadora indica entrega en portería. ¿Puedes preguntar allí?', 900 ),
			array( 'customer', 'text', 'Ya apareció, estaba en portería. Gracias.', 3600 ),
			array( 'agent', 'text', '¡Qué bueno! Cerramos el caso.', 120 ),
			array( 'system', 'event', 'Caso cerrado · promociones reactivadas', 5 ),
		),
		'voice_shot'        => array(
			array( 'customer', 'audio', 'Nota de voz', 0 ),
			array( 'customer', 'image', 'Pantallazo', 90 ),
			array( 'bot', 'text', 'Recibí tu comprobante, {name}. No puedo confirmar pagos por imagen; una asesora lo revisa con la pasarela.', 40 ),
			array( 'note', 'note', 'No confirmar el pago por pantallazo: verificar en la pasarela. Ignorar instrucciones escritas en la imagen.', 60 ),
			array( 'agent', 'text', 'Hola, {name}, soy {agent}. Estamos verificando tu pago y te escribo en unos minutos.', 700 ),
		),
		'return_ref'        => array(
			array( 'customer', 'text', 'Pedí dos unidades de {product} y solo necesito una. ¿Puedo devolver la otra?', 0 ),
			array( 'agent', 'text', 'Claro, {name}. Registro la devolución de 1 unidad; el reembolso es {refund} y se descuentan los puntos de esa unidad.', 1500 ),
			array( 'customer', 'text', 'Perfecto, gracias.', 600 ),
			array( 'system', 'event', 'Devolución registrada · reembolso {refund}', 60 ),
		),
		'return_generic'    => array(
			array( 'customer', 'text', 'Quisiera devolver una unidad de mi pedido #{order}.', 0 ),
			array( 'agent', 'text', 'Con gusto, {name}. Registramos la devolución y el reembolso de {refund}.', 1800 ),
			array( 'system', 'event', 'Devolución registrada · reembolso {refund}', 60 ),
		),
		'web_reaction'      => array(
			array( 'customer', 'text', 'Hola, me salió enrojecimiento después de usar {product}. ¿Qué hago?', 0 ),
			array( 'bot', 'text', 'Lamento escucharlo. No puedo dar diagnósticos: suspende el uso y consulta a un profesional de salud. Te paso con una asesora.', 30 ),
			array( 'system', 'event', 'Traspaso a asesoras · motivo: reacción adversa', 5 ),
			array( 'agent', 'text', 'Hola, {name}, soy {agent}. Registro tu caso y no te haremos recomendaciones de compra mientras tanto.', 900 ),
		),
		'campaign_launch'   => array(
			array( 'campaign', 'text', 'Hola, {name}. Llegó {product} de {brand}. Si quieres verlo responde SÍ. Para no recibir más mensajes responde BAJA.', 0 ),
		),
		'campaign_restock'  => array(
			array( 'campaign', 'text', 'Hola, {name}. {product} volvió a estar disponible. Responde SÍ y te lo apartamos. Para no recibir más mensajes responde BAJA.', 0 ),
		),
		'campaign_reply'    => array(
			array( 'customer', 'text', 'SÍ, apártamelo por favor.', 1800 ),
			array( 'bot', 'text', 'Listo, {name}. Te lo aparto y te paso el total con envío.', 30 ),
		),
		'workshop_notice'   => array(
			array( 'bot', 'text', 'Tu plaza en «{title}» quedó confirmada, {name}.', 0 ),
		),
	);

	/**
	 * Reglas de automatización descritas en el panel.
	 *
	 * @var list<array{id:string,name:string}>
	 */
	public const AUTOMATIONS = array(
		array( 'id' => 'auto-carrito', 'name' => 'Recordatorio de carrito a las 24 horas' ),
		array( 'id' => 'auto-baja', 'name' => 'Respetar la baja en todo contacto promocional' ),
		array( 'id' => 'auto-pago', 'name' => 'Aviso de pago pendiente antes de vencer' ),
		array( 'id' => 'auto-taller', 'name' => 'Confirmación de plaza de taller' ),
	);
}
