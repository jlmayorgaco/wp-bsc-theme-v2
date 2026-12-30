<?php
/** Historial y asignación de conversaciones del simulador. */

namespace BSC\Chat_Demo;

defined( 'ABSPATH' ) || exit;

final class Inbox {
	public const OPTION = 'bsc_chat_demo_inbox';
	public const CHANNELS = array( 'whatsapp' => 'WhatsApp', 'instagram' => 'Instagram' );
	public const STATUSES = array( 'bot' => 'Con el bot', 'waiting' => 'Requiere atención', 'human' => 'Con el equipo' );

	public static function threads(): array {
		$stored = get_option( self::OPTION, null );
		if ( is_array( $stored ) ) {
			return $stored;
		}
		$threads = array();
		$settings = Assistant::settings();
		$rows = array(
			array( 'demo-wa', 'whatsapp', 'Cliente demo · WA', '¿Cómo orientan para armar una rutina?', 'method', 180 ),
			array( 'demo-ig', 'instagram', 'Cliente demo · IG', 'Hola, quisiera hablar con una persona.', 'human', 360 ),
		);
		foreach ( $rows as [ $id, $channel, $name, $question, $topic, $offset ] ) {
			$time = time() - $offset;
			$thread = self::thread( $channel, $name );
			self::append( $thread, 'customer', $question, $time );
			if ( 'human' === $topic ) {
				self::append( $thread, 'bot', $settings['handoff'], $time );
				self::wait_for_human( $thread, 'El cliente pidió hablar con el equipo.', $time );
			} elseif ( in_array( 'method', $settings['topics'], true ) && '' !== $settings['method'] ) {
				self::append( $thread, 'bot', $settings['method'], $time );
			}
			$threads[ $id ] = $thread;
		}
		return $threads;
	}

	public static function mutate( string $operation, string $id, array $input ): string|\WP_Error {
		return \BSC_DB_Lock::run(
			'bsc-chat-demo-inbox',
			static function () use ( $operation, $id, $input ) {
				$threads = self::threads();
				if ( 'new' === $operation ) {
					if ( ! isset( self::CHANNELS[ $input['channel'] ] ) || '' === $input['message'] ) {
						return new \WP_Error( 'chat_input', 'Selecciona un canal y escribe un mensaje.' );
					}
					$id = wp_generate_uuid4();
					$threads[ $id ] = self::thread( $input['channel'], $input['name'] ?: 'Cliente demo' );
				} elseif ( ! isset( $threads[ $id ] ) ) {
					return new \WP_Error( 'chat_missing', 'La conversación seleccionada no está disponible.' );
				}
				$thread = $threads[ $id ];
				$user   = wp_get_current_user();
				$now    = time();
				switch ( $operation ) {
					case 'new':
					case 'incoming':
						if ( '' === $input['message'] ) {
							return new \WP_Error( 'chat_empty', 'Escribe el mensaje del cliente.' );
						}
						self::append( $thread, 'customer', $input['message'], $now );
						if ( 'bot' === $thread['status'] ) {
							$reply = Assistant::respond( $input['message'], Assistant::settings() );
							self::append( $thread, 'bot', $reply['text'], $now, $reply['links'] ?? array() );
							if ( isset( $reply['handoff'] ) ) {
								self::wait_for_human( $thread, $reply['handoff'], $now );
							}
						}
						break;
					case 'take':
						if ( 'human' === $thread['status'] ) {
							return new \WP_Error( 'chat_already_assigned', 'Esta conversación ya tiene una persona asignada.' );
						}
						$thread['status'] = 'human';
						$thread['owner']  = (int) $user->ID;
						self::append( $thread, 'system', $user->display_name . ' tomó la conversación.', $now );
						break;
					case 'reply':
					case 'resume':
						if ( 'human' !== $thread['status'] || (int) $user->ID !== $thread['owner'] ) {
							return new \WP_Error( 'chat_owner', 'La persona asignada debe realizar esta acción.' );
						}
						if ( 'resume' === $operation ) {
							$thread['status'] = 'bot';
							$thread['owner']  = 0;
							$thread['reason'] = '';
							self::append( $thread, 'system', $user->display_name . ' devolvió la conversación al bot.', $now );
						} elseif ( '' !== $input['message'] ) {
							self::append( $thread, 'agent', $input['message'], $now, array(), $user->display_name );
						} else {
							return new \WP_Error( 'chat_empty', 'Escribe una respuesta para el cliente.' );
						}
						break;
					default:
						return new \WP_Error( 'chat_operation', 'La acción no está disponible.' );
				}
				$threads[ $id ] = $thread;
				if ( ! update_option( self::OPTION, $threads, false ) && $threads !== get_option( self::OPTION ) ) {
					return new \WP_Error( 'chat_save', 'No se pudo guardar la conversación.' );
				}
				return $id;
			},
			1
		);
	}

	private static function thread( string $channel, string $name ): array {
		return array( 'channel' => $channel, 'name' => $name, 'status' => 'bot', 'owner' => 0, 'reason' => '', 'updated' => 0, 'messages' => array() );
	}

	private static function append( array &$thread, string $role, string $text, int $time, array $links = array(), string $author = '' ): void {
		$thread['messages'][] = array( 'role' => $role, 'text' => $text, 'time' => $time, 'links' => $links, 'author' => $author );
		$thread['updated']    = $time;
	}

	private static function wait_for_human( array &$thread, string $reason, int $time ): void {
		$thread['status'] = 'waiting';
		$thread['reason'] = $reason;
		self::append( $thread, 'system', $reason, $time );
	}
}
