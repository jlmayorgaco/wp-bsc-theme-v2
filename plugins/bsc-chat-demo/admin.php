<?php
/** Controles de administración del demo, protegidos por permisos y nonce. */

namespace BSC\Chat_Demo;

defined( 'ABSPATH' ) || exit;

final class Admin {
	private const PAGE = 'bsc-chat-demo';
	private const ACTION = 'bsc_chat_demo';
	private const CAPABILITY = 'manage_options';

	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ), 32 );
		add_action( 'admin_post_' . self::ACTION, array( self::class, 'post' ) );
	}

	public static function menu(): void {
		// Prototipo local: sin menú padre para no duplicar la entrada «Chat BSC» del lateral (ADM21).
		$hook = add_submenu_page( '', 'Conversaciones BSC (prototipo)', 'Conversaciones', self::CAPABILITY, self::PAGE, array( self::class, 'render' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'assets' ) );
		}
	}

	public static function assets(): void {
		wp_enqueue_style(
			'bsc-chat-demo',
			get_template_directory_uri() . '/plugins/bsc-chat-demo/admin.css',
			array(),
			bsc_get_asset_version( 'plugins/bsc-chat-demo/admin.css' )
		);
	}

	private static function url( array $query = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $query, admin_url( 'admin.php' ) );
	}

	private static function form_fields( string $operation, string $id = '' ): void {
		wp_nonce_field( self::ACTION . '_' . $operation . '_' . $id, '_bsc_chat_nonce', false );
		?>
		<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>">
		<input type="hidden" name="operation" value="<?php echo esc_attr( $operation ); ?>">
		<input type="hidden" name="thread" value="<?php echo esc_attr( $id ); ?>">
		<?php
	}

	public static function post(): void {
		self::require_access();
		// The two routing inputs select the nonce to verify before any mutation.
		// phpcs:disable WordPress.Security.NonceVerification.Missing
		$operation = sanitize_key( self::posted( 'operation' ) );
		$id        = sanitize_key( self::posted( 'thread' ) );
		// phpcs:enable WordPress.Security.NonceVerification.Missing
		check_admin_referer( self::ACTION . '_' . $operation . '_' . $id, '_bsc_chat_nonce' );
		if ( 'settings' === $operation ) {
			$status = self::save_settings();
			wp_safe_redirect( self::url( array( 'view' => 'settings', 'notice' => $status ) ), 303 );
			exit;
		}
		$result = Inbox::mutate(
			$operation,
			$id,
			array(
				'channel' => sanitize_key( self::posted( 'channel' ) ),
				'name'    => mb_substr( sanitize_text_field( self::posted( 'name' ) ), 0, 70, 'UTF-8' ),
				'message' => mb_substr( sanitize_textarea_field( self::posted( 'message' ) ), 0, 1200, 'UTF-8' ),
			)
		);
		$query = is_wp_error( $result )
			? array( 'thread' => $id, 'error' => rawurlencode( $result->get_error_message() ) )
			: array( 'thread' => $result );
		wp_safe_redirect( self::url( $query ) . '#bsc-chat-thread', 303 );
		exit;
	}

	private static function save_settings(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified in post().
		$topics = isset( $_POST['topics'] ) && is_array( $_POST['topics'] ) ? wp_unslash( $_POST['topics'] ) : array();
		$settings = array(
			'topics'   => array_values( array_intersect( array_keys( Assistant::TOPICS ), array_filter( $topics, 'is_string' ) ) ),
			'use_luna' => Assistant::has_model_key() && '1' === self::posted( 'use_luna' ),
			'prompt'   => mb_substr( sanitize_textarea_field( self::posted( 'prompt' ) ), 0, 1800, 'UTF-8' ),
		);
		foreach ( array( 'greeting', 'method', 'policies', 'promotion', 'handoff' ) as $field ) {
			$settings[ $field ] = mb_substr( sanitize_textarea_field( self::posted( $field ) ), 0, 650, 'UTF-8' );
		}
		if ( '' === $settings['greeting'] || '' === $settings['handoff'] ) {
			return 'empty';
		}
		if ( update_option( Assistant::SETTINGS, $settings, false ) || $settings === get_option( Assistant::SETTINGS ) ) {
			return 'saved';
		}
		return 'failed';
	}

	private static function posted( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Routing and field values are sanitized by the caller.
		return isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? wp_unslash( $_POST[ $key ] ) : '';
	}

	private static function get( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation parameters.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	private static function require_access(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'Tu cuenta no tiene acceso a las conversaciones.', '', array( 'response' => 403 ) );
		}
	}

	public static function render(): void {
		self::require_access();
		$config = 'settings' === self::get( 'view' );
		$settings = Assistant::settings();
		$threads = Inbox::threads();
		$notice = self::get( 'notice' );
		$error = self::get( 'error' );
		?>
		<div class="wrap bsc-chat">
			<header class="bsc-chat-heading">
				<div>
					<h1>Conversaciones</h1>
					<p>Bandeja de WhatsApp e Instagram de Bubble Skin Care.</p>
				</div>
				<span class="bsc-chat-mode"><span></span> Modo demo</span>
			</header>
			<hr class="wp-header-end">
			<nav class="bsc-chat-tabs" aria-label="Panel de conversaciones">
				<a href="<?php echo esc_url( self::url() ); ?>" <?php echo $config ? '' : 'aria-current="page"'; ?>>Bandeja</a>
				<a href="<?php echo esc_url( self::url( array( 'view' => 'settings' ) ) ); ?>" <?php echo $config ? 'aria-current="page"' : ''; ?>>Configurar el bot</a>
			</nav>
			<?php if ( '' !== $error || in_array( $notice, array( 'empty', 'failed' ), true ) ) : ?>
				<p class="bsc-chat-alert bsc-chat-alert-error" role="alert"><?php echo esc_html( $error ?: ( 'empty' === $notice ? 'Completa el saludo y el mensaje de derivación.' : 'No se pudo guardar la configuración.' ) ); ?></p>
			<?php elseif ( 'saved' === $notice ) : ?>
				<p class="bsc-chat-alert" role="status">Configuración guardada.</p>
			<?php endif; ?>
			<?php if ( $config ) : ?>
				<?php self::render_settings( $settings ); ?>
			<?php else : ?>
				<?php self::render_inbox( $threads ); ?>
			<?php endif; ?>
		</div>
		<?php
	}

	private static function render_inbox( array $threads ): void {
		$channel = self::get( 'channel' );
		$status  = self::get( 'status' );
		if ( ! isset( Inbox::CHANNELS[ $channel ] ) ) {
			$channel = '';
		}
		if ( ! isset( Inbox::STATUSES[ $status ] ) ) {
			$status = '';
		}
		$channel_threads = '' === $channel ? $threads : array_filter( $threads, static fn( $thread ) => $channel === $thread['channel'] );
		$counts          = array_count_values( array_column( $channel_threads, 'status' ) );
		$filtered        = '' === $status ? $channel_threads : array_filter( $channel_threads, static fn( $thread ) => $status === $thread['status'] );
		uasort( $filtered, static fn( $left, $right ) => $right['updated'] <=> $left['updated'] );
		$filters = array_filter( array( 'channel' => $channel, 'status' => $status ) );
		$id      = self::get( 'thread' );
		$id      = isset( $filtered[ $id ] ) ? $id : array_key_first( $filtered );
		?>
		<div class="bsc-chat-metrics">
			<?php foreach ( array( '' => 'Conversaciones', 'waiting' => 'Requieren atención', 'bot' => 'Con el bot', 'human' => 'Con el equipo' ) as $key => $label ) : ?>
				<a class="bsc-chat-metric" href="<?php echo esc_url( self::url( array_filter( array( 'channel' => $channel, 'status' => $key ) ) ) ); ?>" <?php echo $key === $status ? 'aria-current="true"' : ''; ?>>
					<span><?php echo esc_html( $label ); ?></span>
					<strong><?php echo esc_html( '' === $key ? count( $channel_threads ) : ( $counts[ $key ] ?? 0 ) ); ?></strong>
				</a>
			<?php endforeach; ?>
		</div>
		<div class="bsc-chat-layout">
			<section class="bsc-chat-panel bsc-chat-inbox" aria-label="Bandeja">
				<div class="bsc-chat-panel-head">
					<h2>Bandeja</h2>
					<nav class="bsc-chat-channels" aria-label="Filtrar por canal">
						<?php foreach ( array( '' => 'Todos' ) + Inbox::CHANNELS as $key => $label ) : ?>
							<a href="<?php echo esc_url( self::url( array_filter( array( 'channel' => $key, 'status' => $status ) ) ) ); ?>" <?php echo $key === $channel ? 'aria-current="true"' : ''; ?>><?php echo esc_html( $label ); ?></a>
						<?php endforeach; ?>
					</nav>
				</div>
				<?php if ( empty( $filtered ) ) : ?>
					<p class="bsc-chat-empty">No hay conversaciones con estos filtros.</p>
				<?php else : ?>
					<ul class="bsc-chat-thread-list">
						<?php foreach ( $filtered as $key => $thread ) : ?>
							<?php $preview = end( $thread['messages'] ); ?>
							<li><a href="<?php echo esc_url( self::url( array( 'thread' => $key ) + $filters ) . '#bsc-chat-thread' ); ?>" <?php echo $key === $id ? 'aria-current="true"' : ''; ?>>
								<strong><?php echo esc_html( $thread['name'] ); ?></strong>
								<span class="bsc-chat-channel bsc-chat-channel-<?php echo esc_attr( $thread['channel'] ); ?>"><?php echo esc_html( Inbox::CHANNELS[ $thread['channel'] ] ); ?></span>
								<span class="bsc-chat-preview"><?php echo esc_html( $preview['text'] ); ?></span>
								<span class="bsc-chat-status bsc-chat-status-<?php echo esc_attr( $thread['status'] ); ?>"><?php echo esc_html( Inbox::STATUSES[ $thread['status'] ] ); ?></span>
							</a></li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
			</section>
			<section class="bsc-chat-panel bsc-chat-thread" id="bsc-chat-thread" aria-label="Conversación">
				<?php if ( null !== $id ) : ?>
					<?php self::render_thread( $id, $filtered[ $id ] ); ?>
				<?php else : ?>
					<p class="bsc-chat-empty">Selecciona una conversación o crea una desde el simulador.</p>
				<?php endif; ?>
			</section>
			<aside class="bsc-chat-panel bsc-chat-sim" aria-labelledby="bsc-chat-sim-title">
				<div class="bsc-chat-panel-head">
					<h2 id="bsc-chat-sim-title">Simulador</h2>
					<p>Inicia un chat con un mensaje de prueba.</p>
				</div>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bsc-chat-form">
					<?php self::form_fields( 'new' ); ?>
					<label for="bsc-chat-channel">Canal simulado</label>
					<select id="bsc-chat-channel" name="channel">
						<?php foreach ( Inbox::CHANNELS as $value => $label ) : ?>
							<option value="<?php echo esc_attr( $value ); ?>"><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="bsc-chat-name">Nombre de prueba <small>(opcional)</small></label>
					<input id="bsc-chat-name" name="name" type="text" maxlength="70" placeholder="Cliente demo">
					<label for="bsc-chat-first-message">Primer mensaje</label>
					<textarea id="bsc-chat-first-message" name="message" rows="3" maxlength="1200" required placeholder="¿Tienen stock de…?"></textarea>
					<button class="button button-primary" type="submit">Iniciar conversación</button>
				</form>
			</aside>
		</div>
		<?php
	}

	private static function render_thread( string $id, array $thread ): void {
		$owner = $thread['owner'] ? get_userdata( $thread['owner'] ) : false;
		$own = 'human' === $thread['status'] && $thread['owner'] === get_current_user_id();
		$roles = array( 'customer' => $thread['name'], 'bot' => 'Bot BSC', 'agent' => 'Equipo BSC' );
		?>
		<div class="bsc-chat-panel-head bsc-chat-thread-head">
			<div>
				<h2><?php echo esc_html( $thread['name'] ); ?></h2>
				<p><?php echo esc_html( Inbox::CHANNELS[ $thread['channel'] ] ); ?> · Conversación simulada</p>
			</div>
			<span class="bsc-chat-status bsc-chat-status-<?php echo esc_attr( $thread['status'] ); ?>"><?php echo esc_html( Inbox::STATUSES[ $thread['status'] ] ); ?></span>
		</div>
		<?php if ( $thread['reason'] || $owner ) : ?>
			<div class="bsc-chat-assignment">
				<?php if ( $thread['reason'] ) : ?><p><strong>Motivo</strong> <?php echo esc_html( $thread['reason'] ); ?></p><?php endif; ?>
				<?php if ( $owner ) : ?><p><strong>Asignada a</strong> <?php echo esc_html( $owner->display_name ); ?></p><?php endif; ?>
			</div>
		<?php endif; ?>
		<ol class="bsc-chat-messages" aria-label="Historial de mensajes">
			<?php foreach ( $thread['messages'] as $message ) : ?>
				<li class="bsc-chat-message bsc-chat-message-<?php echo esc_attr( $message['role'] ); ?>">
					<?php if ( 'system' !== $message['role'] ) : ?>
						<div class="bsc-chat-message-meta">
							<strong><?php echo esc_html( $message['author'] ?: $roles[ $message['role'] ] ); ?></strong>
							<time datetime="<?php echo esc_attr( gmdate( 'c', $message['time'] ) ); ?>"><?php echo esc_html( wp_date( 'H:i', $message['time'] ) ); ?></time>
						</div>
					<?php endif; ?>
					<p><?php echo esc_html( $message['text'] ); ?></p>
					<?php foreach ( $message['links'] as $link ) : ?>
						<a href="<?php echo esc_url( $link['url'] ); ?>"><?php echo esc_html( $link['label'] ); ?></a>
					<?php endforeach; ?>
				</li>
			<?php endforeach; ?>
		</ol>
		<div class="bsc-chat-thread-actions">
			<?php if ( $own ) : ?>
				<?php self::message_form( 'reply', $id, 'Respuesta del equipo', 'Registrar respuesta' ); ?>
			<?php endif; ?>
			<?php if ( $own || 'human' !== $thread['status'] ) : ?>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<?php self::form_fields( $own ? 'resume' : 'take', $id ); ?>
					<button type="submit" class="button"><?php echo esc_html( $own ? 'Devolver al bot' : 'Tomar conversación' ); ?></button>
				</form>
			<?php endif; ?>
			<details>
				<summary>Simular otro mensaje del cliente</summary>
				<?php self::message_form( 'incoming', $id, 'Mensaje del cliente', 'Simular mensaje' ); ?>
			</details>
		</div>
		<?php
	}

	private static function message_form( string $operation, string $id, string $label, string $button ): void {
		$field = 'bsc-chat-message-' . $operation;
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="bsc-chat-form">
			<?php self::form_fields( $operation, $id ); ?>
			<label for="<?php echo esc_attr( $field ); ?>"><?php echo esc_html( $label ); ?></label>
			<textarea id="<?php echo esc_attr( $field ); ?>" name="message" maxlength="1200" rows="2" required></textarea>
			<button type="submit" class="button button-primary"><?php echo esc_html( $button ); ?></button>
		</form>
		<?php
	}

	private static function render_settings( array $settings ): void {
		$key_configured = Assistant::has_model_key();
		?>
		<form class="bsc-chat-config" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php self::form_fields( 'settings' ); ?>
			<section class="bsc-chat-panel bsc-chat-config-panel">
				<h2>Alcance y modelo</h2>
				<fieldset>
					<legend>Temas que puede responder el bot</legend>
					<?php foreach ( Assistant::TOPICS as $key => $label ) : ?>
						<label class="bsc-chat-check"><input type="checkbox" name="topics[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $settings['topics'], true ) ); ?>> <?php echo esc_html( $label ); ?></label>
					<?php endforeach; ?>
				</fieldset>
				<p class="bsc-chat-field-help">Los temas desactivados y las consultas sin datos verificados pasan al equipo.</p>
				<label class="bsc-chat-check"><input type="checkbox" name="use_luna" value="1" aria-describedby="bsc-chat-luna-help" <?php checked( $settings['use_luna'] && $key_configured ); ?> <?php disabled( ! $key_configured ); ?>> Usar GPT‑6 Luna en el simulador</label>
				<p class="bsc-chat-field-help" id="bsc-chat-luna-help"><?php echo esc_html( $key_configured ? 'Al activarlo, los mensajes de prueba se clasifican mediante la API de OpenAI y consumen saldo.' : 'El simulador usa reglas locales. La clave BSC_CHAT_DEMO_OPENAI_KEY habilita Luna desde la configuración del servidor.' ); ?></p>
				<label for="bsc-chat-prompt">Prompt para clasificar consultas</label>
				<textarea id="bsc-chat-prompt" name="prompt" rows="5" maxlength="1800"><?php echo esc_textarea( $settings['prompt'] ); ?></textarea>
				<p class="bsc-chat-field-help">Se aplica cuando Luna está activo. Los temas y las respuestas aprobadas se aplican en ambos modos.</p>
			</section>
			<section class="bsc-chat-panel bsc-chat-config-panel">
				<h2>Respuestas aprobadas</h2>
				<?php foreach ( array( 'greeting' => 'Saludo', 'method' => 'Metodología de atención', 'policies' => 'Envíos, pagos y devoluciones', 'promotion' => 'Promociones vigentes', 'handoff' => 'Mensaje al derivar al equipo' ) as $key => $label ) : ?>
					<label for="bsc-chat-setting-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $label ); ?></label>
					<textarea id="bsc-chat-setting-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" rows="2" maxlength="650" <?php echo in_array( $key, array( 'greeting', 'handoff' ), true ) ? 'required' : ''; ?>><?php echo esc_textarea( $settings[ $key ] ); ?></textarea>
				<?php endforeach; ?>
				<p class="bsc-chat-field-help">El bot consulta precio y stock en el catálogo de la tienda. Deja vacía una respuesta para que la revise el equipo.</p>
			</section>
			<div class="bsc-chat-config-submit"><button class="button button-primary" type="submit">Guardar configuración</button></div>
		</form>
		<?php
	}
}
