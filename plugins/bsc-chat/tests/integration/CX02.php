<?php
/**
 * Salida a asesora siempre disponible (CX02).
 *
 * Primero las reglas puras: qué mensajes piden una persona (con variantes y errores de escritura), cuáles no, qué
 * preguntas piden aclarar si es una persona o un bot, y qué estimación de espera sale con cada combinación de
 * horario y cola. Después, con la base desechable, el camino completo sobre los almacenes reales: la derivación
 * en tres canales conserva lo respondido, no se duplica, y la espera se calcula con filas reales de cola y turnos.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

use BSC\Chat\Application\Assistant\BusinessHours;
use BSC\Chat\Application\Assistant\EscapeHatch;
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Inbox\ConversationState;
use BSC\Chat\Domain\Inbox\Delivery;
use BSC\Chat\Domain\Inbox\Identity;
use BSC\Chat\Domain\Inbox\Message;
use BSC\Chat\Domain\Inbox\Shift;
use BSC\Chat\Ports\ConversationStore;
use BSC\Chat\Ports\ReplyComposer;
use BSC\Chat\Tests\Fakes\FixedClock;

if ( 'cli' !== PHP_SAPI || isset( $_SERVER['REQUEST_METHOD'] ) ) {
	exit( 1 );
}

define( 'ABSPATH', __DIR__ );
spl_autoload_register(
	static function ( string $class ): void {
		$prefix = 'BSC\\Chat\\';
		if ( str_starts_with( $class, $prefix ) && ! str_starts_with( $class, 'BSC\\Chat\\Tests\\' ) ) {
			$file = __DIR__ . '/../../src/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
			if ( is_file( $file ) ) {
				require_once $file;
			}
		}
	}
);
require_once __DIR__ . '/../Fakes/FixedClock.php';

/**
 * Verifica una condición.
 *
 * @param bool   $ok Condición esperada.
 * @param string $message Diagnóstico.
 * @throws RuntimeException Si falla.
 */
function cx02_check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

/**
 * Sustituto del catálogo compilado con las mismas reglas de MarkdownReplies: clave conocida, marcadores permitidos,
 * ninguno sin valor y texto plano. Lee los `.md` fuente; así la prueba no depende de `generated/copy.php`, que
 * regenera el coordinador.
 */
final class Cx02Copy implements ReplyComposer {
	/** Marcadores que hay que registrar en `tools/build-bsc-chat-copy.cjs` y en `MarkdownReplies::MARKERS`. */
	public const MARKERS = array(
		'bot-disclosure' => array(),
		'wait-estimate'  => array( 'ahead', 'minutes', 'day', 'time' ),
	);

	/** Si es verdadero, el catálogo falla: el traspaso debe seguir adelante sin texto. */
	public bool $broken = false;

	/** Textos que sustituyen a los `.md`, por plantilla, para probar que todo texto sale del catálogo. */
	public ?array $override = null;

	/**
	 * Compone un texto.
	 *
	 * @param string                $template Clave.
	 * @param array<string, string> $variables Valores.
	 * @throws InvalidArgumentException Con los mismos códigos que el catálogo real.
	 */
	public function render( string $template, array $variables = array() ): string {
		if ( $this->broken || ! isset( self::MARKERS[ $template ] ) ) {
			throw new InvalidArgumentException( 'unknown_template' );
		}
		$text = $this->override[ $template ] ?? (string) file_get_contents( dirname( __DIR__, 2 ) . '/messages/es_CO/' . $template . '.md' );
		if ( '' === trim( $text ) || str_contains( $text, '<' ) || str_contains( $text, '>' ) || 1 !== preg_match( '//u', $text ) ) {
			throw new InvalidArgumentException( 'invalid_template' );
		}
		$values = array();
		foreach ( $variables as $name => $value ) {
			if ( ! in_array( $name, self::MARKERS[ $template ], true ) || str_contains( $value, '<' ) || str_contains( $value, '>' ) ) {
				throw new InvalidArgumentException( 'invalid_variable' );
			}
			$values[ '{{' . $name . '}}' ] = $value;
		}
		preg_replace_callback(
			'/\{\{([a-z][a-z0-9_]*)\}\}/',
			static function ( array $marker ) use ( $values ): string {
				if ( ! array_key_exists( $marker[0], $values ) ) {
					throw new InvalidArgumentException( 'missing_placeholder' );
				}
				return '';
			},
			$text
		);
		return trim( strtr( $text, $values ) );
	}
}

/**
 * Horario de atención de lunes a viernes, de 8:00 a 18:00 en Bogotá.
 */
function cx02_hours(): BusinessHours {
	$day = array( array( '08:00', '18:00' ) );
	return BusinessHours::from_array( array( 'weekly' => array( 'mon' => $day, 'tue' => $day, 'wed' => $day, 'thu' => $day, 'fri' => $day ) ) );
}

/**
 * Instante UTC.
 *
 * @param string $text Fecha y hora UTC.
 */
function cx02_at( string $text ): DateTimeImmutable {
	return new DateTimeImmutable( $text, new DateTimeZone( 'UTC' ) );
}

/**
 * Asistente sin almacenes: solo para las reglas puras de detección y de texto.
 *
 * @param DateTimeImmutable $now Instante.
 * @param string            $schedule `weekly` (lunes a viernes), `none` (sin horario configurado) o `empty` (sin tramos).
 * @param Cx02Copy|null     $copy Catálogo de ensayo.
 */
function cx02_rules( DateTimeImmutable $now, string $schedule = 'weekly', ?Cx02Copy $copy = null ): EscapeHatch {
	return new EscapeHatch(
		new class() implements ConversationStore {
			public function identity( Identity $identity ): Identity {
				throw new LogicException();
			}
			public function thread( string $identity_id, int $team_id ): Conversation {
				throw new LogicException();
			}
			public function get( string $id, int $team_id ): ?Conversation {
				throw new LogicException();
			}
			public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
				throw new LogicException();
			}
			public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
				throw new LogicException();
			}
			public function messages( string $id, int $team_id, int $after ): array {
				throw new LogicException();
			}
			public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
				throw new LogicException();
			}
			public function read_position( string $id, int $team_id, int $agent_id ): int {
				throw new LogicException();
			}
		},
		new class() implements BSC\Chat\Ports\UnitOfWork {
			public function run( callable $operation ): mixed {
				return $operation();
			}
			public function run_or_join( callable $operation ): mixed {
				return $operation();
			}
		},
		new FixedClock( $now ),
		$copy ?? new Cx02Copy(),
		static fn( Conversation $thread ): ?array => null,
		static fn(): ?BusinessHours => match ( $schedule ) {
			'weekly' => cx02_hours(),
			'empty'  => BusinessHours::from_array( array( 'weekly' => array() ) ),
			default  => null,
		},
		static function ( Conversation $thread ): void {},
		static function ( Conversation $thread ): void {}
	);
}

/**
 * Un texto final no lleva puntos dobles, espacios dobles ni marcadores sin sustituir.
 *
 * @param string $text Texto que sale hacia la clienta.
 */
function cx02_clean( string $text ): void {
	cx02_check( ! str_contains( $text, '..' ) && ! str_contains( $text, '  ' ) && ! str_contains( $text, '{{' ) && $text === trim( $text ) && '' !== $text, "Texto mal formado: {$text}" );
}

/** Detección: peticiones, falsos positivos y preguntas de identidad. */
function cx02_detection(): void {
	$rules = cx02_rules( cx02_at( '2026-12-21T15:00:00' ) );

	$requests = array(
		'asesora',
		'Asesora por favor',
		'ASESORA!!!',
		'humano',
		'persona real',
		'una persona real por favor',
		'quiero hablar con una asesora',
		'Quiero hablar con una ASESORA.',
		'quiero hablar con alguien',
		'quiero hablar con alguien del equipo',
		'necesito un humano',
		'necesito hablar con una asesora de verdad',
		'quiero hablar con un ser humano',
		'quiero hablar con una persona',
		'HABLAR CON UNA PERSONA',
		'pásame con una asesora',
		'pasame con un asesor',
		'me comunicas con una persona?',
		'puedes comunicarme con una persona',
		'quiero que me atienda una persona',
		'quiero ayuda de una persona',
		'atención humana',
		'quiero hablar con mi asesora',
		'ya no quiero hablar con un robot',
		'no quiero hablar con un bot, quiero una persona',
		'no, quiero hablar con una asesora',
		// Errores de escritura.
		'aseora',
		'asesra',
		'asesroa',
		'asesoraaaaa',
		'umano',
		'humno',
		'huamno',
		'persna real',
		'kiero hablar con una asesora',
		'quiero ablar con una asesora',
		'quiero hablr con una asesora',
		'nesecito un humano',
		'quiero hablar con una asesorra',
		'quiero hablar con una persona realll',
		'necesito una persna',
		'quiero hablr con una persna',
	);
	foreach ( $requests as $text ) {
		cx02_check( $rules->is_request( $text ), "Debe ser una petición: {$text}" );
	}

	$not_requests = array(
		'mi asesora de belleza me recomendó el sérum de niacinamida, ¿lo tienen?',
		'quiero una asesoría para armar mi rutina',
		'necesito asesoría de rutina',
		'una persona me atendió muy bien en la tienda',
		'la asesora fue muy amable, gracias',
		'no quiero hablar con una persona, prefiero seguir aquí',
		'no necesito asesora',
		'quiero que mi asesora me recomiende lo mismo',
		'mi mamá es muy humana y me regaló esto',
		'el sérum es para personas de piel sensible',
		'quiero un sérum para piel sensible',
		'hablé con una asesora ayer y me dijo que esperara',
		'ya hablé con una persona y no me resolvió',
		'quiero regalarle algo a una persona',
		'quiero comprar para una persona',
		'quiero hablar con mi hermana',
		'una persona',
		'mi asesora',
		'necesito un producto de cuidado personal',
		'mucha gente me lo recomendó',
		'¿eres una persona?',
		'eres humano',
		'¿hablo con una persona o con un bot?',
		'puedo pagar con tarjeta',
		'hola',
		'',
	);
	foreach ( $not_requests as $text ) {
		cx02_check( ! $rules->is_request( $text ), "No debe ser una petición: {$text}" );
	}

	// Casos del revisor: ante la duda se deriva.
	$wide = array(
		'pásame con alguien', 'quiero que me atienda una persona', 'hay alguien ahí?', 'necesito hablar con alguien de verdad', 'no quiero un robot', 'asesor', 'agente', 'operadora', 'QUIERO HABLAR CON UNA ASESORA',
		'quiero hablar con un humano 🙏', '👋 asesora por favor', 'pasame con una asesora porfa', 'kiero hablar con alguien', 'necesito ayuda de una persona', 'me pueden comunicar con una asesora?', 'comunícame con un asesor',
		'me pasan con un agente', 'quiero hablar con una persona real', 'hablar con un humano', 'con una persona por favor', 'pásame con una asesora real', 'necesito una persona', 'ayúdame con una asesora',
		'no me sirve el bot', 'quiero que me escriba una persona', 'me atiende alguien?', 'hay alguien que me pueda atender?', 'hola hay alguien', 'oiga hay alguien por ahí', 'mejor hablo con una persona',
		'pásame con tu jefe', 'quiero hablar con una asesora de verdad no con un bot', 'necesito un asesor humano ya', 'alguien me puede ayudar?', 'no quiero hablar con una máquina', 'quiero hablar con la dueña',
		'asesoraaaa', 'humano!!!', 'pasame con una persona', 'necesito que me llame una asesora', 'me comunican con una asesora', 'pásame con un ser humano', 'quiero ser atendida por una persona',
		'prefiero hablar con una persona', 'con una persona real', 'por favor una asesora', 'quisiera que me atendiera una asesora', 'quiero hablar con servicio al cliente', 'pásame con un vendedor', 'dame un asesor',
		'no me entiendes, quiero una persona', 'esto es un robot? quiero una persona', 'te pido que me pases con alguien', 'me gustaría hablar con alguien', 'me gustaría que me atienda una persona', 'quiero hablar ya con una asesora',
		'asesora porfis', 'nada de bots, una persona', 'robot', 'gente real', 'no hablo con robots', 'pásame con tu supervisora', 'quiero que me llamen', 'nadie me atiende', 'a s e s o r a', 'ASESORAAAAA', 'atención al cliente', 'soporte humano',
		'quiero hablar con mi asesora de belleza antes de comprar', 'puedo hablar con mi asesora?', 'hola, necesito una asesora ya porfis 🙏',
	);
	foreach ( $wide as $text ) {
		cx02_check( $rules->is_request( $text ), "Debe derivar: {$text}" );
	}
	$narrow = array(
		'mi asesora de belleza me dijo que usara retinol', 'asesoría de rutina', 'quiero una asesoría de rutina', 'persona con piel grasa', 'para una persona mayor', 'humectante', 'deshumidificador',
		'no quiero hablar con nadie', 'no quiero hablar con una persona', 'mi mamá es una persona sensible', 'busco crema para una persona de 50 años', 'tengo piel sensible, qué me recomiendas',
		'la asesora de otra tienda me recomendó esto', 'hablé con una asesora ayer y me dijo que sí', 'ya hablé con alguien y me atendieron bien', 'quiero comprar para una persona', 'cuánto cuesta el serum',
		'agente de ventas', 'la persona que me atendió fue amable', 'gracias, ya me atendieron', 'alguien me recomendó este producto', 'quiero un humectante', 'es humano el equipo?', 'personalizada',
		'la asesora me atendió muy bien, gracias', 'dónde queda la tienda', 'es para una persona con acné', 'mi hermana es asesora de belleza', 'quiero hablar de mi pedido', 'necesito una crema',
		'quiero que me atiendan rápido con el pedido', 'persona', 'alguien', 'hablar', 'no necesito una asesora', 'sin asesora está bien', 'no quiero que me atienda una persona',
		'no necesito hablar con nadie, solo dime el precio', 'no, no quiero una persona, quiero comprar', 'sin hablar con nadie', 'no necesito una persona', 'no quiero hablar con una asesora',
	);
	foreach ( $narrow as $text ) {
		cx02_check( ! $rules->is_request( $text ), "No debe derivar: {$text}" );
	}
	foreach ( array( 'eres real?', 'eres una IA?', 'hablo con una máquina?', 'con quién hablo?', 'eres un bot?', 'eres humana?', 'eres una persona?', 'hablo con una persona?', 'estoy hablando con un robot?', 'sos un bot', 'esto es automático?', 'dime que eres humana', 'dime que eres una persona', 'eres una asesora?', 'tú eres real?', 'con quien estoy hablando', 'hablo con un humano?', 'eres de verdad?', 'eres una asesora real?' ) as $text ) {
		cx02_check( $rules->asks_identity( $text ) && ! $rules->is_request( $text ), "Solo se presenta: {$text}" );
	}
	// Rechazar al bot deriva y además se presenta (el texto de derivación ya lo dice).
	cx02_check( $rules->is_request( 'no hablo con robots' ) && $rules->asks_identity( 'no hablo con robots' ) && 1 === preg_match( '/asistente autom[aá]tico/iu', $rules->handoff_reply() ), 'Rechazo del bot: deriva y se presenta' );

	foreach ( array( '¿eres un bot?', 'eres una persona?', '¿Eres humana?', 'estoy hablando con un robot?', 'hablo con una persona o con un bot', '¿eres real?', 'eres una IA', '¿eres una persona real o un bot?' ) as $text ) {
		cx02_check( $rules->asks_identity( $text ), "Debe ser una pregunta de identidad: {$text}" );
	}
	foreach ( array( 'quiero hablar con una asesora', 'la asesora fue muy amable', 'busco un sérum', 'eres muy amable', '' ) as $text ) {
		cx02_check( ! $rules->asks_identity( $text ), "No es una pregunta de identidad: {$text}" );
	}
	// Una petición explícita gana sobre la pregunta de identidad.
	cx02_check( $rules->is_request( '¿eres una persona real? quiero una asesora' ), 'La petición explícita gana' );
	// Un texto enorme no cuesta de más ni cambia el resultado.
	cx02_check( ! $rules->is_request( str_repeat( 'serum de niacinamida ', 5000 ) ), 'Texto largo sin petición' );
	cx02_check( $rules->is_request( 'quiero hablar con una asesora ' . str_repeat( 'a', 100000 ) ), 'Texto largo con petición al inicio' );
}

/** Textos: presentación y estimación de espera según horario y cola. */
function cx02_estimates(): void {
	$queue = static fn( int $ahead, int $on_duty, ?int $pace ): array => array( 'ahead' => $ahead, 'on_duty' => $on_duty, 'pace_seconds' => $pace );

	// Dentro de horario, con el equipo en turno.
	$open = cx02_rules( cx02_at( '2026-12-21T15:00:00' ) );
	$free = $open->estimate( $queue( 0, 1, 600 ) );
	cx02_check( str_contains( $free, 'en turno' ) && 1 !== preg_match( '/\d/', $free ), "Cola vacía: sin cifras ni tiempo: {$free}" );
	$some = $open->estimate( $queue( 1, 2, 600 ) );
	cx02_check( $some === $free, 'Menos esperas que personas en turno equivale a cola libre' );
	$long = $open->estimate( $queue( 12, 1, 300 ) );
	cx02_check( str_contains( $long, '12 conversaciones' ) && str_contains( $long, '60 minutos' ), "Cola larga: cifra y tiempo calculado: {$long}" );
	$two = $open->estimate( $queue( 3, 1, 420 ) );
	cx02_check( str_contains( $two, '3 conversaciones' ) && str_contains( $two, '25 minutos' ), "Se redondea hacia arriba de a cinco: {$two}" );
	$one = $open->estimate( $queue( 1, 1, 300 ) );
	cx02_check( str_contains( $one, '1 conversación' ) && ! str_contains( $one, 'conversaciones' ) && str_contains( $one, '5 minutos' ), "Singular: {$one}" );
	$split = $open->estimate( $queue( 3, 2, 600 ) );
	cx02_check( str_contains( $split, '10 minutos' ), "Con dos personas en turno la espera se reparte: {$split}" );

	// Tope: por encima de 120 minutos no hay cifra.
	$edge = $open->estimate( $queue( 24, 1, 300 ) );
	cx02_check( str_contains( $edge, '24 conversaciones' ) && str_contains( $edge, '120 minutos' ), "Con 120 minutos aún hay cifra: {$edge}" );
	$over = $open->estimate( $queue( 25, 1, 300 ) );
	cx02_check( 1 !== preg_match( '/\d|minutos/u', $over ) && str_contains( $over, 'varias conversaciones' ) && str_contains( $over, 'en cuanto podamos' ), "Sobre 120 minutos no hay cifra: {$over}" );
	cx02_check( $over === $open->estimate( $queue( 500, 2, 21600 ) ), 'Una cola enorme dice lo mismo' );

	// Sin datos: nunca un tiempo.
	foreach ( array( null, $queue( 5, 1, null ), $queue( 5, 1, 0 ), $queue( 5, 1, 90000 ), array( 'ahead' => -1, 'on_duty' => 1, 'pace_seconds' => 300 ), array( 'ahead' => 'x' ) ) as $unknown ) {
		$text = $open->estimate( $unknown );
		cx02_check( 1 !== preg_match( '/minutos?\b/u', $text ) && str_contains( $text, 'No tengo datos' ), 'Sin datos de cola no se promete tiempo: ' . $text );
	}
	cx02_check( str_contains( $open->estimate( $queue( 5, 1, null ) ), '5 conversaciones' ), 'Con cola pero sin ritmo se dice cuántas hay, sin tiempo' );

	// Nadie en turno dentro del horario: ningún tiempo, aunque haya ritmo medido.
	$nobody = $open->estimate( $queue( 4, 0, 300 ) );
	cx02_check( str_contains( $nobody, 'nadie' ) && 1 !== preg_match( '/\d/', $nobody ), "Nadie en turno: sin tiempo: {$nobody}" );

	// Fuera de horario: cuándo se retoma la atención. Bogotá es UTC-5.
	$cases = array(
		'2026-12-20T15:00:00' => 'mañana a las 8:00 a. m.',  // Domingo 10:00.
		'2026-12-18T23:30:00' => 'el lunes a las 8:00 a. m.', // Viernes 18:30.
		'2026-12-21T10:00:00' => 'hoy a las 8:00 a. m.',     // Lunes 05:00.
		'2026-12-19T15:00:00' => 'el lunes a las 8:00 a. m.', // Sábado.
		'2026-12-22T01:00:00' => 'mañana a las 8:00 a. m.',  // Lunes 20:00.
	);
	foreach ( $cases as $at => $expected ) {
		$text = cx02_rules( cx02_at( $at ) )->estimate( $queue( 12, 1, 300 ) );
		cx02_check( str_contains( $text, 'fuera de horario' ) && str_contains( $text, $expected ), "Fuera de horario ({$at}): se esperaba «{$expected}» en: {$text}" );
		cx02_check( 1 === preg_match( '/^[^\d]*8:00 a\. m\.[^\d]*$/u', $text ), "Fuera de horario no menciona cola ni minutos: {$text}" );
	}
	// Todo texto de espera sale limpio: sin puntos dobles ni marcadores.
	foreach ( array( $free, $long, $two, $one, $split, $nobody, $edge, $over, $open->estimate( null ), $open->estimate( $queue( 5, 1, null ) ) ) as $text ) {
		cx02_clean( $text );
	}
	foreach ( array( '2026-12-20T15:00:00', '2026-12-18T23:30:00', '2026-12-21T10:00:00' ) as $at ) {
		$text = cx02_rules( cx02_at( $at ) )->estimate( null );
		cx02_clean( $text );
		cx02_check( str_ends_with( $text, 'a. m.' ) && ! str_contains( $text, 'm..' ), "La hora cierra con un solo punto: {$text}" );
	}
	// El horario manda sobre el turno: cerrado es cerrado aunque alguien figure en turno.
	cx02_check( str_contains( cx02_rules( cx02_at( '2026-12-20T15:00:00' ) )->estimate( $queue( 0, 3, 60 ) ), 'fuera de horario' ), 'Cerrado manda sobre el turno' );
	// Un horario sin ningún tramo nunca abre: no se inventa una fecha.
	$text = cx02_rules( cx02_at( '2026-12-21T15:00:00' ), 'empty' )->estimate( $queue( 0, 1, 300 ) );
	cx02_check( str_contains( $text, 'fuera de horario' ) && 1 !== preg_match( '/\d|lunes|mañana|hoy/u', $text ), "Sin fecha de regreso no se inventa una: {$text}" );
	// Sin horario configurado y sin datos de cola no se promete nada.
	cx02_check( str_contains( cx02_rules( cx02_at( '2026-12-20T15:00:00' ), 'none' )->estimate( null ), 'No tengo datos' ), 'Sin horario ni cola' );
}

/** Festivos de Colombia: fijos, Ley Emiliani y Semana Santa, y su efecto en «cuándo responderán». */
function cx02_holidays(): void {
	$method = new ReflectionMethod( EscapeHatch::class, 'holidays' );
	$method->setAccessible( true );
	$expect = array(
		2026 => array( '2026-01-01', '2026-01-12', '2026-03-23', '2026-04-02', '2026-04-03', '2026-05-01', '2026-05-18', '2026-06-08', '2026-06-15', '2026-06-29', '2026-07-20', '2026-08-07', '2026-08-17', '2026-10-12', '2026-11-02', '2026-11-16', '2026-12-08', '2026-12-25' ),
		2027 => array( '2027-01-01', '2027-01-11', '2027-03-22', '2027-03-25', '2027-03-26', '2027-05-01', '2027-05-10', '2027-05-31', '2027-06-07', '2027-07-05', '2027-07-20', '2027-08-07', '2027-08-16', '2027-10-18', '2027-11-01', '2027-11-15', '2027-12-08', '2027-12-25' ),
	);
	foreach ( $expect as $year => $dates ) {
		$found = array_keys( $method->invoke( null, $year ) );
		sort( $found );
		cx02_check( $found === $dates, "Festivos {$year}: " . implode( ',', array_diff( $found, $dates ) ) . ' / faltan ' . implode( ',', array_diff( $dates, $found ) ) );
	}
	cx02_check( ! isset( $method->invoke( null, 2026 )['2026-01-06'] ) && ! isset( $method->invoke( null, 2027 )['2027-01-06'] ), 'Reyes se traslada al lunes' );
	// Pascua conocida, de siglos distintos.
	$easter = new ReflectionMethod( EscapeHatch::class, 'easter' );
	$easter->setAccessible( true );
	foreach ( array( 2024 => '2024-03-31', 2025 => '2025-04-20', 2026 => '2026-04-05', 2027 => '2027-03-28', 2038 => '2038-04-25', 2100 => '2100-03-28' ) as $year => $date ) {
		cx02_check( $date === $easter->invoke( null, $year )->format( 'Y-m-d' ), "Pascua {$year}" );
	}
	// El festivo es día sin atención: la apertura salta al siguiente día hábil. Bogotá es UTC-5.
	$cases = array(
		'2026-12-25T15:00:00' => 'el lunes',     // Viernes 25 de diciembre, 10:00, dentro del horario.
		'2026-12-24T23:30:00' => 'el lunes',     // Jueves 18:30; el viernes es festivo.
		'2026-12-31T23:30:00' => 'el lunes',     // Jueves 18:30; el 1 de enero es festivo.
		'2027-01-05T23:30:00' => 'mañana',       // En 2027 el 6 de enero no es festivo.
		'2027-01-08T23:30:00' => 'el martes',    // El lunes 11 es Reyes trasladado.
		'2026-04-01T23:30:00' => 'el lunes',     // Jueves y Viernes Santo.
		'2027-03-24T23:30:00' => 'el lunes',     // Jueves y Viernes Santo de 2027.
		'2026-07-17T23:30:00' => 'el martes',    // El lunes 20 de julio es festivo.
		'2027-07-19T23:30:00' => 'el miércoles', // El martes 20 de julio de 2027.
		'2026-07-20T15:00:00' => 'mañana',       // Lunes festivo, dentro del horario.
	);
	foreach ( $cases as $at => $day ) {
		$text = cx02_rules( cx02_at( $at ) )->estimate( array( 'ahead' => 0, 'on_duty' => 2, 'pace_seconds' => 300 ) );
		cx02_check( str_contains( $text, 'fuera de horario' ) && str_contains( $text, "{$day} a las 8:00 a. m." ), "Festivo ({$at}): se esperaba «{$day}»: {$text}" );
		cx02_clean( $text );
	}
	// Un día hábil normal no se toca.
	cx02_check( str_contains( cx02_rules( cx02_at( '2026-12-21T15:00:00' ) )->estimate( array( 'ahead' => 0, 'on_duty' => 1, 'pace_seconds' => 300 ) ), 'en turno' ), 'Un día hábil sigue abierto' );
	// Sin horario configurado no se inventa un calendario.
	cx02_check( str_contains( cx02_rules( cx02_at( '2026-12-25T15:00:00' ), 'none' )->estimate( null ), 'No tengo datos' ), 'Sin horario no hay festivos' );
}

/** Todo texto sale del catálogo por plantilla: nunca de un modelo. */
function cx02_templates_only(): void {
	$copy           = new Cx02Copy();
	$copy->override = array(
		'bot-disclosure' => "# t\n\n## intro\nSENTINEL-INTRO\n\n## identity\nSENTINEL-IDENTITY\n\n## handoff\nSENTINEL-HANDOFF\n",
		'wait-estimate'  => "# t\n\n## free\nSENTINEL-FREE\n\n## no_time\nSENTINEL-NOTIME\n\n## nobody\nSENTINEL-NOBODY\n\n## long\nSENTINEL-LONG\n\n## queue_many\nSENTINEL-QUEUE {{ahead}}\n\n## queue_one\nSENTINEL-ONE\n\n## estimate\nSENTINEL-EST {{minutes}}\n\n## closed\nSENTINEL-CLOSED {{day}} {{time}}\n\n## closed_unknown\nSENTINEL-NEVER\n\n## today\nH\n\n## tomorrow\nM\n\n## weekdays\nL, Ma, Mi, J, V, S, D\n",
	);
	$rules = cx02_rules( cx02_at( '2026-12-21T15:00:00' ), 'weekly', $copy );
	cx02_check( 'SENTINEL-INTRO' === $rules->intro() && 'SENTINEL-IDENTITY' === $rules->identity_reply() && 'SENTINEL-HANDOFF' === $rules->handoff_reply(), 'Los tres textos de presentación salen del catálogo' );
	$queue = static fn( int $ahead, int $on_duty, ?int $pace ): array => array( 'ahead' => $ahead, 'on_duty' => $on_duty, 'pace_seconds' => $pace );
	cx02_check( 'SENTINEL-FREE' === $rules->estimate( $queue( 0, 1, 300 ) ), 'Cola libre sale de la plantilla' );
	cx02_check( 'SENTINEL-QUEUE 3 SENTINEL-EST 15' === $rules->estimate( $queue( 3, 1, 300 ) ), 'Cola y minutos salen de la plantilla' );
	cx02_check( 'SENTINEL-QUEUE 3 SENTINEL-NOTIME' === $rules->estimate( $queue( 3, 1, null ) ), 'Sin ritmo sale de la plantilla' );
	cx02_check( 'SENTINEL-LONG' === $rules->estimate( $queue( 50, 1, 300 ) ), 'Cola larga sale de la plantilla' );
	cx02_check( 'SENTINEL-NOBODY' === $rules->estimate( $queue( 3, 0, 300 ) ), 'Nadie en turno sale de la plantilla' );
	cx02_check( 'SENTINEL-NOTIME' === $rules->estimate( null ), 'Sin datos sale de la plantilla' );
	cx02_check( 'SENTINEL-CLOSED M 8:00 a. m.' === cx02_rules( cx02_at( '2026-12-20T15:00:00' ), 'weekly', $copy )->estimate( null ), 'Fuera de horario sale de la plantilla' );
	cx02_check( 'SENTINEL-NEVER' === cx02_rules( cx02_at( '2026-12-21T15:00:00' ), 'empty', $copy )->estimate( null ), 'Horario vacío sale de la plantilla' );
	// La clase no recibe ningún puerto de modelo ni lo menciona.
	$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Application/Assistant/EscapeHatch.php' );
	foreach ( array( 'ReplyWriter', 'IntentClassifier', 'ComposeReply', 'DeepSeek', 'GroundingGuard', 'ModelReply' ) as $model ) {
		cx02_check( ! str_contains( $source, $model ), "EscapeHatch no menciona {$model}" );
	}
	foreach ( ( new ReflectionMethod( EscapeHatch::class, '__construct' ) )->getParameters() as $parameter ) {
		$type = (string) $parameter->getType();
		cx02_check( ! str_contains( $type, 'Writer' ) && ! str_contains( $type, 'Classifier' ), 'Ningún parámetro es un modelo: ' . $type );
	}
}

/** Los textos fuente: presentación honesta, sin insistir y con los marcadores registrados. */
function cx02_copy(): void {
	$dir = dirname( __DIR__, 2 ) . '/messages/es_CO/';
	foreach ( array( 'bot-disclosure', 'wait-estimate' ) as $name ) {
		$text = (string) file_get_contents( $dir . $name . '.md' );
		cx02_check( '' !== trim( $text ) && 1 === preg_match( '//u', $text ) && ! str_contains( $text, "\r" ) && ! str_contains( $text, "\0" ), "{$name}: texto válido con finales LF" );
		preg_match_all( '/\{\{([a-z][a-z0-9_]*)\}\}/', $text, $found );
		cx02_check( array() === array_diff( $found[1], Cx02Copy::MARKERS[ $name ] ), "{$name}: solo marcadores registrados" );
		cx02_check( ! str_contains( $text, '<' ) && ! str_contains( $text, '>' ), "{$name}: texto plano" );
		// El asistente nunca dice ser una persona.
		cx02_check( 0 === preg_match( '/(?<!no )(?<!no soy una persona, )\bsoy (?:una |un )?(?:persona|humana|humano|asesora|asesor|real)\b/iu', $text ), "{$name}: no finge ser una persona" );
	}
	$rules = cx02_rules( cx02_at( '2026-12-21T15:00:00' ) );
	foreach ( array( $rules->intro(), $rules->identity_reply(), $rules->handoff_reply() ) as $text ) {
		cx02_check( 1 === preg_match( '/asistente autom[aá]tico/iu', $text ), "Se presenta como asistente automático: {$text}" );
		cx02_check( 0 === preg_match( '/(?<!no )\bsoy (?:una |un )?(?:persona|humana|humano|asesora|asesor)\b/iu', $text ), "No finge ser humano: {$text}" );
		cx02_check( str_contains( $text, 'asesora' ), "Ofrece la salida a una asesora: {$text}" );
	}
	$handoff = $rules->handoff_reply();
	cx02_check( ! str_contains( $handoff, '¿' ) && ! str_contains( $handoff, '?' ) && ! preg_match( '/\bpuedo ayudarte\b|\bseguro\b|\bantes de\b/iu', $handoff ), "La salida no insiste ni retiene: {$handoff}" );
	foreach ( array( 'Infrastructure', 'wpdb', 'wp_remote', 'get_option' ) as $forbidden ) {
		cx02_check( ! str_contains( (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Application/Assistant/EscapeHatch.php' ), $forbidden ), "Application no menciona {$forbidden}" );
	}
}

// ------------------------------------------------------------------ Base desechable.

/** Adaptador CLI de la conexión real, con la parte de wpdb que usan los almacenes. */
final class Cx02Connection {
	public string $last_error = '';

	/**
	 * @param mysqli $connection Conexión aislada.
	 * @param string $prefix Prefijo exclusivo.
	 */
	public function __construct( public mysqli $connection, public string $prefix ) {}

	/** @param string $sql Plantilla. @param string|int ...$args Valores. */
	public function prepare( string $sql, string|int ...$args ): string {
		$i = 0;
		return preg_replace_callback(
			'/%[sd]/',
			function ( array $m ) use ( &$i, $args ): string {
				$v = $args[ $i++ ];
				return '%d' === $m[0] ? (string) (int) $v : "'" . $this->connection->real_escape_string( (string) $v ) . "'";
			},
			$sql
		);
	}

	/** @param string $sql Consulta. */
	public function query( string $sql ): int|bool {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? true : ( true === $r && preg_match( '/^(INSERT|UPDATE|DELETE|REPLACE)/', $sql ) ? $this->connection->affected_rows : $r );
	}

	/** @param string $sql Consulta. @param string $format Formato. @return list<array<string,mixed>> */
	public function get_results( string $sql, string $format = 'ARRAY_A' ): array {
		$r                = $this->connection->query( $sql );
		$this->last_error = $this->connection->error;
		return $r instanceof mysqli_result ? $r->fetch_all( MYSQLI_ASSOC ) : array();
	}

	/** @param string $sql Consulta. @param string $format Formato. @return array<string,mixed>|null */
	public function get_row( string $sql, string $format = 'ARRAY_A' ): ?array {
		$rows = $this->get_results( $sql, $format );
		return $rows[0] ?? null;
	}

	/** @param string $sql Consulta. */
	public function get_var( string $sql ): ?string {
		$r = $this->get_results( $sql );
		return isset( $r[0] ) ? (string) reset( $r[0] ) : null;
	}
}

/** Decorador del historial real: tras la lectura número N, otra conexión deriva el hilo por su cuenta. */
final class Cx02Racing implements ConversationStore {
	/** Lecturas hechas. */
	public int $gets = 0;
	/** Tras qué lectura se ejecuta la carrera, o cero si ninguna. */
	public int $after = 0;
	/** Acción de la otra conexión. */
	public ?Closure $race = null;

	public function __construct( private ConversationStore $inner ) {}
	public function identity( Identity $identity ): Identity {
		return $this->inner->identity( $identity );
	}
	public function thread( string $identity_id, int $team_id ): Conversation {
		return $this->inner->thread( $identity_id, $team_id );
	}
	public function get( string $id, int $team_id ): ?Conversation {
		$found = $this->inner->get( $id, $team_id );
		++$this->gets;
		if ( $this->after === $this->gets && null !== $this->race ) {
			( $this->race )( $id );
		}
		return $found;
	}
	public function save( Conversation $thread, int $expected, ?int $actor_id = null ): void {
		$this->inner->save( $thread, $expected, $actor_id );
	}
	public function append( string $id, int $team_id, Message $message, int $expected ): Conversation {
		return $this->inner->append( $id, $team_id, $message, $expected );
	}
	public function messages( string $id, int $team_id, int $after ): array {
		return $this->inner->messages( $id, $team_id, $after );
	}
	public function mark_read( string $id, int $team_id, int $agent_id, int $sequence ): void {
		$this->inner->mark_read( $id, $team_id, $agent_id, $sequence );
	}
	public function read_position( string $id, int $team_id, int $agent_id ): int {
		return $this->inner->read_position( $id, $team_id, $agent_id );
	}
}

/**
 * Camino completo sobre MySQL desechable.
 */
function cx02_database(): void {
	$host = getenv( 'BSC_CHAT_TEST_DB_HOST' ) ?: '';
	$name = getenv( 'BSC_CHAT_TEST_DB_NAME' ) ?: '';
	$user = getenv( 'BSC_CHAT_TEST_DB_USER' ) ?: '';
	$pass = getenv( 'BSC_CHAT_TEST_DB_PASSWORD' );
	if ( '1' !== getenv( 'BSC_CHAT_TEST_DB_DISPOSABLE' ) || ! preg_match( '/^127\.0\.0\.1:([1-9][0-9]{3,4})$/D', $host, $endpoint )
		|| ! preg_match( '/^bsc_chat_test_[a-z0-9_]+$/D', $name ) || '' === $user || 'root' === strtolower( $user ) || false === $pass || '' === $pass ) {
		echo "CX02 SALTADO MySQL: sin la configuración de base desechable.\n";
		return;
	}
	define( 'ARRAY_A', 'ARRAY_A' );
	class_alias( Cx02Connection::class, 'wpdb' );
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( mixed $data, int $flags = 0, int $depth = 512 ): string|false {
			return json_encode( $data, $flags, $depth );
		}
	}
	mysqli_report( MYSQLI_REPORT_OFF );
	$link = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	cx02_check( $link instanceof mysqli, 'No se pudo conectar a la base desechable.' );
	$other = mysqli_connect( '127.0.0.1', $user, $pass, $name, (int) $endpoint[1] );
	cx02_check( $other instanceof mysqli, 'Segunda conexión.' );
	$prefix  = 't' . bin2hex( random_bytes( 5 ) ) . '_';
	$db      = new Cx02Connection( $link, $prefix );
	$created = array();
	try {
		foreach ( array( '001_tables' => array( 'identities', 'threads', 'messages', 'reads', 'changes' ), '010_team' => array( 'team_shifts' ), '011_inbox_tools' => array( 'snoozes' ) ) as $file => $only ) {
			$templates = require dirname( __DIR__, 2 ) . '/migrations/' . $file . '.php';
			foreach ( $only as $table ) {
				$sql = str_replace( array( '{prefix}', '{charset}', '{collate}' ), array( $prefix, 'utf8mb4', 'utf8mb4_unicode_520_ci' ), $templates[ $table ] );
				cx02_check( true === $link->query( $sql ), "Instalar {$table}: " . $link->error );
				$created[ $table ] = $prefix . 'bsc_chat_' . $table;
			}
		}
		$work   = new BSC\Chat\Infrastructure\Db\UnitOfWork( $db );
		$audit  = new BSC\Chat\Infrastructure\Db\AuditStore( $db, $work );
		$crypto = new BSC\Chat\Infrastructure\Security\Encryption( 'v1', array( 'v1' => str_repeat( 'e', 32 ) ), str_repeat( 'h', 32 ) );
		$chat   = new BSC\Chat\Infrastructure\Db\ChatStore( $db, $work, $crypto, $audit );
		$team   = new BSC\Chat\Infrastructure\Db\TeamStore( $db );
		$tools  = new BSC\Chat\Infrastructure\Db\InboxToolsStore( $db );
		$racing = new Cx02Racing( $chat );
		$copy   = new Cx02Copy();
		$clock  = new FixedClock( cx02_at( '2026-12-21T15:00:00' ) ); // Lunes 10:00 en Bogotá.

		$state = (object) array(
			'pace'    => 300,
			'down'    => false,
			'hours'   => true,
			'notices' => array(),
			'queued'  => array(),
		);
		/** Cola real: esperas sin pospuestos, de las filas de la base, y personas en turno según sus horarios. */
		$queue = static function ( Conversation $thread ) use ( $tools, $team, $clock, $state ): ?array {
			if ( $state->down ) {
				throw new RuntimeException( 'cola no disponible' );
			}
			$now = $clock->now();
			$on  = count( array_filter( $team->shifts( $thread->team_id ), static fn( Shift $shift ): bool => $shift->on_duty( $now ) ) );
			$att = $tools->attention( $thread->team_id, $now->getTimestamp() );
			return array( 'ahead' => $att['waiting'], 'on_duty' => $on, 'pace_seconds' => $state->pace );
		};
		$hatch = new EscapeHatch(
			$racing,
			$work,
			$clock,
			$copy,
			$queue,
			static fn(): ?BusinessHours => $state->hours ? cx02_hours() : null,
			static function ( Conversation $thread ) use ( $state ): void {
				$state->queued[] = $thread->id;
			},
			static function ( Conversation $thread ) use ( $state ): void {
				$state->notices[] = $thread->id;
			}
		);

		$hex      = static fn( int $n ): string => sprintf( '00000000-0000-4000-9000-%012d', $n );
		$seq      = 0;
		$identity = static function ( string $channel ) use ( $chat, &$seq ): Identity {
			++$seq;
			return $chat->identity( new Identity( $channel, 'cuenta', 'persona-' . $seq ) );
		};
		/** Agrega esperas ajenas del equipo directamente en la tabla. */
		$seed = static function ( int $team_id, int $count ) use ( $link, $created, $hex, &$seq ): void {
			for ( $i = 0; $i < $count; $i++ ) {
				++$seq;
				$id = $hex( $seq );
				cx02_check( true === $link->query( "INSERT INTO `{$created['identities']}` (id,channel,account_key,subject_key,profile_cipher,created_at) VALUES ('{$id}','whatsapp',UNHEX(REPEAT('0a',16)),UNHEX(LPAD(HEX({$seq}),32,'0')),'x','2026-01-01 00:00:00.000000')" ), 'Identidad ajena: ' . $link->error );
				cx02_check( true === $link->query( "INSERT INTO `{$created['threads']}` (id,identity_id,team_id,state,owner_id,reason,waiting_since,last_activity_at) VALUES ('{$id}','{$id}',{$team_id},'waiting',NULL,'needs_human','2026-12-21 14:00:00.000000','2026-12-21 14:00:00.000000')" ), 'Espera ajena: ' . $link->error );
			}
		};
		$on_duty = static function ( int $team_id, int $people, bool $available = true ) use ( $team ): void {
			for ( $p = 1; $p <= $people; $p++ ) {
				$team->save_shift( $team_id, Shift::from_strings( 20 + $p, 'America/Bogota', array( '1 08:00-18:00', '2 08:00-18:00' ), $available ), 1, 1800000000 );
			}
		};
		/** Hilo nuevo con lo que ya se respondió en una asesoría de rutina. */
		$routine = static function ( string $channel, int $team_id ) use ( $chat, $identity ): Conversation {
			$thread = $chat->thread( $identity( $channel )->id, $team_id );
			$thread = $chat->append( $thread->id, $team_id, new Message( 1, 'customer', 'text', 'Quiero armar mi rutina', Delivery::Received ), $thread->version );
			$thread = $chat->append( $thread->id, $team_id, new Message( 2, 'bot', 'text', '¿Qué tipo de piel tienes?', Delivery::Sent ), $thread->version );
			return $chat->append( $thread->id, $team_id, new Message( 3, 'customer', 'text', 'Piel mixta con brillo en la zona T', Delivery::Received ), $thread->version );
		};
		$bodies = static fn( array $messages ): array => array_map( static fn( Message $m ): string => $m->author . ':' . $m->body, $messages );

		// 1. Petición explícita a mitad de la asesoría, en cada canal: deriva, conserva lo respondido y avisa una vez.
		$on_duty( 101, 1 );
		foreach ( array( 'whatsapp', 'instagram', 'web' ) as $channel ) {
			$thread = $routine( $channel, 101 );
			$before = $bodies( $chat->messages( $thread->id, 101, 0 ) );
			$notes  = count( $state->notices );
			$jobs   = count( $state->queued );
			$out    = $hatch->handle( $thread->id, 101, $thread->generation, $thread->version, 'quiero hablar con alguien' );
			cx02_check( 'handoff' === $out['action'] && is_string( $out['reply'] ), "{$channel}: deriva" );
			$now = $chat->get( $thread->id, 101 );
			cx02_check( null !== $now && ConversationState::Waiting === $now->state && 'customer_request' === $now->reason && null !== $now->waiting_since, "{$channel}: el hilo queda en espera" );
			$after = $bodies( $chat->messages( $thread->id, 101, 0 ) );
			cx02_check( array_slice( $after, 0, 3 ) === $before && 4 === count( $after ), "{$channel}: lo respondido se conserva y se agrega un solo mensaje" );
			cx02_check( $thread->sequence_no + 1 === $now->sequence_no, "{$channel}: la secuencia avanza un lugar" );
			$sent = $chat->messages( $thread->id, 101, 3 );
			cx02_check( 1 === count( $sent ) && 'bot' === $sent[0]->author && Delivery::Pending === $sent[0]->delivery && $out['reply'] === $sent[0]->body, "{$channel}: el mensaje del bot queda pendiente de envío" );
			cx02_check( 1 === preg_match( '/asistente autom[aá]tico/iu', $out['reply'] ) && str_contains( $out['reply'], 'asesora' ), "{$channel}: se presenta como asistente y ofrece la asesora" );
			cx02_check( count( $state->notices ) === $notes + 1 && $state->notices[ $notes ] === $thread->id, "{$channel}: avisa al equipo una vez" );
			cx02_check( count( $state->queued ) === $jobs + 1 && $state->queued[ $jobs ] === $thread->id, "{$channel}: encola el mensaje una vez" );
			// 2. Pedirlo otra vez, con otras palabras o con errores de escritura, no duplica nada.
			foreach ( array( 'quiero hablar con alguien', 'asesora!!', 'kiero ablar con un umano' ) as $again ) {
				$twice = $hatch->handle( $thread->id, 101, $thread->generation, $thread->version, $again );
				cx02_check( 'duplicate' === $twice['action'] && null === $twice['reply'], "{$channel}: «{$again}» no duplica" );
			}
			cx02_check( 4 === count( $chat->messages( $thread->id, 101, 0 ) ) && count( $state->notices ) === $notes + 1 && count( $state->queued ) === $jobs + 1, "{$channel}: ni mensaje, ni aviso, ni envío nuevos" );
			$final = $chat->get( $thread->id, 101 );
			cx02_check( null !== $final && $final->version === $now->version && $final->generation === $now->generation, "{$channel}: el hilo no vuelve a cambiar" );
		}

		// 3. Falsos positivos y mensajes sin relación: no tocan el hilo ni el catálogo.
		$thread = $routine( 'whatsapp', 102 );
		$notes  = count( $state->notices );
		foreach ( array( 'mi asesora de belleza me recomendó el sérum de niacinamida, ¿lo tienen?', 'quiero una asesoría para mi rutina', 'no quiero hablar con una persona', 'hola' ) as $text ) {
			$out = $hatch->handle( $thread->id, 102, $thread->generation, $thread->version, $text );
			cx02_check( 'none' === $out['action'] && null === $out['reply'], "Sin petición: {$text}" );
		}
		$same = $chat->get( $thread->id, 102 );
		cx02_check( null !== $same && ConversationState::Bot === $same->state && $same->version === $thread->version && 3 === count( $chat->messages( $thread->id, 102, 0 ) ) && count( $state->notices ) === $notes, 'Un falso positivo no deriva ni escribe' );

		// 4. Pregunta de identidad: responde que es un asistente automático, sin derivar.
		$out = $hatch->handle( $thread->id, 102, $thread->generation, $thread->version, '¿eres una persona o un bot?' );
		cx02_check( 'identity' === $out['action'] && 1 === preg_match( '/asistente autom[aá]tico/iu', (string) $out['reply'] ) && 0 === preg_match( '/(?<!no )\bsoy (?:una )?(?:persona|humana|asesora)\b/iu', (string) $out['reply'] ), 'El bot no finge ser humano' );
		$same = $chat->get( $thread->id, 102 );
		cx02_check( null !== $same && ConversationState::Bot === $same->state && 4 === count( $chat->messages( $thread->id, 102, 0 ) ) && count( $state->notices ) === $notes, 'Responder la identidad no deriva' );

		// 5. Una persona ya lleva el hilo, o una respuesta calculada con una versión vieja: no se responde.
		$taken = $routine( 'web', 103 );
		cx02_check( true === $other->query( "UPDATE `{$created['threads']}` SET state='human', owner_id=21, waiting_since=NULL, reason=NULL, version=version+1, generation=generation+1 WHERE id='{$taken->id}'" ), 'Tomar a mano' );
		$out = $hatch->handle( $taken->id, 103, $taken->generation, $taken->version, 'quiero hablar con una asesora' );
		cx02_check( 'human' === $out['action'] && null === $out['reply'] && 3 === count( $chat->messages( $taken->id, 103, 0 ) ), 'Con una persona al frente no se escribe' );
		$stale = $routine( 'web', 104 );
		$out   = $hatch->handle( $stale->id, 104, $stale->generation, $stale->version - 1, 'quiero hablar con una asesora' );
		cx02_check( 'discarded' === $out['action'] && ConversationState::Bot === $chat->get( $stale->id, 104 )?->state, 'Una revisión vieja se descarta' );
		cx02_check( 'discarded' === $hatch->handle( $hex( 99999 ), 104, 1, 1, 'asesora' )['action'], 'Hilo inexistente' );

		// 6. Carreras reales: otra conexión deriva el mismo hilo en medio del turno. Sin duplicados en ningún punto.
		foreach ( array( 1, 2 ) as $point ) {
			$race = $routine( 'instagram', 104 + $point );
			$notes = count( $state->notices );
			$racing->gets  = 0;
			$racing->after = $point;
			$racing->race  = static function ( string $id ) use ( $other, $created ): void {
				$other->query( "UPDATE `{$created['threads']}` SET state='waiting', reason='needs_human', waiting_since=UTC_TIMESTAMP(6), version=version+1, generation=generation+1 WHERE id='{$id}'" );
			};
			$out = $hatch->handle( $race->id, 104 + $point, $race->generation, $race->version, 'quiero una asesora' );
			$racing->after = 0;
			cx02_check( 'duplicate' === $out['action'], "Carrera en la lectura {$point}: " . $out['action'] );
			cx02_check( 3 === count( $chat->messages( $race->id, 104 + $point, 0 ) ) && count( $state->notices ) === $notes, "Carrera en la lectura {$point}: ni mensaje ni aviso de más" );
			// Sin bloqueos pendientes: otra conexión escribe el hilo sin esperar.
			$other->query( 'SET SESSION innodb_lock_wait_timeout=2' );
			cx02_check( true === $other->query( "UPDATE `{$created['threads']}` SET last_activity_at=UTC_TIMESTAMP(6) WHERE id='{$race->id}'" ), "Carrera {$point}: sin transacción abierta: " . $other->error );
		}

		// 7. Espera con datos reales. Cada caso usa su propio equipo para no mezclar colas.
		$cases = array(
			array( 'team' => 201, 'people' => 1, 'seed' => 0, 'pace' => 300, 'expect' => array( 'en turno' ), 'forbid' => '/\d|minutos/u' ),
			array( 'team' => 202, 'people' => 1, 'seed' => 12, 'pace' => 300, 'expect' => array( '12 conversaciones', '60 minutos' ), 'forbid' => null ),
			array( 'team' => 203, 'people' => 2, 'seed' => 3, 'pace' => 600, 'expect' => array( '3 conversaciones', '10 minutos' ), 'forbid' => null ),
			array( 'team' => 204, 'people' => 1, 'seed' => 4, 'pace' => null, 'expect' => array( '4 conversaciones', 'No tengo datos' ), 'forbid' => '/minutos/u' ),
			array( 'team' => 205, 'people' => 0, 'seed' => 4, 'pace' => 300, 'expect' => array( 'nadie' ), 'forbid' => '/\d|minutos/u' ),
		);
		foreach ( $cases as $case ) {
			$state->pace = $case['pace'];
			$on_duty( $case['team'], $case['people'] );
			$seed( $case['team'], $case['seed'] );
			$thread = $routine( 'whatsapp', $case['team'] );
			$out    = $hatch->handle( $thread->id, $case['team'], $thread->generation, $thread->version, 'necesito hablar con una persona' );
			cx02_check( 'handoff' === $out['action'], "Equipo {$case['team']}: deriva" );
			foreach ( $case['expect'] as $needle ) {
				cx02_check( str_contains( (string) $out['reply'], $needle ), "Equipo {$case['team']}: debe decir «{$needle}»: " . $out['reply'] );
			}
			if ( null !== $case['forbid'] ) {
				cx02_check( 0 === preg_match( $case['forbid'], (string) $out['reply'] ), "Equipo {$case['team']}: no promete tiempo: " . $out['reply'] );
			}
			cx02_check( 1 === preg_match( '/asistente autom[aá]tico/iu', (string) $out['reply'] ), "Equipo {$case['team']}: se presenta" );
			cx02_clean( (string) $out['reply'] );
		}
		// Un pospuesto no cuenta como espera: la cola sale de la base real, no de un número fijo.
		$team_id = 206;
		$on_duty( $team_id, 1 );
		$seed( $team_id, 2 );
		$snoozed = $link->query( "SELECT id FROM `{$created['threads']}` WHERE team_id={$team_id} ORDER BY id LIMIT 1" )->fetch_row()[0];
		cx02_check( true === $link->query( "INSERT INTO `{$created['snoozes']}` (thread_id,team_id,until_at,actor_id,created_at) VALUES ('{$snoozed}',{$team_id}," . ( $clock->now()->getTimestamp() + 3600 ) . ',1,1)' ), 'Posponer: ' . $link->error );
		$thread = $routine( 'web', $team_id );
		$out    = $hatch->handle( $thread->id, $team_id, $thread->generation, $thread->version, 'asesora' );
		cx02_check( 'handoff' === $out['action'] && str_contains( (string) $out['reply'], '1 conversación' ) && ! str_contains( (string) $out['reply'], '2 conversaciones' ), 'Los pospuestos no cuentan: ' . $out['reply'] );

		// 8. Sin datos de cola: la derivación sigue y no se promete tiempo.
		$state->down = true;
		$state->pace = 300;
		$on_duty( 207, 1 );
		$thread = $routine( 'web', 207 );
		$out    = $hatch->handle( $thread->id, 207, $thread->generation, $thread->version, 'quiero hablar con una asesora' );
		cx02_check( 'handoff' === $out['action'] && str_contains( (string) $out['reply'], 'No tengo datos' ) && 0 === preg_match( '/\d|minutos/u', (string) $out['reply'] ), 'Sin datos de cola no se promete tiempo: ' . $out['reply'] );
		cx02_check( ConversationState::Waiting === $chat->get( $thread->id, 207 )?->state, 'Sin datos de cola igual deriva' );
		$state->down = false;

		// 9. Fuera de horario: el mensaje dice cuándo se retoma la atención, aunque haya cola y ritmo medido.
		$on_duty( 208, 2 );
		$seed( 208, 6 );
		foreach ( array( '2026-12-20T15:00:00' => 'mañana a las 8:00 a. m.', '2026-12-18T23:30:00' => 'el lunes a las 8:00 a. m.', '2026-12-21T10:00:00' => 'hoy a las 8:00 a. m.' ) as $at => $expected ) {
			$clock->set( cx02_at( $at ) );
			$thread = $routine( 'instagram', 208 );
			$out    = $hatch->handle( $thread->id, 208, $thread->generation, $thread->version, 'quiero hablar con alguien' );
			cx02_check( 'handoff' === $out['action'] && str_contains( (string) $out['reply'], 'fuera de horario' ) && str_contains( (string) $out['reply'], $expected ), "Fuera de horario ({$at}): " . $out['reply'] );
			cx02_check( 0 === preg_match( '/conversaciones|minutos/u', (string) $out['reply'] ), 'Fuera de horario no habla de cola: ' . $out['reply'] );
			cx02_clean( (string) $out['reply'] );
			cx02_check( ConversationState::Waiting === $chat->get( $thread->id, 208 )?->state, 'Fuera de horario también deriva: queda en espera para cuando abran' );
		}
		$clock->set( cx02_at( '2026-12-21T15:00:00' ) );

		// 10. El catálogo roto no impide la salida: deriva sin texto y avisa al equipo.
		$copy->broken = true;
		$notes        = count( $state->notices );
		$jobs         = count( $state->queued );
		$on_duty( 209, 1 );
		$thread = $routine( 'web', 209 );
		$out    = $hatch->handle( $thread->id, 209, $thread->generation, $thread->version, 'quiero hablar con una asesora' );
		cx02_check( 'handoff' === $out['action'] && null === $out['reply'] && ConversationState::Waiting === $chat->get( $thread->id, 209 )?->state, 'Sin catálogo igual deriva' );
		cx02_check( 3 === count( $chat->messages( $thread->id, 209, 0 ) ) && count( $state->notices ) === $notes + 1 && count( $state->queued ) === $jobs, 'Sin catálogo: sin mensaje, con aviso' );
		$copy->broken = false;

		// 10b. El texto que llega a la clienta sale por plantilla, también por la ruta completa.
		$copy->override = array(
			'bot-disclosure' => "## handoff\nSENTINEL-HANDOFF\n",
			'wait-estimate'  => "## free\nSENTINEL-FREE\n",
		);
		$on_duty( 210, 1 );
		$sentinel = $routine( 'web', 210 );
		$out      = $hatch->handle( $sentinel->id, 210, $sentinel->generation, $sentinel->version, 'asesora' );
		cx02_check( 'SENTINEL-HANDOFF SENTINEL-FREE' === $out['reply'] && 'SENTINEL-HANDOFF SENTINEL-FREE' === $chat->messages( $sentinel->id, 210, 3 )[0]->body, 'El mensaje guardado es exactamente el de las plantillas' );
		$copy->override = null;

		// 11. El reloj y la zona no alteran lo ya guardado: la espera arranca con el reloj inyectado.
		$stamp = $link->query( "SELECT waiting_since FROM `{$created['threads']}` WHERE id='{$thread->id}'" )->fetch_row()[0];
		cx02_check( '2026-12-21 15:00:00.000000' === $stamp, 'La espera arranca en el instante del reloj: ' . $stamp );
	} finally {
		foreach ( $created as $table ) {
			$link->query( "DROP TABLE IF EXISTS `{$table}`" );
		}
	}
	$left = $link->query( "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND LEFT(TABLE_NAME,CHAR_LENGTH('{$prefix}'))='{$prefix}'" );
	cx02_check( $left instanceof mysqli_result && '0' === (string) $left->fetch_row()[0], 'Sin residuos en la base.' );
}

cx02_copy();
cx02_detection();
cx02_estimates();
cx02_holidays();
cx02_templates_only();
cx02_database();
echo "CX02 OK petición en cualquier canal, errores de escritura, falsos positivos, identidad, espera real, fuera de horario y sin duplicados.\n";
