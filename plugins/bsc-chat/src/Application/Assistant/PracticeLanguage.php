<?php
/** Vocabulario comercial para el ensayo opcional con una IA externa. */
declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\ContextBuilder;
use InvalidArgumentException;

/** Envía únicamente palabras de esta lista. Nunca reenvía el historial ni datos de entrega. */
final class PracticeLanguage implements ContextBuilder {
	private const WORDS = 'a aconsejas ahora ahorro al algo algun alguna alternativas ando ayudame ayudar ayudarias ayudas bajo barata baratica baratico barato baratos barrera basica basico bien bloqueador bloqueadores bonita bonito buen buena buenas bueno buenos buscando busco busqueda cara caro catalogo combinar combo como compra comprar comprarlo comprarme con consultar conviene cop cual cuales cuanto cuantos cuesta cuestan cuidado cuidar de del dia diferencia dime disponibilidad disponible economica economicas economico economicos el ella en entre es esa ese espuma espumas esta estoy facial faltan favor gastar gastos gel grasa gustado gustaria hasta hay hidratante hola interesa kit la las limpiador limpiadora limpiadoras limpiar limpieza linda lindo lindos llevado llevar lo los mas maximo mayor me mejor mejores menor menos mi mil mucho muy necesito no o ofrece ofrecen opcion opciones para pesos piel poco por precio precios presupuesto primera producto productos proteccion protector protectores proteger puede puedes puedo que quiero quisiera recomendacion recomendar recomendarias recomendas recomienda recomiendame recomiendas recomiende recomienden rostro rutina seca sencilla sencillo sensible si sin sol solar solares sugerencia sugerir sugieres tal tengo teniendo tienen tienes tope un una unos usar util vale ver y yo';
	private const SHOPPING = 'aceite aceitoso acondicionador aconsejarias ah ahi alguien ambos amiga aqui armar asequible basicos bloqueadora brillo cabello categorias champu clase contorno cosas cosmeticos costoso crema cremas cremita cuidarme cumpleanos desmaquillante desmaquillar detalle dias dos elegir empezar escoger exfoliante exfoliantes filtro funcion funciona gracias hermana hidrata hidratacion hidratan hidratantes hidratar humectante humectar juntas juntos labial labiales labios limpiadores limpiarme llevarme mama manchas manejan manejas manos maquillaje mascarilla mascarillas mixta mostrar mostrarme muchas muestrame natural noches normal novia obsequio ofreces ojos otra otras otro pantalla pelo pieles plata podria podrias poquito porfa rayos regalar regalarle regalo regalos reseca retirar rica rubor rubores seria serum serums serviria shampoo sirve suave sudor suero sueros sugeririas tambien tardes tiene tinta tintas tipo tipos tonico tonicos tres ustedes vende venden vendes';
	private const TOPIC = '/\b(?:bloqueador(?:a|es)?|solar(?:es)?|protector(?:es)?|proteccion|espumas?|limpiador(?:as?|es)?|limpieza|rutina|catalogo|productos?|combo|kit|vendes?|venden|ofrecen|manejan|comprar(?:me)?|regal(?:os?|arle|ar)|detalle|obsequio|crem(?:as?|ita)|hidrat\w+|maquillaje|cabello|cosmeticos|labios|mascarillas?|labial(?:es)?|tintas?|rubor(?:es)?|champu|shampoo|acondicionador|aceite|tonicos?|sueros?|serums?|contorno|exfoliantes?|piel|desmaquillar|recomiendas)\b/';

	private const CONVERSATION = 'absorcion acabado acabo acuerda acuerdas acuerdo acuosa acuosas acuoso acuosos acuso agua alguno alternativa amarilla ampolla ampollas antes anuncio aparece aparecio aquoso aspecto aun ayer ayuda ayudan ayudes base buscamos buscar casi color conoces conozco consistencia cremosa cremoso cualquiera decia decian dejas desconozco despues dicen diferencias echas elegirias eliges ellos empaque encontraba encontrar encuentro entender envase era esas esos estaba estaban explicar facebook fin foto frasco gusto habian hace he historia historias hoy ig igual importa insta instagram intentando interesada interesado le ligera ligero liquida liquido liviana liviano llamaba mano marca mirar mire mismo ml mostraban mostrabas mostrarias mostraron mostro naturales ninguna ninguno nombre nunca obviamente olvidado olvide onda orientacion orientarme orientas otros parece parecida parecido pasada pedir pegajosa pegajoso perfiero pero poder porfavor prefieres prefiero presentacion primero probar promocion proposito publicacion publicaron publicaste publicasteis publicidad pues pusieron quedo queria quiza quizas rapida rapido rato recomendaban recomendado recomendarme recomendo recomiendan recomiendes recuerda recuerdo redes reel reels ref referencia referia saber sabes salio se sea segunda segundo sera serun siempre similar sino sobre social sociales solo stories su subieron suena super tampoco tanto tenia textura ti tiempo tiktok tomarias trataba tu tuyo uno usaban usado uso vendian version vi video videos viendo visto';

	public function __construct( private readonly bool $store = false ) {}

	/** Posibles referencias comerciales. Solo se comparan contra títulos locales, nunca se envían a la IA. */
	public static function references( string $query ): array {
		$known = explode( ' ', self::WORDS . ' ' . self::SHOPPING . ' ' . self::CONVERSATION );
		$words = preg_split( '/[^a-z0-9]+/', $query, -1, PREG_SPLIT_NO_EMPTY );
		return array_values( array_filter( array_diff( $words, $known ), static fn( string $word ): bool => strlen( $word ) >= 3 && ! is_numeric( $word ) ) );
	}

	/** Solo se corrigen palabras comerciales. Nunca se corrigen confirmaciones ni órdenes. */
	public static function correct( string $text ): string {
		$terms = explode( ' ', 'quiero quisiera comprar busco venden regalo regalar bloqueador protector limpiador espuma hidratante crema serum mascarilla labial champu shampoo catalogo productos' );
		$known = explode( ' ', self::WORDS . ' ' . self::SHOPPING . ' ' . self::CONVERSATION );
		return preg_replace_callback( '/\b[a-z]{5,13}\b/', static function ( array $match ) use ( $terms, $known ): string {
			$word = $match[0];
			if ( 'cream' === $word || in_array( $word, $known, true ) ) {
				return $word;
			}
			foreach ( $terms as $term ) {
				if ( $word[0] !== $term[0] || abs( strlen( $word ) - strlen( $term ) ) > 1 ) {
					continue;
				}
				if ( levenshtein( $word, $term ) <= 1 ) {
					return $term;
				}
				// Dos letras contiguas invertidas, por ejemplo «quieor».
				$offset = 0;
				while ( isset( $word[ $offset ], $term[ $offset ] ) && $word[ $offset ] === $term[ $offset ] ) {
					++$offset;
				}
				if ( isset( $word[ $offset + 1 ] ) && substr_replace( $word, $word[ $offset + 1 ] . $word[ $offset ], $offset, 2 ) === $term ) {
					return $term;
				}
			}
			return $word;
		}, $text );
	}

	public function build( #[\SensitiveParameter] string $text, bool $hasFocus = false ): SafeContext {
		$text = strtr( mb_strtolower( trim( $text ) ), array( 'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u' ) );
		if ( strlen( $text ) > 240 || ! preg_match( '/^[a-z ,.!?¿¡]+$/uD', $text ) ) {
			throw new InvalidArgumentException( 'practice_not_public' );
		}
		$text = $this->store ? self::correct( $text ) : $text;
		$words = preg_split( '/[ ,.!?¿¡]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$terms = $this->store ? self::WORDS . ' ' . self::SHOPPING . ' ' . self::CONVERSATION : self::WORDS;
		if ( ! $words || count( $words ) > 32 || ( ! $hasFocus && ! preg_match( self::TOPIC, $text ) )
			|| array_diff( $words, explode( ' ', $terms ) ) ) {
			throw new InvalidArgumentException( 'practice_unknown_word' );
		}
		return new SafeContext( implode( ' ', $words ) );
	}
}
