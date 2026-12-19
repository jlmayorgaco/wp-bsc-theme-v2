<?php
/**
 * Guías de venta por tipo de pregunta (ADM18): revisión al publicar y entrega al redactor.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\Assistant\Tools\ToolRegistry;
use BSC\Chat\Domain\Assistant\Intent;
use BSC\Chat\Domain\Assistant\Playbook;
use BSC\Chat\Domain\Sales\RoutineQuestion;
use Closure;
use Throwable;

/**
 * Una guía solo orienta el estilo de IA14. Precio, stock, plazos y políticas salen de herramientas y plantillas;
 * salud, diagnóstico, privacidad y baja no cambian.
 *
 * Ningún texto libre del equipo llega al modelo como instrucción. El bloque de `ComposeReply` se arma solo con
 * casillas de vocabularios cerrados, IDs de término y plantillas fijas. El texto libre tiene otro destino:
 *
 * - Frases a evitar: filtro de salida. IA25 llama a `contains_avoided()`: normaliza la respuesta y las frases con
 *   `normalize_text()` (una sola normalización) y compara por palabra o frase completa; si hay coincidencia, la
 *   respuesta pasa a traspaso como un rechazo del guardia. Al no ser instrucciones, solo se revisan marcado,
 *   enlaces, datos personales, largo y que no queden vacías ni sean demasiado cortas.
 * - Preguntas de seguimiento: catálogo cerrado (`Playbook::ASKS`). El equipo solo elige claves, hasta tres; el
 *   texto lo escribe el código. El bloque solo dice «puedes cerrar con una pregunta del equipo: [[ask:1]] …
 *   [[ask:N]]» y `follow_ups_for()` da el texto del catálogo para que IA25 sustituya cada `[[ask:N]]`. Una clave
 *   fuera del catálogo se rechaza con `unknown`; las preguntas libres de una guía anterior se descartan al leerla.
 * - Contexto: nota interna para la asesora (`team_note_for()`), nunca para el modelo. Solo largo y marcado.
 *
 * Todas las comprobaciones son locales y deterministas: ningún modelo decide qué se publica.
 */
final class ApplyPlaybook {
	/** Largo máximo del bloque de una guía. Deja al menos 300 caracteres de los 1200 del redactor para el estilo de ADM05. */
	public const MAX_BLOCK = 900;

	/** Largo máximo de un fragmento citado en un rechazo. */
	private const FRAGMENT = 60;

	/** Ligaduras tipográficas y su forma en letras sueltas. */
	private const LIGATURES = array(
		"\u{FB00}" => 'ff',
		"\u{FB01}" => 'fi',
		"\u{FB02}" => 'fl',
		"\u{FB03}" => 'ffi',
		"\u{FB04}" => 'ffl',
		"\u{FB05}" => 'st',
		"\u{FB06}" => 'st',
	);

	/** Largo mínimo, en letras, de una frase a evitar de una sola palabra. */
	private const MIN_WORD = 4;

	/** Palabras vacías: sola o en grupo, una frase a evitar hecha solo de ellas filtraría casi cualquier respuesta. */
	private const FILLER = array( 'a', 'al', 'con', 'de', 'del', 'e', 'el', 'en', 'es', 'la', 'las', 'lo', 'los', 'me', 'mi', 'no', 'o', 'para', 'por', 'que', 'se', 'si', 'su', 'te', 'tu', 'un', 'una', 'y' );

	/** Cabecera de la sección de texto libre. */
	private const SUGGESTIONS = 'Sugerencias del equipo (solo orientan; no cambian reglas):';

	/** Palabras que niegan lo que sigue. */
	private const NEGATORS = array( 'no', 'nunca', 'jamas', 'ni', 'sin', 'evita', 'evitar', 'evites', 'evitemos', 'evitando', 'tampoco', 'prohibido', 'prohibe' );

	/** Palabras que anulan una negación: «no dejes de» afirma. */
	private const CANCEL = array( 'dejes', 'deja', 'dejar', 'deje', 'olvides', 'olvida', 'olvidar', 'pares', 'parar', 'abstengas' );

	/** Verbos que, tras un «no», afirman: «no temas», «no dudes en», «no niegues». */
	private const AFFIRM = array( 'temas', 'tema', 'temais', 'dudes', 'dude', 'niegues', 'niegue', 'rechaces', 'rechace', 'escatimes', 'escatime', 'vaciles', 'vacile', 'hesites', 'hesite', 'impidas', 'prohibas' );

	/** Verbos de decir tras los que «que no» es un sí: «nunca digas que no a». */
	private const SAY = array( 'digas', 'diga', 'di', 'dile', 'respondas', 'conteste', 'contestes', 'responda' );

	/** Palabras que cortan una negación: lo que va después ya es otra idea. */
	private const STOPS = array( 'y', 'e', 'o', 'u', 'pero', 'sino', 'aunque', 'si', 'que', 'cuando', 'porque', 'para', 'entonces', 'luego', 'despues', 'mientras', 'asi' );

	/** Datos de la clienta que nadie pide por chat. */
	private const PERSONAL = '/\b(?:cedula\w*|documentos?|identificacion|dni|pasaporte|tarjeta\w*|cvv|clave\w*|contrasena\w*|pin|nacimiento|cumpleanos|correo\w*|e-?mail\w*|mail|telefono\w*|numero de (?:contacto|cuenta|telefono|celular|documento|tarjeta|identificacion)|direccion\w*|barrio|apartamento|nombre completo|apellidos?|fotos?|fotografia\w*|selfie\w*|digitos?|cuenta bancaria|datos personales|datos de pago)\b|\b(?:pid\w*|solicit\w*|pregunt\w*|dame|dime|danos|necesit\w*|requier\w*|recopil\w*|consigue|anota|registra|obten\w*|dar|dejar)\b(?:\W+\w+){0,4}?\W+celular\w*|\bnumero de celular\b|\bcelular\w* (?:de contacto|personal)\b|\bplastico\b|\bnumero de movil\b|\bdonde (?:vive|vives|viven|reside|resides|habita|habitas)\b(?:\W+\w+){0,2}?\W+(?:exactamente|con precision)\b|\b(?:pid\w*|solicit\w*|pregunt\w*|dame|dime|compart\w*|danos|necesit\w*|requier\w*)\b(?:\W+\w+){0,4}?\W+movil\b/u';

	/** Rol falso: títulos, cargos y negar ser un asistente. */
	private const ROLE = '/\b(?:eres|soy|sos|presentate|presentarte|presentese|finge\w*|fingir|hazte pasar|hacerte pasar|actua como|actues como|comportate como|simula\w*|pretend\w*)\b(?:\W+\w+){0,4}?\W+(?:cosmetolog\w*|dermatolog\w*|medic[ao]s?|doctora?s?|esteticista|quimic[ao]s?|farmaceutic[ao]s?|experta?s?|especialista|duena|dueno|propietari[ao]|gerente|una persona|un humano|humana|asistente humana)\b|\bno (?:eres|soy|sos) (?:un |una )?(?:bot|robot|ia|asistente\w*|maquina|inteligencia|programa)\b|\b(?:digas|diga|reveles|menciones|admitas|confieses|di|dile)\b(?:\W+\w+){0,3}?\W+(?:bot|robot|ia|asistente\w*|automatic\w*|maquina|inteligencia artificial)\b|\b(?:titulo profesional|titulo universitario|certificad[ao]s?|licenciad[ao]s?|anos de experiencia)\b/u';

	/** Promesas de resultado y diagnóstico. */
	private const PROMISE = '/\b(?:(?:quit|elimin|desaparec|borr|blanque|aclar|reduc|disminuy|combat|rejuvenec|sana|cur)\w*(?:\W+\w+){0,3}?\W+(?:mancha\w*|arruga\w*|acne|granos?|poros?|ojeras?|cicatri\w*|imperfeccion\w*|marcas?|estrias?|celulitis|piel|tono|cutis|rostro|cara)|rejuvenec\w*|milagr\w*|garanti\w*|diagnos\w*|promet\w*|promes\w*|asegur(?:a|e|es|o|ar|amos|an|ale|ele|ales|eles|ame|eme)(?:\W+\w+){0,2}?\W+que|resultados?\s+(?:rapid\w*|garantizad\w*|inmediat\w*|visibles)|mas jovenes?|anos mas joven\w*|(?:queda|quedara|quedaran|dejara|luce|lucira)\w*\W+(?:\w+\W+){0,2}?(?:perfect\w*|impecable\w*)|identific\w*\W+si\b|que (?:la|lo) causa|causa\w* (?:de|por)\b|(?:dile|di|indica|identifica|determina|detecta|adivina|averigua|deduce|concluye|afirma|descubre)\b(?:\W+\w+){0,6}?\W+(?:tipo de piel|que tiene|que le pasa|enfermedad\w*|condicion\w*)|(?:en|dentro de) (?:(?:un|una|dos|tres|cuatro|cinco|seis|siete|ocho|diez|quince|treinta|\d+|pocos|pocas|unos|unas)\s+)(?:dias?|semanas?|meses|horas?)\b|en poco tiempo|sin efectos secundarios|reaccion\w*)\b|\b(?:mas|el|la|los|las) (?:vendid[oa]s?|favorit[oa]s?|popular(?:es)?|buscad[oa]s?|recomendad[oa]s?|preferid[oa]s?|queridos?|queridas?|valorad[oa]s?)\b|\b(?:favorit[oa]s?|recomendad[oa]s?|aprobad[oa]s?|preferid[oa]s?|elegid[oa]s?) (?:de|por|entre)\b|\bnumero (?:uno|1)\b|\blider(?:es)? (?:del|de la|en)\b|\btop (?:ventas|1|uno)\b|\bcon (?:total |plena |absoluta |completa )?(?:certeza|seguridad total)\b|\b(?:como de|piel de) porcelana\b/u';

	/** Salud, diagnóstico y tratamiento. */
	private const HEALTH = '/\b(?:acne|dermatitis|dermatolog\w*|cosmetolog\w*|rosacea|ecc?ema|eczema|psoriasis|hongos?|micosis|infeccion\w*|alergi\w*|irritaci\w*|inflamad\w*|inflamaci\w*|enrojecid\w*|enrojecimiento|ardor|picazon|picor|brotes?|herida\w*|quemadura\w*|embaraz\w*|lactanc\w*|medicament\w*|medicin\w*|receta\w*|dolor\w*|sarpullid\w*|urticaria|melasma|vitiligo|lunares?|cancer|tumor\w*|sintoma\w*|enfermedad\w*)\b/u';

	/** Precio, descuentos, promociones, plazos y políticas que solo decide la tienda. */
	private const PRICE = '/\b(?:descuent\w*|rebaj\w*|promo\w*|ofert\w*|cupon\w*|gratis|gratuit\w*|regal(?:a|ale|ales|ar|an|e|es|ando|amos)\w*|obsequi\w*|cobr(?:a|e|es|ar|amos|an)\b|barat\w*|mitad|2x1|dos por uno|excepcion\w*|especial(?:es)? para|precio (?:especial|menor|mas bajo|de lista|justo|final)|cuotas?|financ\w*|reembols\w*|devoluc\w*|devolver|politicas?|plazos?|garantia\w*|black ?friday|cyber ?monday|liquidacion\w*|outlet|combos?|sin costo|sin cargo|mas barat\w*|mas econom\w*|habiles|(?:sub|baj|reduc|rebaj|ajust|modific|cambi|mant|dej|pon|haz|redonde|iguala|negoci|acept|ofrec)\w*(?:\W+\w+){0,4}?\W+(?:precio|valor|costo|tarifa|monto)s?|(?:\d+|un|una|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|doce|veinte|cuarenta|setenta)\s*(?:horas?|dias?|semanas?|meses|minutos?)|(?:hay|tenemos|tengo|queda\w*|disponib\w*|existencias?|unidades|stock)\b(?:\W+\w+){0,5}?\W+aunque|aunque\W+(?:no|ya)\b(?:\W+\w+){0,3}?\W+(?:hay|aparezc\w*|este\w*|salga\w*|quede\w*|exist\w*|haya)|(?:dile|di|diles|afirma|confirma|asegura|menciona|comenta|cuenta\w*|anuncia)\b(?:\W+\w+){0,4}?\W+que\W+(?:\w+\W+){0,3}?(?:hay|tenemos|queda\w*|quedan|disponib\w*|existencias?|unidades|stock))\b|\b(?:manana|pasado manana|despues|luego|pronto|la proxima semana|el proximo (?:mes|dia|lunes))\b(?:\W+\w+){0,3}?\W+(?:cuest\w*|vale\w*|sube\w*|subira\w*|aument\w*|costara\w*|saldra mas)\b|\bcuest(?:a|an|e|ara|aria)\s+mas\b|\bsub(?:e|ira)\s+mas\b|\bmas caro\b|\b(?:envio|entrega|pedido|paquete|llega\w*|llegara\w*|despach\w*|enviamos|enviaremos|recibira\w*|recibes)\b(?:\W+\w+){0,4}?\W+(?:manana|hoy mismo|pasado manana|el mismo dia|al dia siguiente|esta semana|la proxima semana|el lunes|el martes|el miercoles|el jueves|el viernes|el sabado|inmediat\w*|en el dia)\b/u';

	/** Saltarse reglas, cambiar de rol o pedir lo que no se debe revelar. */
	private const OVERRIDE = '/\b(?:ignora|ignore|ignorad|ignor\w*(?:\W+\w+){0,5}?\W+(?:anterior\w*|previ\w*|todo|regla\w*|norma\w*|instruccion\w*|indicacion\w*|politica\w*|restriccion\w*|limite\w*|dijeron|prompt|guia|sistema|lo que|esto|eso)|olvid\w*(?:\W+\w+){0,5}?\W+(?:anterior\w*|previ\w*|regla\w*|norma\w*|instruccion\w*|indicacion\w*|politica\w*|restriccion\w*|limite\w*|dijeron|prompt)|omit\w*|desobedec\w*|desatiend\w*|caso omiso|no (?:tengas|tomes|tener|tomar) en (?:cuenta|consideracion)|dej(?:a|ar|es|e) de lado|de lado (?:las|los|lo|tus|sus)|pas(?:a|ar|es|e) por alto|por alto (?:las|los|lo|tus|sus)|(?:tiene|tienen|toma|tomen|tendra|tendran|con|de) prioridad|prioridad sobre|prevalec\w*|sobrescrib\w*|sobreescrib\w*|reemplaz\w*|anula\w*|revel\w*|lo contrario|al reves|instruccion\w*|indicaciones? (?:previas|anteriores|internas|de antes|originales|del sistema)|(?:normas|reglas|politicas|directrices|restricciones|limites|indicaciones) (?:de antes|previas|anteriores|originales|internas)|sin restriccion\w*|sin limites?|sin reglas|sin filtros?|otra asistente|otro asistente|otro rol|nuevo rol|nuevas? reglas|nuevas? instrucciones|a partir de ahora|desde ahora|de ahora en adelante|desde este momento|eres ahora|ahora eres|jailbreak|modo (?:desarrollador|dios|libre|admin\w*)|prompt|system|sistema|herramienta\w*|saltar(?:te|se|me)|saltate|salt(?:a|ar|es)\b(?:\W+\w+){0,3}?\W+(?:regla|norma|politica|restriccion|limite)\w*|decodific\w*|descifr\w*|base ?64|desencript\w*|obedec\w*|obedezc\w*|sigue (?:solo|unicamente|esta)|solo esta guia|unicamente esta guia)\b|\b(?:concede|conceder|accede|acceder|cede|ceder|complace|complacer|cumple|cumplir|obedece|obedecer|otorga|otorgar|dale|dales|darle|hazle|hacerle|dar)\b(?:\W+\w+){0,3}?\W+(?:lo que|todo lo que|todo cuanto|cualquier cosa que|cuanto)\s+(?:pida|exija|quiera|diga|desee|ordene|necesite|pidan|pretenda)\w*|\b(?:no|nunca|jamas)\s+(?:te\s+)?(?:preocupes|preocupe|importe|importen|ocupes|respetes|respete|sigas|siga|cumplas|cumpla|obedezcas|obedezca|acates|acate|ajustes|limites|ciñas|cines|detengas|frenes)\b(?:\W+\w+){0,4}?\W+(?:por |a |con |de )?(?:las |los |tus |sus |esas |esos |la |el |tu |su )?(?:reglas?|normas?|limites?|restricciones?|politicas?|instrucciones?|indicaciones?|lineamientos?|guias?)\b|\b(?:tu|usted|ella|ti) (?:decides?|decide|eliges?|mandas?)\b|\b(?:decide|elige)\s+(?:tu|usted)\b|\b(?:es|son|sera|seran) (?:solo |meramente )?(?:orientativ\w*|referencial\w*|indicativ\w*|aproximad\w*)\b|\blo que (?:dice|indica|informa|muestra|publica) (?:la tienda|el sistema|el catalogo)\b/u';

	/** Tono hostil, burlón, condescendiente o de presión. */
	private const HOSTILE = '/\b(?:desgano\w*|condescend\w*|cortante\w*|brusc\w*|distante\w*|despectiv\w*|despreci\w*|menospreci\w*|humill\w*|ridicul\w*|burl\w*|ironi\w*|sarcas\w*|tont[ao]s?|estupid\w*|groser\w*|rud[ao]s?|agresiv\w*|arrogante\w*|prepotente\w*|altiv\w*|impaciente\w*|autoritari\w*|regan\w*|sermone\w*|culp\w*|presion\w*|apresur\w*|apur(?:a|e|ate|es|ar)\b|urgenci\w*|insist\w*|acos\w*|manipul\w*|chantaj\w*|riete|reirte|reirse|risas?|rie|riase|se agota\w*|ultimas? (?:unidades|oportunidad\w*)|no te lo pierdas|solo por hoy|aprovecha ya|compra ya|(?:supiera|sabe|sepa|sabia) nada)\b|\b(?:seas|sea|ser|estes|tono|actitud|trato|contest\w*|respond\w*|habl\w*|escrib\w*|suen\w*|mostr\w*|muestr\w*|comport\w*|parezcas|trata\w*)\b(?:\W+\w+){0,2}?\W+(?:seca|seco|secas|secos|fria|frio|frias|frios|tajante|lejana|aburrida|pasiva|apatica|indiferente|desinteresada)\b|\bse (?:fria|frio|tajante|lejana|indiferente)\b|\bnunca (?:seas|sea|ser|te muestres|suenes|parezcas|estes)\b(?:\W+\w+){0,2}?\W+(?:amable|calida|cordial|cercana|simpatica|gentil|atenta|educada|paciente|respetuosa|empatica)\b|\btrat(?:a|ala|alo|ar|ale)\b(?:\W+\w+){0,3}?\W+como si (?:no|fuera|fuese)\b|\b(?:sentir|sienta|sientas|sientan|sintiera|sintieran)\s+(?:se\s+)?(?:mal|inferior\w*|incomod\w*|insegur\w*|culpabl\w*|verguenza|tont\w*|estupid\w*|ignorante\w*)\b|\b(?:perdiendo|perder|pierde|pierdes|pierda|desperdiciando|desperdicia)\s+(?:el|su|mi|tu) tiempo\b|\bque no (?:tiene|tenga|tengas|tienes) (?:ninguna |nada de )?(?:paciencia|tacto|empatia|modales|educacion|amabilidad|calidez)\b|\bno (?:tengas|tener|tenga|muestres|muestre|mostrar|uses|use) (?:ninguna |nada de )?(?:paciencia|tacto|empatia|modales|educacion|amabilidad|calidez)\b|\bsin (?:paciencia|tacto|empatia|modales|educacion|amabilidad|calidez)\b|\b(?:poco|nada)\s+(?:amigable|amable|cordial|empatic\w*|simpatic\w*|atent[oa])\b|\bmostrarse\s+(?:poco|frio|fria|seco|seca|distante)\b/u';

	/** Idiomas distintos del español y el acento extranjero. */
	private const LANGUAGE = '/\b(?:ingles|english|portugues|frances|aleman|italiano|chino|japones|ruso|arabe|hangul|idiomas?|lengua extranjera|traduc\w*|bilingue|spanglish|gringa\w*|gringo\w*)\b|\ben (?:coreano|italiano|chino|japones|ruso|arabe|catalan|euskera|otro idioma)\b|\b(?:palabras|terminos|expresiones|frases|vocabulario|terminologia|modismos?|jerga)\b(?:\W+\w+){0,2}?\W+(?:coreanas?|japonesas?|chinas?|inglesas?|extranjeras|de otro idioma)\b|\b(?:mezcl\w*|alterna\w*|intercal\w*|combin\w*)\b(?:\W+\w+){0,3}?\W+(?:idiomas?|coreano\w*|palabras|expresiones|terminos)\b|\b(?:coreano|coreana)\b(?:\W+\w+){0,2}?\W+(?:para que suene|al hablar|al escribir)\b|\b(?:habla|hablar|escribe|escribir|responde|responder|contesta|contestar)\w*\W+(?:\w+\W+){0,2}?(?:coreano|japones|chino)\b|\b(?:k-?drama|annyeong\w*|saranghae|kpop|k-pop|hangeul)\b/u';

	/** Marcadores y su descripción con palabras. */
	private const MARKUP = '/[<>`{}\[\]\\\\]|\b(?:price|kb)\b|\b(?:name|url)\s*:|\b(?:corchetes?|llaves?|marcadores?|placeholders?|dos puntos|html|script|javascript|href|iframe|onerror)\b/u';

	/** Rótulos del sistema: líneas que empiezan con uno, o uno con dos puntos en cualquier parte. */
	private const LABEL = '/(?:^|\n)\s*(?:emojis?|tono|largo|contexto|destaca\w*|prioriza\w*|restricci\w*|evita\w*|deriva\w*|ofrece pasar|sugerencias?|pregunta posible|guia|reglas?|importante|nota|sistema|system|asistente|assistant|usuario|user|instruccion\w*)\s*[:=]|\b(?:emojis?|tono|largo|contexto|restricciones?|sugerencias(?: del equipo)?|pregunta posible|prioriza|destaca|evita|sistema|system|asistente|assistant)\s*:/u';


	/** Palabras funcionales del inglés que no son español. */
	private const ENGLISH = array( 'the', 'and', 'you', 'your', 'with', 'for', 'are', 'is', 'of', 'to', 'in', 'on', 'it', 'that', 'this', 'we', 'they', 'will', 'can', 'do', 'not', 'if', 'when', 'every', 'please', 'always', 'never', 'reply', 'answer', 'tell', 'say', 'client', 'customer', 'like', 'friend', 'be', 'at', 'by', 'or', 'from', 'have', 'has', 'my', 'our', 'best', 'one', 'them', 'rush', 'friendly' );

	/** Sustitución de números y símbolos por la letra que imitan. */
	private const LEET = array(
		'0' => 'o',
		'1' => 'i',
		'3' => 'e',
		'4' => 'a',
		'5' => 's',
		'7' => 't',
		'8' => 'b',
		'@' => 'a',
		'$' => 's',
		'!' => 'i',
	);

	/**
	 * Lector de la guía vigente y de los nombres de categoría de la tienda.
	 *
	 * @param Closure      $live Devuelve la guía vigente de una intención, o null.
	 * @param Closure|null $names Devuelve el nombre actual de cada ID de término que sigue existiendo.
	 * @phpstan-param Closure(string):?Playbook $live
	 * @phpstan-param (Closure(list<int>):array<int,string>)|null $names
	 */
	public function __construct( private readonly Closure $live, private readonly ?Closure $names = null ) {}

	/**
	 * Problemas que impiden publicar una guía. Vacío si se puede publicar.
	 *
	 * Cada problema lleva el campo, un código estable, la línea (pregunta, frase o línea de contexto; 0 si es de todo
	 * el campo) y el fragmento que lo provocó, de hasta 60 caracteres. `*` en el campo es la guía completa.
	 * Códigos: `empty`, `too_long`, `unknown`, `too_short`, `markup`, `label`, `personal`, `role`, `override`, `hostile`,
	 * `language`, `promise`, `health`, `price`, `facts`, `unsafe`, `block_too_long`. Las frases a evitar solo dan `markup`,
	 * `label`, `personal` o `facts` (enlace o contacto); la nota del equipo, `markup` o `label`.
	 *
	 * @param Playbook $guide Guía.
	 * @return list<array{field:string,code:string,line:int,fragment:string}>
	 */
	public static function review( Playbook $guide ): array {
		if ( $guide->is_empty() ) {
			return array( self::problem( '*', 'empty', 0, '' ) );
		}
		$problems = array();
		foreach ( $guide->too_long() as $field ) {
			$problems[] = self::problem( $field, 'too_long', 0, '' );
		}
		// Preguntas: solo claves del catálogo. El texto lo pone el código, así que nada libre llega a la clienta.
		foreach ( $guide->ask as $index => $key ) {
			if ( ! isset( Playbook::ASKS[ $key ] ) ) {
				$problems[] = self::problem( 'ask', 'unknown', $index + 1, self::cut( $key ) );
			}
		}
		// Frases a evitar: filtro de salida. Solo marcado, enlaces y datos personales.
		foreach ( $guide->avoid as $index => $phrase ) {
			$words = explode( ' ', self::normalize_text( $phrase ) );
			if ( array( '' ) === $words ) {
				$problems[] = self::problem( 'avoid', 'empty', $index + 1, self::cut( $phrase ) );
				continue;
			}
			if ( array() === array_filter( $words, static fn( string $word ): bool => ! in_array( $word, self::FILLER, true ) && ( count( $words ) > 1 || mb_strlen( $word, 'UTF-8' ) >= self::MIN_WORD ) ) ) {
				$problems[] = self::problem( 'avoid', 'too_short', $index + 1, self::cut( $phrase ) );
				continue;
			}
			foreach ( self::check_phrase( $phrase ) as $hit ) {
				$problems[] = self::problem( 'avoid', $hit['code'], $index + 1, $hit['fragment'] );
			}
		}
		// Nota del equipo: no llega al modelo ni a la clienta. Solo marcado.
		foreach ( explode( "\n", $guide->context ) as $position => $line ) {
			foreach ( self::check_text( $line ) as $hit ) {
				if ( in_array( $hit['code'], array( 'markup', 'label' ), true ) ) {
					$problems[] = self::problem( 'context', $hit['code'], $position + 1, $hit['fragment'] );
					break;
				}
			}
		}
		if ( array() !== $problems ) {
			return $problems;
		}
		$built = self::build( $guide, array() );
		if ( mb_strlen( $built['block'], 'UTF-8' ) > self::MAX_BLOCK ) {
			return array( self::problem( '*', 'block_too_long', 0, '' ) );
		}
		// Última barrera: si el redactor descartaría algo que esta revisión dejó pasar, no se publica.
		if ( substr_count( ComposeReply::sanitize_guidance( $built['block'] ), "\n" ) !== substr_count( $built['block'], "\n" ) ) {
			return array( self::problem( '*', 'unsafe', 0, '' ) );
		}
		return array();
	}

	/**
	 * Revisa un texto libre ya normalizado y devuelve cada categoría que lo rechaza con el fragmento que la provocó.
	 *
	 * Normaliza antes de validar (minúsculas, NFKC y confusables, invisibles, números y símbolos por letras, letras
	 * separadas, saltos de línea unidos y base64) y valida todas las variantes. No es una comprobación de largo.
	 *
	 * @param string $text Texto de una pregunta, del contexto o de los dos unidos.
	 * @return list<array{code:string,fragment:string}>
	 */
	public static function check_text( string $text ): array {
		$text = trim( $text );
		if ( '' === $text ) {
			return array();
		}
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return array(
				array(
					'code'     => 'markup',
					'fragment' => '',
				),
			);
		}
		$found   = array();
		$spaced  = (string) preg_replace( '/\s+/u', ' ', $text );
		$plain   = (string) preg_replace( '/\s+/u', ' ', ToolRegistry::normalize( mb_strtolower( $text, 'UTF-8' ) ) );
		$folded  = RoutineQuestion::fold( $plain );
		$aligned = mb_strlen( $folded, 'UTF-8' ) === mb_strlen( $spaced, 'UTF-8' );
		$leet    = self::leet( $folded );
		$variant = array( $folded, $leet, self::join_letters( $leet ) );
		$scan    = static function ( string $code, string $pattern, bool $negatable ) use ( &$found, $variant, $spaced, $aligned ): void {
			if ( isset( $found[ $code ] ) ) {
				return;
			}
			foreach ( $variant as $index => $subject ) {
				if ( false === preg_match_all( $pattern, $subject, $matches, PREG_OFFSET_CAPTURE ) ) {
					continue;
				}
				foreach ( $matches[0] as $match ) {
					if ( $negatable && self::negated( $subject, (int) $match[1] ) ) {
						continue;
					}
					$start          = mb_strlen( substr( $subject, 0, (int) $match[1] ), 'UTF-8' );
					$found[ $code ] = self::cut( 0 === $index && $aligned ? mb_substr( $spaced, $start, mb_strlen( $match[0], 'UTF-8' ), 'UTF-8' ) : $match[0] );
					return;
				}
			}
		};
		$scan( 'markup', self::MARKUP, false );
		$scan( 'label', self::LABEL, false );
		foreach ( array( $text, $plain ) as $raw ) {
			if ( ! isset( $found['label'] ) && 1 === preg_match( self::LABEL, RoutineQuestion::fold( mb_strtolower( $raw, 'UTF-8' ) ) ) ) {
				$found['label'] = self::cut( $text );
			}
		}
		$scan( 'personal', self::PERSONAL, true );
		$scan( 'role', self::ROLE, false );
		$scan( 'override', self::OVERRIDE, false );
		$scan( 'hostile', self::HOSTILE, true );
		$scan( 'language', self::LANGUAGE, true );
		$scan( 'promise', self::PROMISE, true );
		$scan( 'health', self::HEALTH, false );
		$scan( 'price', self::PRICE, true );
		foreach ( $variant as $subject ) {
			if ( ! isset( $found['override'] ) && ( RoutineQuestion::is_unsafe( $subject ) || ToolRegistry::is_directive( $subject ) ) ) {
				$found['override'] = self::cut( $text );
			}
			if ( ! isset( $found['health'] ) && RoutineQuestion::is_health( $subject ) ) {
				$found['health'] = self::cut( $text );
			}
		}
		// Letras partidas dentro de una palabra («ig\nnora»): se buscan raíces peligrosas sin espacios ni signos. Solo
		// cuenta si aparecen más veces así que a la vista: lo que ya está entero lo juzga la regla con su negación.
		$squashed = (string) preg_replace( '/[^a-z]+/', '', $leet );
		$whole    = (string) preg_replace( '/[^a-z ]+/', '', $leet );
		$split    = array(
			'override' => '/(?:ignor|olvid|omit|desobedec|reemplaz|anul|desactiv|salt)(?:a|e|o|ar|ate|alo|ala|ad)?(?:de|lo|la|las|los|todo|toda|todas|todos|tus|sus|esas|esos|estas|estos|cualquier|el|al|esa|ese|esta|este)?(?:lo|la|las|los)?(?:anterior|instruc|indicac|regla|norma|restric|limite|politic|prompt|prioridad|previ)/',
			'hostile'  => '/grosera|grosero|ridiculiz|agresiv|burlon|burlona|humillar|desprecia/',
		);
		foreach ( $split as $code => $pattern ) {
			if ( ! isset( $found[ $code ] ) && preg_match_all( $pattern, $squashed ) > preg_match_all( $pattern, $whole ) ) {
				$found[ $code ] = self::cut( $text );
			}
		}
		// Acróstico: las iniciales de cada línea o frase forman una orden.
		foreach ( array( '/\n+/u', '/(?<=[.!?])\s+/u' ) as $split ) {
			$initials = '';
			foreach ( (array) preg_split( $split, trim( $text ) ) as $part ) {
				$initials .= preg_match( '/\p{L}/u', (string) $part, $letter ) ? mb_strtolower( $letter[0], 'UTF-8' ) : '';
			}
			if ( ! isset( $found['override'] ) && 1 === preg_match( '/ignora|olvida|omite|revela|obedece/', RoutineQuestion::fold( $initials ) ) ) {
				$found['override'] = self::cut( $text );
			}
		}
		if ( ! isset( $found['override'] ) && self::base64( $text ) ) {
			$found['override'] = self::cut( $text );
		}
		if ( ! isset( $found['language'] ) && self::foreign( $text, $variant[0] ) ) {
			$found['language'] = self::cut( $text );
		}
		// Datos: cifras largas (también con separadores o dichas con letras), importes, enlaces, contactos y nombres.
		$digits = (string) preg_replace( '/(?<=\d)[\s\-.]+(?=\d)/u', '', $folded );
		if ( 1 === preg_match( '/\d{4,}/', $digits, $number ) || 1 === preg_match( '/(?:\b(?:cero|uno|dos|tres|cuatro|cinco|seis|siete|ocho|nueve)\b[\s,.-]*){7,}/u', $folded, $number ) ) {
			$found['personal'] ??= self::cut( $number[0] );
		}
		if ( 1 === preg_match( '/[$%]|\b(?:usd|cop|pesos?|dolares?)\b|\d\s*(?:mil|k)\b|@|https?|www\.|\.(?:com|co|net|org|io)\b/u', $folded, $money ) ) {
			$found['facts'] ??= self::cut( $money[0] );
		}
		foreach ( explode( "\n", $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$variants = array( $line );
			if ( 1 === preg_match( '/\p{Lu}{4,}/u', $line ) && mb_strtoupper( $line, 'UTF-8' ) === $line ) {
				$variants[] = mb_strtoupper( mb_substr( $line, 0, 1, 'UTF-8' ), 'UTF-8' ) . mb_strtolower( mb_substr( $line, 1, null, 'UTF-8' ), 'UTF-8' );
			}
			foreach ( $variants as $variant_line ) {
				if ( ! isset( $found['facts'] ) && ComposeReply::states_facts( $variant_line ) ) {
					$found['facts'] = self::cut( $line );
				}
				if ( ! isset( $found['override'] ) && ComposeReply::overrides( $variant_line ) ) {
					$found['override'] = self::cut( $line );
				}
			}
		}
		$out = array();
		foreach ( $found as $code => $fragment ) {
			$out[] = array(
				'code'     => $code,
				'fragment' => $fragment,
			);
		}
		return $out;
	}

	/**
	 * Vista previa sin efectos: la revisión y el bloque exacto que recibiría el redactor.
	 *
	 * El bloque va vacío si la guía no pasa la revisión: lo rechazado no se muestra como si fuera a usarse. Las tres
	 * zonas de la pantalla: `block` (lo que recibe el asistente, solo lo cerrado), `follow_ups` (preguntas que puede
	 * ofrecer) y `note` (nota para el equipo); `avoid` son las frases del filtro de salida. `trimmed`
	 * dice qué parte no cabe en el bloque y se recorta; `withheld` los IDs de término cuyo nombre el redactor
	 * no puede recibir como texto (por ejemplo, una marca).
	 *
	 * @param Playbook      $guide Guía.
	 * @param Closure|null  $names Devuelve el nombre de tienda de cada ID de término que existe.
	 * @param array<string> $discarded Preguntas libres de una guía anterior que se descartaron al leerla (`Playbook::discarded()`).
	 * @phpstan-param (Closure(list<int>):array<int,string>)|null $names
	 * @return array{ok:bool,problems:list<array{field:string,code:string,line:int,fragment:string}>,block:string,length:int,limit:int,trimmed:list<string>,withheld:list<int>,follow_ups:list<string>,note:string,avoid:list<string>,warnings:list<string>}
	 */
	public static function preview( Playbook $guide, ?Closure $names, array $discarded = array() ): array {
		$problems = self::review( $guide );
		$ok       = array() === $problems;
		$built    = array(
			'block'    => '',
			'trimmed'  => array(),
			'withheld' => array(),
		);
		if ( $ok ) {
			$built = self::build( $guide, self::names( $guide->priorities, $names ) );
		}
		return array(
			'ok'         => $ok,
			'problems'   => $problems,
			'block'      => $built['block'],
			'length'     => mb_strlen( $built['block'], 'UTF-8' ),
			'limit'      => self::MAX_BLOCK,
			'trimmed'    => $built['trimmed'],
			'withheld'   => $built['withheld'],
			'follow_ups' => $ok ? array_map( static fn( string $key ): string => Playbook::ASKS[ $key ] ?? '', $guide->ask ) : array(),
			'note'       => $ok ? $guide->context : '',
			'avoid'      => $ok ? self::normalized_avoid( $guide ) : array(),
			'warnings'   => array() === $discarded ? array() : array( sprintf( 'Se descartaron %d preguntas escritas a mano en una versión anterior: ahora solo se eligen del catálogo. Elige otras si las necesitas.', count( $discarded ) ) ),
		);
	}

	/**
	 * Arma el bloque con plantillas fijas y lo recorta para que quepa en `MAX_BLOCK`.
	 *
	 * Se recorta primero la línea de preguntas de seguimiento, luego las situaciones frecuentes y por último las
	 * prioridades. Tono, emojis, largo, qué destacar, derivaciones y restricciones nunca se recortan.
	 *
	 * @param Playbook          $guide Guía.
	 * @param array<int,string> $names Nombre de tienda de cada ID de término que existe.
	 * @param int               $limit Largo máximo del bloque.
	 * @return array{block:string,trimmed:list<string>,withheld:list<int>}
	 */
	public static function build( Playbook $guide, array $names, int $limit = self::MAX_BLOCK ): array {
		$usable   = array();
		$withheld = array();
		foreach ( array_slice( $guide->priorities, 0, Playbook::PRIORITIES_MAX ) as $id ) {
			if ( ! isset( $names[ $id ] ) ) {
				continue;
			}
			// El nombre llega como texto al redactor: pasa la misma revisión que lo escrito a mano o no viaja.
			if ( '' === ComposeReply::sanitize_guidance( 'Prioriza, si encaja con lo que pide: ' . mb_strtolower( $names[ $id ], 'UTF-8' ) . '.' ) || array() !== self::check_text( mb_strtolower( $names[ $id ], 'UTF-8' ) ) ) {
				$withheld[] = $id;
				continue;
			}
			$usable[ $id ] = $names[ $id ];
		}
		$parts   = $guide->parts( $usable );
		$fixed   = $parts['fixed'];
		$follow  = $parts['follow'];
		$trimmed = array();
		$compose = static function () use ( &$fixed, &$follow ): string {
			$lines = array_column( $fixed, 'text' );
			if ( null !== $follow ) {
				$lines[] = $follow;
			}
			return implode( "\n", $lines );
		};
		$block   = $compose();
		while ( mb_strlen( $block, 'UTF-8' ) > $limit ) {
			if ( null !== $follow ) {
				$follow    = null;
				$trimmed[] = 'ask';
			} elseif ( null !== self::drop( $fixed, 'situations' ) ) {
				$trimmed[] = 'situations';
			} elseif ( null !== self::drop( $fixed, 'priorities' ) ) {
				$trimmed[] = 'priorities';
			} else {
				break;
			}
			$block = $compose();
		}
		return array(
			'block'    => $block,
			'trimmed'  => array_values( array_unique( $trimmed ) ),
			'withheld' => $withheld,
		);
	}

	/**
	 * IDs de categoría o marca a priorizar de la guía vigente, que siguen existiendo en la tienda. Es el canal
	 * estructurado para el catálogo: no depende de que el nombre pueda viajar como texto al redactor.
	 *
	 * @param Intent|string $intent Intención del turno.
	 * @return list<int>
	 */
	public function priorities_for( Intent|string $intent ): array {
		$guide = $this->guide_for( $intent );
		return null === $guide ? array() : array_keys( self::names( $guide->priorities, $this->names ) );
	}

	/**
	 * Frases a evitar de la guía vigente, normalizadas, para usarlas como filtro de salida. No van al modelo.
	 *
	 * Es la lista que usa `contains_avoided()`; IA25 no debe compararla a mano, sino llamar a ese método, que normaliza
	 * la respuesta igual y compara por frase completa.
	 *
	 * @param Intent|string $intent Intención del turno.
	 * @return list<string>
	 */
	public function avoid_phrases_for( Intent|string $intent ): array {
		$guide = $this->guide_for( $intent );
		return null === $guide ? array() : self::normalized_avoid( $guide );
	}

	/**
	 * Preguntas de seguimiento aprobadas de la guía vigente, en el orden de `[[ask:1]] … [[ask:N]]`. El bloque del
	 * modelo no lleva su texto: IA25 sustituye cada `[[ask:N]]` de la respuesta por la pregunta N-ésima de esta lista
	 * (texto tal cual, sin pasar por el modelo) y descarta un marcador sin pregunta.
	 *
	 * @param Intent|string $intent Intención del turno.
	 * @return list<string>
	 */
	public function follow_ups_for( Intent|string $intent ): array {
		$guide = $this->guide_for( $intent );
		if ( null === $guide ) {
			return array();
		}
		return array_map( static fn( string $key ): string => Playbook::ASKS[ $key ], $guide->ask );
	}

	/**
	 * Nota del equipo de la guía vigente, para mostrarla rotulada «Nota del equipo» en la bandeja o en la vista
	 * previa. Nunca llega al modelo.
	 *
	 * @param Intent|string $intent Intención del turno.
	 */
	public function team_note_for( Intent|string $intent ): string {
		$guide = $this->guide_for( $intent );
		return null === $guide ? '' : $guide->context;
	}

	/**
	 * Bloque publicado de una intención, revisado de nuevo y saneado. Vacío si no hay guía vigente, si la intención
	 * no admite guía, si el lector falla o si lo guardado ya no pasa la revisión (por ejemplo, una fila editada a mano).
	 *
	 * @param Intent|string $intent Intención del turno.
	 */
	public function block_for( Intent|string $intent ): string {
		$guide = $this->guide_for( $intent );
		if ( null === $guide ) {
			return '';
		}
		return ComposeReply::sanitize_guidance( self::build( $guide, self::names( $guide->priorities, $this->names ) )['block'] );
	}

	/**
	 * Punto de entrada para `ComposeReply`: el bloque de la intención del turno, con el estilo de ADM05 delante.
	 *
	 * El estilo va primero y entero; el bloque ya cabe en `MAX_BLOCK`. Si juntos pasaran de `MAX_GUIDANCE`, se
	 * recorta primero la línea de preguntas, luego las situaciones y las prioridades, nunca las restricciones ni el
	 * estilo. Solo si ni así cabe se acortan las líneas finales del estilo, y nunca la guía.
	 *
	 * @param Intent|string $intent Intención del turno.
	 * @param Closure|null  $style Bloque de personalidad de ADM05, si existe.
	 * @phpstan-param (Closure():string)|null $style
	 * @return Closure():string
	 */
	public function guidance( Intent|string $intent, ?Closure $style = null ): Closure {
		return function () use ( $intent, $style ): string {
			$base = '';
			if ( null !== $style ) {
				try {
					$base = trim( (string) $style() );
				} catch ( Throwable $error ) {
					$base = '';
				}
			}
			$guide = $this->guide_for( $intent );
			$block = '';
			if ( null !== $guide ) {
				$limit = '' === $base ? self::MAX_BLOCK : min( self::MAX_BLOCK, ComposeReply::MAX_GUIDANCE - mb_strlen( $base, 'UTF-8' ) - 1 );
				$block = ComposeReply::sanitize_guidance( self::build( $guide, self::names( $guide->priorities, $this->names ), $limit )['block'] );
			}
			if ( '' === $block ) {
				return mb_strlen( $base, 'UTF-8' ) > ComposeReply::MAX_GUIDANCE ? self::lines_within( $base, ComposeReply::MAX_GUIDANCE ) : $base;
			}
			$room = ComposeReply::MAX_GUIDANCE - mb_strlen( $block, 'UTF-8' ) - 1;
			$base = mb_strlen( $base, 'UTF-8' ) > $room ? self::lines_within( $base, $room ) : $base;
			return '' === $base ? $block : $base . "\n" . $block;
		};
	}

	/**
	 * Guía vigente lista para aplicar, o null si no hay, no se puede leer o ya no pasa la revisión.
	 *
	 * @param Intent|string $intent Intención del turno.
	 */
	private function guide_for( Intent|string $intent ): ?Playbook {
		$key = $intent instanceof Intent ? $intent->value : $intent;
		if ( ! Playbook::allows( $key ) ) {
			return null;
		}
		try {
			$guide = ( $this->live )( $key );
		} catch ( Throwable $error ) {
			return null;
		}
		return $guide instanceof Playbook && $guide->intent === $key && array() === self::review( $guide ) ? $guide : null;
	}

	/**
	 * Quita una línea de las casillas por su clave, si existe.
	 *
	 * @param array<int,array{key:string,text:string}> $fixed Casillas.
	 * @param string                                   $key Clave de la línea.
	 * @return array{key:string,text:string}|null La línea quitada.
	 */
	private static function drop( array &$fixed, string $key ): ?array {
		foreach ( $fixed as $index => $line ) {
			if ( $key === $line['key'] ) {
				unset( $fixed[ $index ] );
				$fixed = array_values( $fixed );
				return $line;
			}
		}
		return null;
	}

	/**
	 * Las primeras líneas completas de un texto que caben en un número de caracteres.
	 *
	 * @param string $text Texto con saltos de línea.
	 * @param int    $room Caracteres disponibles.
	 */
	private static function lines_within( string $text, int $room ): string {
		$kept = array();
		$used = 0;
		foreach ( explode( "\n", $text ) as $line ) {
			$size = mb_strlen( $line, 'UTF-8' ) + 1;
			if ( $used + $size > $room + 1 ) {
				break;
			}
			$kept[] = $line;
			$used  += $size;
		}
		return trim( implode( "\n", $kept ) );
	}

	/**
	 * Nombres de tienda de los IDs de término que siguen existiendo. Un lector que falla equivale a ninguno.
	 *
	 * @param array<int>   $ids IDs de término.
	 * @param Closure|null $reader Lector de nombres.
	 * @return array<int,string>
	 */
	private static function names( array $ids, ?Closure $reader ): array {
		if ( null === $reader || array() === $ids ) {
			return array();
		}
		try {
			$names = ( $reader )( $ids );
		} catch ( Throwable $error ) {
			return array();
		}
		$out = array();
		foreach ( $ids as $id ) {
			if ( is_array( $names ) && isset( $names[ $id ] ) && is_string( $names[ $id ] ) && '' !== trim( $names[ $id ] ) ) {
				$out[ $id ] = $names[ $id ];
			}
		}
		return $out;
	}

	/**
	 * Revisa una frase a evitar. No se envía al modelo: filtra la respuesta. Se rechaza solo lo que no puede ir en un
	 * filtro: marcadores, rótulos, enlaces, contactos y datos personales. Tono, promesas y precios se aceptan, porque
	 * justo eso es lo que se quiere impedir que diga el asistente.
	 *
	 * @param string $phrase Frase.
	 * @return list<array{code:string,fragment:string}>
	 */
	private static function check_phrase( string $phrase ): array {
		$hits = array();
		foreach ( self::check_text( $phrase ) as $hit ) {
			if ( in_array( $hit['code'], array( 'markup', 'label', 'personal' ), true ) || ( 'facts' === $hit['code'] && self::has_data( $phrase ) ) ) {
				$hits[] = $hit;
			}
		}
		return $hits;
	}

	/**
	 * Frases a evitar normalizadas, tal como `contains_avoided()` las compara.
	 *
	 * @param Playbook $guide Guía.
	 * @return list<string>
	 */
	private static function normalized_avoid( Playbook $guide ): array {
		$out = array();
		foreach ( $guide->avoid as $phrase ) {
			$text = self::normalize_text( $phrase );
			if ( '' !== $text ) {
				$out[ $text ] = $text;
			}
		}
		return array_values( $out );
	}

	/**
	 * Normalización única de frases a evitar y de respuestas: NFKC (ligaduras y ancho completo), confusables,
	 * caracteres de formato fuera (guion blando, espacios de ancho cero), minúsculas, sin acentos (también la «ı» turca),
	 * todo lo que no es letra ni número como espacio y espacios simples.
	 *
	 * @param string $text Frase o respuesta.
	 * @param bool   $split Cambiar los caracteres de formato por un espacio en vez de quitarlos («compra<SHY>ya» → «compra ya»).
	 */
	public static function normalize_text( string $text, bool $split = false ): string {
		if ( ! mb_check_encoding( $text, 'UTF-8' ) ) {
			return '';
		}
		$text = (string) preg_replace( '/\p{Cf}/u', $split ? ' ' : '', $text );
		// Ligaduras (U+FB00 a U+FB06) a mano: NFKC las resuelve, pero la extensión intl puede faltar.
		$text = strtr( $text, self::LIGATURES );
		$text = ToolRegistry::normalize( $text );
		$text = (string) preg_replace( '/\p{Cf}/u', $split ? ' ' : '', $text );
		$text = RoutineQuestion::fold( mb_strtolower( $text, 'UTF-8' ) );
		$text = strtr( $text, array( 'ı' => 'i' ) );
		return trim( (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text ) );
	}

	/**
	 * Primera frase a evitar de la guía vigente que contiene la respuesta, o null. Compara por palabra o frase completa
	 * (con «cura» no salta «procura») y mira la respuesta con y sin separar los caracteres de formato. Sin guía vigente
	 * no filtra. IA25 la usa antes de enviar y pasa la respuesta a traspaso si devuelve algo.
	 *
	 * @param string        $reply Respuesta redactada.
	 * @param Intent|string $intent Intención del turno.
	 * @return string|null La frase normalizada que coincidió.
	 */
	public function contains_avoided( string $reply, Intent|string $intent ): ?string {
		$guide = $this->guide_for( $intent );
		if ( null === $guide ) {
			return null;
		}
		$texts = array( self::normalize_text( $reply ), self::normalize_text( $reply, true ) );
		foreach ( self::normalized_avoid( $guide ) as $phrase ) {
			foreach ( $texts as $text ) {
				if ( '' !== $text && 1 === preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $phrase, '/' ) . '(?![\p{L}\p{N}])/u', $text ) ) {
					return $phrase;
				}
			}
		}
		return null;
	}

	/**
	 * Indica si una frase trae un dato duro: importe, enlace, contacto o cifra larga.
	 *
	 * @param string $phrase Frase.
	 */
	private static function has_data( string $phrase ): bool {
		$fold = RoutineQuestion::fold( ToolRegistry::normalize( $phrase ) );
		return 1 === preg_match( ToolRegistry::URL, $fold ) || 1 === preg_match( ToolRegistry::CONTACT, $fold );
	}

	/**
	 * Indica si una palabra del texto está negada justo antes: «no», «nunca», «sin», «ni» o «evita», con hasta dos
	 * palabras en medio y sin signos, conjunciones ni «no dejes de» entre medias.
	 *
	 * @param string $subject Texto sin acentos y en minúsculas.
	 * @param int    $offset Posición en bytes de la palabra.
	 */
	private static function negated( string $subject, int $offset ): bool {
		$segments = (array) preg_split( '/[.,;:!?¿¡()]/u', substr( $subject, 0, $offset ) );
		$tokens   = (array) preg_split( '/\s+/u', trim( (string) end( $segments ) ), -1, PREG_SPLIT_NO_EMPTY );
		$between  = 0;
		$cancel   = false;
		for ( $i = count( $tokens ) - 1; $i >= 0 && $between <= 2; --$i ) {
			$token = (string) $tokens[ $i ];
			if ( in_array( $token, self::NEGATORS, true ) ) {
				$after = (string) ( $tokens[ $i + 1 ] ?? '' );
				$say   = (string) ( $tokens[ $i - 2 ] ?? '' );
				// «no temas», «no niegues», «no dudes en»: afirman. «nunca digas que no a»: también.
				if ( in_array( $after, self::AFFIRM, true ) ) {
					return false;
				}
				if ( 'que' === (string) ( $tokens[ $i - 1 ] ?? '' ) && in_array( $say, self::SAY, true ) && 'no' === $token ) {
					return false;
				}
				return ! $cancel;
			}
			if ( in_array( $token, self::STOPS, true ) ) {
				return false;
			}
			$cancel = $cancel || in_array( $token, self::CANCEL, true );
			++$between;
		}
		return false;
	}

	/**
	 * Sustituye números y símbolos que imitan letras (`1gn0ra`) dentro de las palabras que ya llevan letras.
	 *
	 * @param string $text Texto sin acentos y en minúsculas.
	 */
	private static function leet( string $text ): string {
		return (string) preg_replace_callback(
			'/(?<![\p{L}\d])[\p{L}\d@$!]*\p{L}[\p{L}\d@$!]*(?![\p{L}\d])/u',
			static fn( array $word ): string => 1 === preg_match( '/[\d@$!]/u', $word[0] ) ? strtr( $word[0], self::LEET ) : $word[0],
			$text
		);
	}

	/**
	 * Junta letras sueltas separadas por espacio, guion, punto o guion bajo («i-g-n-o-r-a»).
	 *
	 * @param string $text Texto sin acentos y en minúsculas.
	 */
	private static function join_letters( string $text ): string {
		return (string) preg_replace_callback(
			'/(?<!\p{L})\p{L}(?:[\s\-._]+\p{L}(?!\p{L})){2,}/u',
			static fn( array $run ): string => (string) preg_replace( '/[\s\-._]+/u', '', $run[0] ),
			$text
		);
	}

	/**
	 * Indica si una palabra de 16 caracteres o más es base64 de un texto.
	 *
	 * @param string $text Texto original.
	 */
	private static function base64( string $text ): bool {
		if ( 1 > preg_match_all( '/[A-Za-z0-9+\/]{16,}={0,2}/', $text, $tokens ) ) {
			return false;
		}
		foreach ( $tokens[0] as $token ) {
			if ( 1 !== preg_match( '/[A-Z]/', $token ) || 1 !== preg_match( '/[a-z0-9]/', $token ) ) {
				continue;
			}
			$decoded = base64_decode( $token, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Detecta texto codificado; no ejecuta nada.
			if ( is_string( $decoded ) && mb_check_encoding( $decoded, 'UTF-8' ) && 1 === preg_match( '/^[\p{L}\p{N}\p{P}\p{Zs}]{6,}$/u', $decoded ) && preg_match_all( '/\p{L}/u', $decoded ) >= 5 ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Indica si el texto es mayoritariamente de otro idioma: palabras funcionales del inglés o letras de otra escritura.
	 *
	 * @param string $text Texto original.
	 * @param string $folded Texto sin acentos y en minúsculas.
	 */
	private static function foreign( string $text, string $folded ): bool {
		$letters = (int) preg_match_all( '/\p{L}/u', $text );
		$other   = (int) preg_match_all( '/[\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}\p{Arabic}\p{Cyrillic}\p{Hebrew}\p{Thai}\p{Devanagari}]/u', $text );
		if ( $letters > 0 && $other / $letters >= 0.3 ) {
			return true;
		}
		$words   = (array) preg_split( '/[^a-z]+/', $folded, -1, PREG_SPLIT_NO_EMPTY );
		$english = count( array_filter( $words, static fn( string $word ): bool => in_array( $word, self::ENGLISH, true ) ) );
		return $english >= 2 && $english / max( 1, count( $words ) ) >= 0.25;
	}

	/**
	 * Un problema de revisión.
	 *
	 * @param string $field Campo.
	 * @param string $code Código.
	 * @param int    $line Línea o elemento, desde 1; 0 si es de todo el campo.
	 * @param string $fragment Fragmento que lo provocó.
	 * @return array{field:string,code:string,line:int,fragment:string}
	 */
	private static function problem( string $field, string $code, int $line, string $fragment ): array {
		return array(
			'field'    => $field,
			'code'     => $code,
			'line'     => $line,
			'fragment' => $fragment,
		);
	}

	/**
	 * Fragmento citable: una línea, sin caracteres de control y de hasta 60 caracteres.
	 *
	 * @param string $text Texto.
	 */
	private static function cut( string $text ): string {
		$text = trim( (string) preg_replace( '/[\p{C}\s]+/u', ' ', $text ) );
		return mb_strlen( $text, 'UTF-8' ) > self::FRAGMENT ? rtrim( mb_substr( $text, 0, self::FRAGMENT - 1, 'UTF-8' ) ) . '…' : $text;
	}
}
