<?php
/** Enriquece una única ficha pública. Si falta cualquier dato se conserva el texto autorizado. */
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Meta;

use BSC\Chat\Domain\Inbox\RichMessage;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Infrastructure\Store\BscCatalog;
use BSC\Chat\Infrastructure\Web\WooCardMedia;

final class CatalogCards {
	public static function for_store( string $body, string $channel, array $matrix ): ?array {
		if ( empty( $matrix['formats']['card']['allowed'] ) || ! in_array( $channel, array( 'whatsapp', 'instagram' ), true )
			|| ! function_exists( 'url_to_postid' ) || 1 !== preg_match_all( '~https?://~i', $body )
			|| ! preg_match( '~(?:^|\s)(https://[a-z0-9.-]+/[^?#\s]+)\s*$~iD', $body, $match ) ) {
			return null;
		}
		$host = strtolower( (string) parse_url( home_url( '/' ), PHP_URL_HOST ) );
		if ( $host !== parse_url( $match[1], PHP_URL_HOST ) ) {
			return null;
		}
		$id = (int) url_to_postid( $match[1] );
		if ( $id <= 0 ) {
			return null;
		}
		$offer = ( new BscCatalog() )->find( $id );
		if ( ! $offer || ! $offer->available || $offer->url !== $match[1] || ! str_contains( $body, $offer->label ) ) {
			return null;
		}
		$image = ( new WooCardMedia() )( $id )['image'];
		if ( ! $image || $host !== parse_url( $image, PHP_URL_HOST ) ) {
			return null;
		}
		if ( preg_match( '/\.webp$/iD', $image ) ) {
			$image = self::jpeg( $image );
		}
		return $image ? self::encode( $body, $channel, $offer, $image, $host, $matrix ) : null;
	}

	public static function encode( string $body, string $channel, ProductOffer $offer, string $image, string $host, array $matrix ): ?array {
		if ( ! $offer->available || ! str_ends_with( trim( $body ), $offer->url ) || ! str_contains( $body, $offer->label )
			|| 1 !== preg_match_all( '~https?://~i', $body ) || empty( $matrix['formats']['card']['allowed'] ) ) {
			return null;
		}
		$copy = trim( str_replace( $offer->url, '', $body ) );
		$copy = (string) preg_replace( '/\s+/u', ' ', $copy );
		$card = RichMessage::build( 'catalog', $copy, RichMessage::card_from_offer( $offer, $image ), array(), array( $host ) );
		if ( empty( $card->card['image'] ) || ( str_contains( $copy, '$' ) && ! str_contains( $copy, $card->card['price'] ) ) ) {
			return null;
		}
		$encoded = ( new InteractiveCodec() )->encode( $card, $channel, $matrix );
		return 'interactive' === $encoded['kind'] ? $encoded : null;
	}

	/** Una copia JPEG por miniatura WebP ya pública, sin descargar recursos ni modificar el original. */
	private static function jpeg( string $url ): ?string {
		$uploads = wp_get_upload_dir();
		$prefix = trailingslashit( $uploads['baseurl'] );
		if ( ! empty( $uploads['error'] ) || ! str_starts_with( $url, $prefix ) ) {
			return null;
		}
		$dir = realpath( $uploads['basedir'] );
		$file = $dir ? realpath( $dir . DIRECTORY_SEPARATOR . substr( $url, strlen( $prefix ) ) ) : false;
		if ( ! $file || ! str_starts_with( $file, $dir . DIRECTORY_SEPARATOR ) || ! is_file( $file ) || filesize( $file ) > 5242880 ) {
			return null;
		}
		$name = 'bsc-card-' . hash( 'sha256', $url . '|' . filemtime( $file ) ) . '.jpg';
		$path = dirname( $file ) . DIRECTORY_SEPARATOR . $name;
		if ( ! is_file( $path ) ) {
			$size = wp_getimagesize( $file );
			if ( ! $size || 'image/webp' !== $size['mime'] || $size[0] * $size[1] > 4000000 ) {
				return null;
			}
			$editor = wp_get_image_editor( $file );
			if ( is_wp_error( $editor ) || ! $editor->supports_mime_type( 'image/jpeg' ) ) {
				return null;
			}
			// El tema normalmente convierte JPEG a WebP. La excepción se limita a esta copia.
			$keep_format = static fn( array $formats, $file ): array => $file === $path ? array() : $formats;
			add_filter( 'image_editor_output_format', $keep_format, PHP_INT_MAX, 2 );
			try {
				$result = $editor->save( $path, 'image/jpeg' );
				if ( is_wp_error( $result ) || 'image/jpeg' !== $result['mime-type'] ) {
					return null;
				}
			} finally {
				remove_filter( 'image_editor_output_format', $keep_format, PHP_INT_MAX );
			}
		}
		return is_file( $path ) && 'image/jpeg' === wp_get_image_mime( $path ) ? dirname( $url ) . '/' . $name : null;
	}
}
