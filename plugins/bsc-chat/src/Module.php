<?php
/**
 * Bootstrap and configuration for BSC Chat.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat;

use BSC\Chat\Infrastructure\Security\Secrets;

/** Registers the module once per WordPress request. */
final class Module {
	/**
	 * Whether the theme hook is already registered.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Mode selected once the theme dependencies are available.
	 *
	 * @var string
	 */
	private static string $mode = 'off';

	/** Wait until the theme and WooCommerce have loaded. */
	public static function register(): void {
		if ( self::$registered || ! function_exists( 'add_action' ) ) {
			return;
		}
		add_action( 'after_setup_theme', array( self::class, 'boot' ), 30, 0 );
		self::$registered = true;
	}

	/**
	 * Resolve configuration without exposing credential values.
	 *
	 * @return array{enabled:bool, simulate:bool, supervise:bool, deepseek:bool, meta:bool, missing:list<string>}
	 */
	public static function configuration(): array {
		$missing   = array();
		$enabled   = self::flag( 'BSC_CHAT_ENABLED', $missing );
		$simulate  = self::flag( 'BSC_CHAT_SIMULATE', $missing );
		$supervise = self::flag( 'BSC_CHAT_SUPERVISE', $missing, true );
		$deepseek  = self::flag( 'BSC_CHAT_DEEPSEEK_ENABLED', $missing );
		$meta      = self::flag( 'BSC_CHAT_META_ENABLED', $missing );
		$enabled   = $enabled && class_exists( 'WooCommerce' );
		// An invalid safety flag must never enable a live integration.
		if ( in_array( 'BSC_CHAT_SIMULATE', $missing, true ) || in_array( 'BSC_CHAT_SUPERVISE', $missing, true ) ) {
			$enabled = false;
		}
		// Only simulation and human-supervised operation are supported at launch.
		if ( $enabled && ! $simulate && ! $supervise ) {
			$enabled   = false;
			$missing[] = 'BSC_CHAT_SUPERVISE';
		}
		if ( $enabled && ! $simulate ) {
			if ( $deepseek && null === Secrets::get( 'deepseek' ) ) {
				$missing[] = Secrets::setting_name( 'deepseek' ) ?? 'deepseek';
				$deepseek  = false;
			}
			if ( $meta ) {
				foreach ( array( 'meta_token', 'meta_app', 'meta_verify' ) as $identifier ) {
					if ( null === Secrets::get( $identifier ) ) {
						$missing[] = Secrets::setting_name( $identifier ) ?? $identifier;
						$meta      = false;
					}
				}
			}
		}
		return array(
			'enabled'   => $enabled,
			'simulate'  => $enabled && $simulate,
			'supervise' => $enabled && ! $simulate && $supervise,
			'deepseek'  => $enabled && ! $simulate && $deepseek,
			'meta'      => $enabled && ! $simulate && $meta,
			'missing'   => array_values( array_unique( $missing ) ),
		);
	}

	/** Resolve the safe mode. No transports are registered at this stage. */
	public static function boot(): void {
		$config     = self::configuration();
		self::$mode = $config['enabled'] ? ( $config['simulate'] ? 'simulation' : 'supervised' ) : 'off';
	}

	/** Return the current mode without exposing integration settings. */
	public static function mode(): string {
		return self::$mode;
	}

	/**
	 * Read a strict flag and record invalid configuration without its value.
	 *
	 * @param string   $name    Approved environment setting.
	 * @param string[] $missing Setting names requiring attention.
	 * @param bool     $fallback Value if the setting is absent.
	 */
	private static function flag( string $name, array &$missing, bool $fallback = false ): bool {
		$value = getenv( $name );
		if ( false === $value || '' === $value ) {
			return $fallback;
		}
		if ( '0' === $value || 'false' === $value ) {
			return false;
		}
		if ( '1' === $value || 'true' === $value ) {
			return true;
		}
		$missing[] = $name;
		return false;
	}
}
