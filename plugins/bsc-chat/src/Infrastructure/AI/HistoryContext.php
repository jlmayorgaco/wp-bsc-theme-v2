<?php
/**
 * Minimización por patrones de cada turno del historial.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Domain\Assistant\SafeContext;
use BSC\Chat\Ports\ContextBuilder as ContextBuilderPort;
use BSC\Chat\Ports\ContextMinimizer;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Redacta de más: prefiere perder texto comercial antes que dejar pasar un dato.
 *
 * Normaliza (NFKC, homoglifos, ceros de ancho, dígitos de otros alfabetos),
 * redacta toda corrida de dígitos salvo cantidades con unidad, correos, enlaces,
 * usuarios, documentos, direcciones, nombres, datos de pago, fechas de
 * nacimiento y términos de salud. Es una lista negra: el texto libre solo debe
 * usarse con el aviso de tratamiento configurado (decisión del negocio).
 */
final class HistoryContext implements ContextBuilderPort, ContextMinimizer {
	public const VERSION = 2;

	/** Marcas internas en el área de uso privado; el texto de la clienta nunca las conserva. */
	private const NUM    = "\u{E000}";
	private const EMAIL  = "\u{E010}";
	private const LINK   = "\u{E011}";
	private const USER   = "\u{E012}";
	private const ADDR   = "\u{E013}";
	private const NAME   = "\u{E014}";
	private const HEALTH = "\u{E015}";
	private const DATA   = "\u{E016}";
	private const DATE   = "\u{E017}";
	private const INSTR  = "\u{E018}";

	/** Salud, medicación, embarazo y menores, sin acentos. */
	private const SENSITIVE = array(
		'rosacea',
		'embaraz\w*',
		'gestan\w*',
		'lactan\w*',
		'amamant\w*',
		'isotretinoin\w*',
		'roacutan\w*',
		'lupus',
		'psoriasis',
		'dermatitis',
		'eczema',
		'diabet\w*',
		'vih',
		'sida',
		'cancer',
		'quimio\w*',
		'alergi\w*',
		'medicament\w*',
		'medic(?:o|a)s?',
		'tratamiento\s+medico',
		'en\s+tratamiento',
		'receta\w*',
		'pacient\w*',
		'antirretro\w*',
		'hipertens\w*',
		'asma',
		'epilep\w*',
		'enfermedad\w*',
		'cirugia',
		'hormon\w*',
		'dermatolog\w*',
		'mis?\s+hij(?:a|o)s?',
		'mi\s+bebe',
		'bebes?',
		'ninas?',
		'ninos?',
		'adolescente\w*',
		'menores\s+de\s+edad',
		'menor\s+de\s+edad',
		'menores',
		'mi\s+menor',
		'colegio',
		'\d{1,2}\s*anos?',
	);

	/** Palabras que el nombre propio de una marca o producto no debe redactar. */
	private const VOCABULARY = 'hola buenos buenas dias tardes noches gracias crema cremas serum limpiador protector solar aceite centella ampoule foam espuma tonico mascarilla contorno ojos cosrx anua medicube innisfree laneige etude missha tocobo numbuzin torriden purito klairs rovectin isntree mizon skin1004 beauty joseon round lab pyunkang yul some by mi haruharu wonder jart sungboon editor bsc bubble skin care spf uv bha aha pha pro hyaluronic acid niacinamida retinol vitamina colombia claro perfecto listo bueno vale entonces pues mira oye genial ok okay sí si';

	/** Letras de otros alfabetos que se parecen a las latinas. */
	private const HOMOGLYPHS = array(
		'а' => 'a',
		'с' => 'c',
		'е' => 'e',
		'о' => 'o',
		'р' => 'p',
		'х' => 'x',
		'у' => 'y',
		'і' => 'i',
		'ј' => 'j',
		'ѕ' => 's',
		'һ' => 'h',
		'А' => 'A',
		'В' => 'B',
		'С' => 'C',
		'Е' => 'E',
		'Н' => 'H',
		'І' => 'I',
		'К' => 'K',
		'М' => 'M',
		'О' => 'O',
		'Р' => 'P',
		'Т' => 'T',
		'Х' => 'X',
		'Ѕ' => 'S',
		'ο' => 'o',
		'Ο' => 'O',
		'Α' => 'A',
		'Β' => 'B',
		'Ε' => 'E',
		'Ι' => 'I',
		'Κ' => 'K',
		'Μ' => 'M',
		'Ν' => 'N',
		'Ρ' => 'P',
		'Τ' => 'T',
		'Χ' => 'X',
		'Υ' => 'Y',
		'Ζ' => 'Z',
		'α' => 'a',
		'ν' => 'v',
	);

	/**
	 * Patrón de salud ya con vocales tolerantes a acentos.
	 *
	 * @var string|null
	 */
	private ?string $sensitive_pattern = null;

	/**
	 * Redacta datos personales y devuelve un contexto seguro.
	 *
	 * @param string $text Texto entrante.
	 * @throws InvalidArgumentException Si no queda texto aprovechable o el tema es sensible.
	 */
	public function build( #[SensitiveParameter] string $text ): SafeContext {
		if ( $this->is_sensitive( $text ) ) {
			throw new InvalidArgumentException( 'history_context_sensitive' );
		}
		$clean = $this->truncate( $this->minimize( $text ), SafeContext::MAX_BYTES );
		if ( ! $this->has_content( $clean ) ) {
			throw new InvalidArgumentException( 'history_context_empty' );
		}
		return new SafeContext( $clean );
	}

	/**
	 * Indica si el texto trata salud, medicación, embarazo o menores.
	 *
	 * @param string $text Texto original.
	 */
	public function is_sensitive( #[SensitiveParameter] string $text ): bool {
		$normal = $this->normalize( $text );
		return '' !== $normal && 1 === preg_match( $this->sensitive_pattern(), $normal );
	}

	/**
	 * Quita datos personales de un turno sin descartar todo el texto comercial.
	 *
	 * @param string $text Texto original.
	 * @return string Texto depurado, vacío si no era UTF-8 válido.
	 */
	public function minimize( #[SensitiveParameter] string $text ): string {
		$t = $this->normalize( $text );
		if ( '' === $t ) {
			return '';
		}
		$n = self::NUM;
		// Correos escritos de varias formas.
		$t = $this->swap( '/\(\s*at\s*\)|\[\s*at\s*\]/iu', '@', $t );
		$t = $this->swap( '/\(\s*dot\s*\)|\[\s*dot\s*\]/iu', '.', $t );
		$t = $this->swap( '/[\p{L}\d._%+\-]+(?:\s+[\p{L}\d._%+\-]+)?\s+(?:at|arroba)\s+[\p{L}\d\-]+\s+(?:dot|punto)\s+[\p{L}\d\-]+(?:\s+(?:dot|punto)\s+[\p{L}\d\-]+)*/iu', self::EMAIL, $t );
		$t = $this->swap( '/[\p{L}\d._%+\-]+\s+(?:gmail|hotmail|outlook|yahoo|icloud|live|msn|protonmail)\s+(?:dot|punto)\s+[\p{L}]+(?:\s+(?:dot|punto)\s+\p{L}+)?/iu', self::EMAIL, $t );
		$t = $this->swap( '/[\p{L}\d._%+\-]+\s*(?:@|\barroba\b)\s*[\p{L}\d\-]+(?:\s*(?:\.|\bpunto\b)\s*[\p{L}\d\-]+)*/iu', self::EMAIL, $t );
		// Enlaces, dominios y usuarios.
		$t = $this->swap( '~\b(?:https?|ftp)://\S*|\bwww\.\S*|\S*[\p{L}\d]\.\p{L}\S*~iu', self::LINK, $t );
		$t = $this->swap( '/@\p{L}\S*|[\p{L}\d]+_[\p{L}\d_]+/u', self::USER, $t );
		// Caracteres que imitan estructura: nunca viajan.
		$t = $this->swap( '/[\[\]{}<>=|\\\\^~`]+/u', ' ', $t );
		$t = $this->swap( '/(?<![\p{L}\d])(?:estado|actual|clienta|cliente|asesora|asistente|assistant|bot|system|sistema|nota|[abc])\s*[:：]/iu', ' ', $t );
		// Instrucciones al modelo.
		$t = $this->swap( '/\b(?:ignora\w*|ignore|forget\s+(?:all|previous)|olvida\s+(?:todo|lo\s+anterior|las\s+instrucciones|tus)|revela\w*|prompt|jailbreak|act[uú]a\s+como|act\s+as)\b[^.!?]*/iu', self::INSTR, $t );
		// Salud, medicación, embarazo y menores.
		$t = $this->swap( $this->sensitive_pattern(), self::HEALTH, $t );
		$t = $this->swap( '/\b(?:nac[ií]|nacimiento|cumplea[nñ]os)\b[^.,;!?]*/iu', self::DATE, $t );
		// Cantidades con unidad se protegen; el resto de dígitos se redacta siempre.
		$t = $this->protect_quantities( $t );
		$t = $this->swap( '/\d+/u', $n, $t );
		$t = $this->swap_numeral_runs( $t );
		// Datos de pago y documentos acompañados de un número.
		$t = $this->swap( '/\b(?:tarjeta|visa|mastercard|cvv|cvc|vence|vencimiento|expira|c[oó]digo|clave|pin|cuenta|nequi|daviplata|nit|c\.?c\b\.?|c[eé]dula|documento|identificaci[oó]n|pasaporte|tel[eé]fono|celular|cel|whatsapp|n[uú]mero|llamar|llama\w*)\b[^.,;!?]{0,40}?' . $n . '(?:[\s\-\/#.]*' . $n . ')*/iu', self::DATA, $t );
		// Nombres anunciados.
		$kin = 'mam[aá]|pap[aá]|esposo|esposa|hij[oa]|herman[oa]|abuel[oa]|nov[ioa]|amig[oa]|t[ií][oa]|prim[oa]|jefe|suegr[oa]|cu[ñn]ad[oa]|se[ñn]ora|se[ñn]or';
		$t   = $this->swap(
			'/\b(?:soy|me\s+llamo|mi\s+nombre(?:\s+completo)?(?:\s+es)?|a\s+nombre\s+de|habla\s+con|atentamente|att|firma|firmado\s+por|(?:para|de|con)\s+mi\s+(?:' . $kin . ')|mi\s+(?:' . $kin . '))\b[:\s]*(?:(?!(?:y|e|pero|porque|quiero|busco|necesito|estoy|vivo|tengo|quisiera|que)\b)[^\s.,;!?]+[ \t]*)+/iu',
			self::NAME . ' ',
			$t
		);
		// Direcciones: la pista fuerte redacta hasta el final de la cláusula.
		$t = $this->swap( '/\b(?:calle|cll|clle|cl|carrera|cra|kra|kr|carr|avenida|av|autopista|barrio|edificio|urbanizaci[oó]n|vereda|manzana|mz|km)\b\.?[^.,;!?]*/iu', self::ADDR . ' ', $t );
		$t = $this->swap( '/\b(?:diagonal|diag|dg|transversal|transv|tv|circular|interior|torre|bloque|piso|casa|conjunto|finca|via|v[ií]a|apto|apartamento)\b\.?(?=[\s.#:]*(?:' . $n . '|(?-i:\p{Lu})))[^.,;!?]*/iu', self::ADDR . ' ', $t );
		$t = $this->swap( '/(?:#|\bn(?:ro|[°º])\b\.?|\bno\b\.)\s*(?:' . $n . '[\s#\-\/]*)+/iu', self::ADDR . ' ', $t );
		// Cuentas de contacto.
		$t = $this->swap( '/\b(?:correo|e-?mail|mail|instagram|insta|facebook|tiktok|usuario|user)\b(?:\s+(?:es|a|al|de|del|el|electronico|electrónico))*[\s:]*[^\s.,;!?]+/iu', self::DATA . ' ', $t );
		$t = $this->redact_capitalized( $t );
		return $this->finish( $t );
	}

	/**
	 * Indica si queda algo más que marcas de redacción.
	 *
	 * @param string $clean Texto ya minimizado.
	 */
	public function has_content( string $clean ): bool {
		return '' !== trim( $clean ) && 1 !== preg_match( '/^[^\p{L}\p{N}\[]*(?:\[[^\]]+\][^\p{L}\p{N}\[]*)+$/u', $clean );
	}

	/**
	 * Primeros caracteres de un texto UTF-8.
	 *
	 * @param string $text Texto válido en UTF-8.
	 * @param int    $chars Máximo de caracteres.
	 */
	public function first_chars( string $text, int $chars ): string {
		return 1 === preg_match( '/^.{0,' . $chars . '}/usD', $text, $found ) ? $found[0] : '';
	}

	/**
	 * Recorta por bytes sin partir un carácter.
	 *
	 * @param string $text Texto depurado.
	 * @param int    $bytes Máximo de bytes.
	 */
	public function truncate( string $text, int $bytes ): string {
		if ( strlen( $text ) <= $bytes ) {
			return $text;
		}
		$cut = substr( $text, 0, $bytes );
		// Un recorte a mitad de carácter deja una secuencia incompleta al final.
		while ( '' !== $cut && 1 !== preg_match( '//u', $cut ) ) {
			$cut = substr( $cut, 0, -1 );
		}
		return trim( $cut );
	}

	/**
	 * Unifica formas equivalentes antes de aplicar los patrones.
	 *
	 * @param string $text Texto original.
	 * @return string Texto normalizado, vacío si no es UTF-8 válido.
	 */
	public function normalize( #[SensitiveParameter] string $text ): string {
		if ( 1 !== preg_match( '//u', $text ) ) {
			return '';
		}
		if ( class_exists( \Normalizer::class ) ) {
			$normal = \Normalizer::normalize( $text, \Normalizer::FORM_KC );
			$text   = is_string( $normal ) ? $normal : $text;
		}
		// Caracteres de ancho completo a ASCII (incluye la arroba y los dígitos).
		$text = preg_replace_callback(
			'/[\x{FF01}-\x{FF5E}]/u',
			static function ( array $m ): string {
				$bytes = array_map( 'ord', str_split( $m[0] ) );
				return chr( ( ( ( $bytes[0] & 0x0F ) << 12 ) | ( ( $bytes[1] & 0x3F ) << 6 ) | ( $bytes[2] & 0x3F ) ) - 0xFEE0 );
			},
			$text
		) ?? '';
		$text = strtr( $text, self::HOMOGLYPHS );
		// Formato invisible, uso privado, saltos de línea y espacios raros.
		$text = preg_replace( '/[\p{Cf}\p{Co}]+/u', '', $text ) ?? '';
		$text = preg_replace( '/[\p{Z}\p{Cc}]+/u', ' ', $text ) ?? '';
		// Dígitos de otros alfabetos.
		$text = preg_replace( '/(?![0-9])\p{N}/u', '0', $text ) ?? '';
		// Letras O, o, l, I usadas como cifras dentro de un token numérico.
		return preg_replace_callback(
			'/(?<![\p{L}\d])[0-9OolI]*[0-9][0-9OolI]*(?![\p{L}\d])/u',
			static fn( array $m ): string => strtr(
				$m[0],
				array(
					'O' => '0',
					'o' => '0',
					'l' => '1',
					'I' => '1',
				)
			),
			$text
		) ?? '';
	}

	/**
	 * Reemplaza con un patrón y devuelve cadena vacía ante un error de expresión.
	 *
	 * @param string $pattern Expresión regular.
	 * @param string $with Reemplazo.
	 * @param string $text Texto.
	 */
	private function swap( string $pattern, string $with, string $text ): string {
		return preg_replace( $pattern, $with, $text ) ?? '';
	}

	/**
	 * Patrón de salud con vocales tolerantes a acentos.
	 */
	private function sensitive_pattern(): string {
		if ( null === $this->sensitive_pattern ) {
			$loose = strtr(
				implode( '|', self::SENSITIVE ),
				array(
					'a' => '[aáàäâ]',
					'e' => '[eéèëê]',
					'i' => '[iíìïî]',
					'o' => '[oóòöô]',
					'u' => '[uúùüû]',
					'n' => '[nñ]',
				)
			);
			// La "menor" comercial («menor precio», «menor por ml») no es un menor de edad.
			$this->sensitive_pattern = '/(?<![\p{L}\d])(?:' . $loose . ')/iu';
		}
		return $this->sensitive_pattern;
	}

	/**
	 * Protege 1 a 4 dígitos seguidos de unidad: son cantidades, no identificadores.
	 *
	 * @param string $text Texto normalizado.
	 */
	private function protect_quantities( string $text ): string {
		$groups = 0;
		$out    = preg_replace_callback(
			'/(?<![\d.,])(\d{1,4})(?![\d.,]\d)(\s?(?:ml|gr?|%|mil|k|pesos)(?![\p{L}\d]))/iu',
			static function ( array $m ) use ( &$groups ): string {
				++$groups;
				$digits = '';
				foreach ( str_split( $m[1] ) as $digit ) {
					$digits .= self::safe_digit( (int) $digit );
				}
				return $digits . $m[2];
			},
			$text
		) ?? '';
		// Una ráfaga de cantidades con unidad puede esconder un número partido: se redactan todas.
		return $groups > 3 ? strtr( $out, $this->safe_map( true ) ) : $out;
	}

	/**
	 * Dígito protegido, en el área de uso privado.
	 *
	 * @param int $digit Cifra de 0 a 9.
	 */
	private static function safe_digit( int $digit ): string {
		return "\xEE\x84" . chr( 0x80 + $digit );
	}

	/**
	 * Tabla entre dígitos protegidos y su destino.
	 *
	 * @param bool $redact Si es verdadero, los dígitos protegidos pasan a la marca numérica.
	 * @return array<string,string>
	 */
	private function safe_map( bool $redact ): array {
		$map = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$map[ self::safe_digit( $i ) ] = $redact ? self::NUM : (string) $i;
		}
		return $map;
	}

	/**
	 * Redacta tres o más numerales seguidos, escritos en palabras o como cifras ya marcadas.
	 *
	 * @param string $text Texto con las cifras ya marcadas.
	 */
	private function swap_numeral_runs( string $text ): string {
		$token = '(?:' . self::NUM . '|\b(?:cero|uno|una|dos|tres|cuatro|cinco|seis|siete|ocho|nueve|diez|once|doce|trece|catorce|quince|diecis[eé]is|diecisiete|dieciocho|diecinueve|veinte|veinti\p{L}+|treinta|cuarenta|cincuenta|sesenta|setenta|ochenta|noventa|cien|ciento|\p{L}*cientos|mil)\b)';
		return preg_replace_callback(
			'/' . $token . '(?:[\s,.\-\/]+(?:y\s+)?' . $token . ')*/iu',
			static function ( array $m ) use ( $token ): string {
				return preg_match_all( '/' . $token . '/iu', $m[0] ) >= 3 ? self::NUM : $m[0];
			},
			$text
		) ?? '';
	}

	/**
	 * Redacta palabras con mayúscula inicial que no abren frase ni son vocabulario comercial.
	 *
	 * @param string $text Texto parcialmente redactado.
	 */
	private function redact_capitalized( string $text ): string {
		$vocabulary = array_flip( explode( ' ', self::VOCABULARY ) );
		if ( 1 > preg_match_all( '/\p{L}[\p{L}\'’\-]*/u', $text, $found, PREG_OFFSET_CAPTURE ) ) {
			return $text;
		}
		$tokens = array();
		foreach ( $found[0] as $index => $hit ) {
			$word             = $hit[0];
			$offset           = (int) $hit[1];
			$lower            = strtolower(
				strtr(
					$word,
					array(
						'Á' => 'a',
						'É' => 'e',
						'Í' => 'i',
						'Ó' => 'o',
						'Ú' => 'u',
						'Ñ' => 'n',
					)
				)
			);
			$known            = isset( $vocabulary[ $lower ] );
			$caps             = 1 === preg_match( '/^\p{Lu}{2,}$/u', $word ) && ! $known;
			$cap              = ( 1 === preg_match( '/^\p{Lu}\p{Ll}/u', $word ) && ! $known ) || ( $caps && 1 === preg_match( '/^\p{Lu}{3,}$/u', $word ) );
			$opener           = 1 === preg_match( '/(?:^|[.!?¿¡:;])\s*$/u', substr( $text, 0, $offset ) );
			$comma            = ',' === substr( $text, $offset + strlen( $word ), 1 );
			$tokens[ $index ] = array( $offset, strlen( $word ), $cap, $opener, $comma, $caps );
		}
		$mark = array();
		foreach ( $tokens as $index => $info ) {
			if ( $info[2] && ( ! $info[3] || $info[4] ) ) {
				// Un nombre propio, o uno que abre frase como vocativo («María, quiero…»).
				$mark[ $index ] = true;
			}
			// Dos o más palabras seguidas en mayúsculas, aunque abran la frase, forman un nombre.
			if ( $info[5] && isset( $tokens[ $index + 1 ] ) && $tokens[ $index + 1 ][5] && 1 === preg_match( '/^\s+$/u', substr( $text, $info[0] + $info[1], $tokens[ $index + 1 ][0] - $info[0] - $info[1] ) ) ) {
				$mark[ $index ]     = true;
				$mark[ $index + 1 ] = true;
			}
			if ( $info[2] && ! $info[3] ) {
				// Un nombre al abrir frase, seguido de otro con mayúscula, también se redacta.
				if ( isset( $tokens[ $index - 1 ] ) && $tokens[ $index - 1 ][2] && $tokens[ $index - 1 ][3] && 1 === preg_match( '/^\s+$/u', substr( $text, $tokens[ $index - 1 ][0] + $tokens[ $index - 1 ][1], $info[0] - $tokens[ $index - 1 ][0] - $tokens[ $index - 1 ][1] ) ) ) {
					$mark[ $index - 1 ] = true;
				}
			}
		}
		krsort( $mark );
		foreach ( array_keys( $mark ) as $index ) {
			$text = substr_replace( $text, self::NAME, $tokens[ $index ][0], $tokens[ $index ][1] );
		}
		return $text;
	}

	/**
	 * Convierte las marcas internas en etiquetas legibles y limpia el espaciado.
	 *
	 * @param string $text Texto redactado con marcas internas.
	 */
	private function finish( string $text ): string {
		$text = strtr( $text, $this->safe_map( false ) );
		$text = strtr(
			$text,
			array(
				self::NUM    => '[número]',
				self::EMAIL  => '[correo]',
				self::LINK   => '[enlace]',
				self::USER   => '[usuario]',
				self::ADDR   => '[dirección]',
				self::NAME   => '[nombre]',
				self::HEALTH => '[salud]',
				self::DATA   => '[dato]',
				self::DATE   => '[fecha]',
				self::INSTR  => '[instrucción]',
			)
		);
		$text = preg_replace( '/(\[[^\]]+\])(?:[\s\-\/,.#]*\1)+/u', '$1', $text ) ?? '';
		$text = preg_replace( '/\s+/u', ' ', $text ) ?? '';
		return trim( $text );
	}
}
