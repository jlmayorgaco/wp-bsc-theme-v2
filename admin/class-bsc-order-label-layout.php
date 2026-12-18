<?php
/**
 * Shared SVG and PDF label coordinates, in points from the top left.
 *
 * @package BSC
 */

defined( 'ABSPATH' ) || exit;

/** Text layout on the original 100 × 153 mm artboard. */
final class BSC_Order_Label_Layout {
	public const WIDTH_MM  = 100;
	public const HEIGHT_MM = 153;
	public const WIDTH_PT  = 283.465;
	public const HEIGHT_PT = 433.701;

	private const WARNING = 'COSMETICOS, DELICADO! NO PONER PESO ENCIMA';

	/**
	 * Read the two embedded PDF subsets and the corresponding WinAnsi metrics once per request.
	 *
	 * @return array
	 */
	public static function fonts(): array {
		static $fonts = null;

		if ( null === $fonts ) {
			$fonts = wp_json_file_decode( __DIR__ . '/order-label-fonts.json', array( 'associative' => true ) );
			if ( empty( $fonts['F1']['objects'] ) || empty( $fonts['F2']['objects'] ) ) {
				wp_die( esc_html__( 'No se pudieron cargar las fuentes de las etiquetas.', 'bsc-2-0' ) );
			}
		}
		return $fonts;
	}

	/**
	 * Build the text lines for one order, based on the first Illustrator artboard.
	 *
	 * @param BSC_Order_Label_ViewModel $vm Order details.
	 * @return array
	 */
	public static function lines( BSC_Order_Label_ViewModel $vm ): array {
		$location = $vm->city;
		if ( '' === $location ) {
			$location = $vm->state;
		} elseif ( '' !== $vm->state && 0 !== strcasecmp( $location, $vm->state )
			&& ! preg_match( '/^bogota\b/i', remove_accents( $location ) ) ) {
			$location .= ' (' . $vm->state . ')';
		}

		$recipient = array(
			self::uppercase( $vm->name ),
			$vm->phone,
			$location,
			implode( ', ', array_filter( array( $vm->address_line1, $vm->address_line2 ), 'strlen' ) ),
		);

		$notes = array( self::WARNING );
		if ( '' !== $vm->observations && self::WARNING !== self::uppercase( $vm->observations ) ) {
			$notes[] = $vm->observations;
		}

		return array_merge(
			array(
				self::line( '/ ' . $vm->year, 234.1719, 139.4735, 10.2649, 0.149, true ),
				self::line( 'Contiene: Cosméticos', 183.3691, 151.617, 7.4817, 0.1 ),
			),
			self::block( $recipient, 12.0566, 180.9779, 258, 258, 9, 10.998, 0.149, true ),
			array( self::line( 'Observaciones:', 16.208, 281.6873, 6.9402, 0.1 ) ),
			self::block( $notes, 16.208, 292.4377, 251, 341, 6.9402, 10.7504, 0.1, false )
		);
	}

	/**
	 * Preserve Spanish accents even without mbstring.
	 *
	 * @param string $value Recipient name or note.
	 * @return string
	 */
	private static function uppercase( string $value ): string {
		if ( function_exists( 'mb_strtoupper' ) ) {
			return mb_strtoupper( $value, 'UTF-8' );
		}
		$accents = array(
			'á' => 'Á',
			'é' => 'É',
			'í' => 'Í',
			'ó' => 'Ó',
			'ú' => 'Ú',
			'ñ' => 'Ñ',
			'ü' => 'Ü',
		);
		return strtoupper( strtr( $value, $accents ) );
	}

	/**
	 * Describe a positioned line for either output format.
	 *
	 * @param string $text     Visible text.
	 * @param float  $x        Left edge in points.
	 * @param float  $y        Baseline in points.
	 * @param float  $size     Font size in points.
	 * @param float  $tracking Letter spacing in em.
	 * @param bool   $bold     Use the bold face.
	 * @return array
	 */
	private static function line( string $text, float $x, float $y, float $size, float $tracking, bool $bold = false ): array {
		return array(
			'text'     => $text,
			'x'        => $x,
			'y'        => $y,
			'size'     => $size,
			'tracking' => $tracking,
			'bold'     => $bold,
			'notes'    => $y > 264.201, // Lower rule in the original artwork.
		);
	}

	/**
	 * Preserve original spacing unless a block would cross the rule or logo.
	 *
	 * @param array $rows     Separate fields, in print order.
	 * @param float $x        Left edge in points.
	 * @param float $y        First baseline in points.
	 * @param float $width    Available width in points.
	 * @param float $bottom   Last permissible baseline in points.
	 * @param float $size     Font size in points.
	 * @param float $leading  Baseline spacing in points.
	 * @param float $tracking Letter spacing in em.
	 * @param bool  $bold     Use the bold face.
	 * @return array
	 */
	private static function block( array $rows, float $x, float $y, float $width, float $bottom, float $size, float $leading, float $tracking, bool $bold ): array {
		$rows    = array_map(
			static fn( $row ) => trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $row ) ) ),
			$rows
		);
		$metrics = self::fonts()[ $bold ? 'F2' : 'F1' ]['advances'];
		foreach ( array( 1, 0.92, 0.84, 0.76, 0.68 ) as $scale ) {
			$lines = array();
			$limit = 1 + (int) floor( ( $bottom - $y ) / ( $leading * $scale ) );
			foreach ( $rows as $row ) {
				foreach ( self::wrap( $row, $width / ( $size * $scale ), $tracking, $metrics ) as $text ) {
					if ( count( $lines ) === $limit ) {
						$lines[ $limit - 1 ]['text'] = preg_replace( '/.{1,3}$/u', '…', $lines[ $limit - 1 ]['text'] );
						continue 3;
					}
					$lines[] = self::line( $text, $x, $y + count( $lines ) * $leading * $scale, $size * $scale, $tracking, $bold );
				}
			}
			break;
		}
		return $lines;
	}

	/**
	 * Wrap at word boundaries, splitting only words wider than a full line.
	 *
	 * @param string $row      Single normalized field.
	 * @param float  $width    Usable width in em.
	 * @param float  $tracking Letter spacing in em.
	 * @param array  $metrics  Glyph advances in thousandths of an em.
	 * @return Generator
	 */
	private static function wrap( string $row, float $width, float $tracking, array $metrics ): Generator {
		$line    = '';
		$advance = 0;
		$space   = 0.278 + $tracking;
		foreach ( explode( ' ', $row ) as $word ) {
			$word_width = 0;
			$part       = '';
			foreach ( preg_split( '//u', $word, -1, PREG_SPLIT_NO_EMPTY ) as $letter ) {
				$glyph = ( $metrics[ $letter ] ?? 1000 ) / 1000 + $tracking;
				if ( '' !== $line && $advance + $space + $word_width + $glyph > $width ) {
					yield $line;
					$line    = '';
					$advance = 0;
				}
				if ( $word_width + $glyph > $width ) {
					yield $part;
					$part       = '';
					$word_width = 0;
				}
				$part       .= $letter;
				$word_width += $glyph;
			}
			$advance += ( '' === $line ? 0 : $space ) + $word_width;
			$line    .= ( '' === $line ? '' : ' ' ) . $part;
		}
		if ( '' !== $line ) {
			yield $line;
		}
	}
}
