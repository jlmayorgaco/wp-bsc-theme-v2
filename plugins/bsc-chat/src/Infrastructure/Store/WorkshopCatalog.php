<?php
/**
 * Read workshop sessions from Talleres.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Infrastructure\Store;

use BSC\Chat\Domain\Sales\Money;
use BSC\Chat\Ports\Workshops;

/** Adapt the workshop module's current prices and availability. */
final class WorkshopCatalog implements Workshops {
	/**
	 * List published, non-demo sessions with sufficient seats.
	 *
	 * @param int $seats Number of participants.
	 * @return list<array{workshop_id:int,slot_key:string,label:string,start:int,available:int,seats:int,unit_price:Money,total:Money}>
	 */
	public function offers( int $seats ): array {
		global $wpdb;
		if ( $seats < 1 || $seats > 999 || ! function_exists( 'bsc_workshops_posts' ) ) {
			return array();
		}
		$offers = array();
		foreach ( bsc_workshops_posts( array( 'publish' ) ) as $post ) {
			$id = (int) $post->ID;
			if ( $id < 1 || 'publish' !== $post->post_status || bsc_workshops_is_demo( $id ) || ! empty( $post->post_password ) ) {
				continue;
			}
			$settings = bsc_workshops_settings( $id );
			$price    = $settings['price'] ?? 0;
			if ( ! is_int( $price ) || $price < 1 || $price > 4000000 || ! is_array( $settings['slots'] ?? null ) ) {
				continue;
			}
			$counts = bsc_workshops_counts( $id );
			if ( ! empty( $wpdb->last_error ) ) {
				continue;
			}
			foreach ( $settings['slots'] as $key => $slot ) {
				if ( ! is_string( $key ) || '' === $key || ! is_array( $slot )
					|| ! is_string( $slot['label'] ?? null ) || '' === trim( $slot['label'] )
					|| ! is_int( $slot['start'] ?? null ) || $slot['start'] < 0
					|| ! is_int( $slot['capacity'] ?? null ) || $slot['capacity'] < 0
					|| ! is_bool( $slot['open'] ?? null ) ) {
					continue;
				}
				$used = $counts[ $key ] ?? 0;
				if ( ! is_int( $used ) || $used < 0 ) {
					continue;
				}
				$available = bsc_workshops_available( $slot, $used );
				if ( $available < $seats ) {
					continue;
				}
				$unit = bsc_workshops_unit_price( $price, $seats );
				if ( $unit < 1 ) {
					continue;
				}
				$money    = new Money( $unit * 100, 'COP' );
				$offers[] = array(
					'workshop_id' => $id,
					'slot_key'    => $key,
					'label'       => $slot['label'],
					'start'       => $slot['start'],
					'available'   => $available,
					'seats'       => $seats,
					'unit_price'  => $money,
					'total'       => $money->times( $seats ),
				);
			}
		}
		return $offers;
	}
}
