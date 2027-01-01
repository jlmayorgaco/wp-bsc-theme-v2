<?php
/** Evidence reviewed by an operator. No messages, customer identifiers or inferred attribution. */
defined( 'ABSPATH' ) || exit;

final class BSC_Business_Assistance {
	const META = '_bsc_purchase_assistance_v1';
	const LOG = '_bsc_purchase_assistance_log_v1';
	const LOG_SIZE = 20;
	const LABELS = array(
		'unknown'    => 'Sin evidencia suficiente',
		'autonomous' => 'El comprador confirmó que compró sin ayuda',
		'assisted'   => 'El equipo confirmó que intervino en esta compra',
	);

	public static function normalize( $entry ): array {
		$unknown = array( 'type' => 'unknown', 'minutes' => null );
		if ( ! is_array( $entry ) ) {
			return $unknown;
		}
		if ( 'autonomous' === ( $entry['type'] ?? '' ) ) {
			return array( 'type' => 'autonomous', 'minutes' => 0 );
		}
		$m = $entry['minutes'] ?? '';
		if ( 'assisted' !== ( $entry['type'] ?? '' ) || ( ! is_string( $m ) && ! is_int( $m ) )
			|| ! preg_match( '/^[1-9][0-9]{0,3}$/D', (string) $m ) || (int) $m > 1440 ) {
			return $unknown;
		}
		return array( 'type' => 'assisted', 'minutes' => (int) $m );
	}

	public static function summary( array $orders ): array {
		$groups = array_fill_keys( array_keys( self::LABELS ), array(
			'count' => 0, 'minutes' => 0, 'known' => 0, 'margin' => null,
		) );
		$seen = array();
		foreach ( $orders as $order ) {
			if ( 'web' !== $order['channel'] || isset( $seen[ $order['id'] ] ) ) {
				continue;
			}
			$seen[ $order['id'] ] = true;
			$review = self::normalize( $order['assistance'] ?? null );
			$key = $review['type'];
			++$groups[ $key ]['count'];
			$groups[ $key ]['minutes'] += $review['minutes'] ?? 0;
			if ( 'actual' === $order['state'] && null !== $order['margin'] ) {
				++$groups[ $key ]['known'];
				$groups[ $key ]['margin'] += $order['margin'];
			}
		}
		$groups['unknown']['minutes'] = null;
		return $groups;
	}

	private static function permitted( int $id ): bool {
		return current_user_can( 'manage_woocommerce' ) && current_user_can( 'edit_shop_order', $id );
	}

	private static function eligible( WC_Order $order ): bool {
		if ( ! bsc_analytics_order_is_paid( $order ) ) {
			return false;
		}
		require_once __DIR__ . '/store.php';
		return 'web' === BSC_Business_Store::channel( $order );
	}

	public static function render( WC_Order $order ): void {
		if ( ! self::permitted( $order->get_id() ) || ! self::eligible( $order ) ) {
			return;
		}
		$entry = self::normalize( $order->get_meta( self::META, true ) );
		wp_nonce_field( 'bsc_assistance_' . $order->get_id(), 'bsc_assistance_nonce', false );
		?>
		<div class="form-field form-field-wide">
			<label for="bsc_assistance_type">Ayuda antes del pago web</label>
			<select name="bsc_assistance_type" id="bsc_assistance_type">
				<?php foreach ( self::LABELS as $type => $label ) : ?>
					<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $entry['type'], $type ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
			<label for="bsc_assistance_minutes">Minutos de ayuda si hubo intervención (1 a 1440)</label>
			<input type="number" min="1" max="1440" step="1" name="bsc_assistance_minutes" id="bsc_assistance_minutes"
				value="<?php echo esc_attr( $entry['minutes'] ?: '' ); ?>">
			<p>Cuenta solo la atención de esta compra durante los siete días previos al pago. Un clic en WhatsApp no confirma conversación.</p>
		</div>
		<?php
	}

	public static function save( int $id ): void {
		$nonce = $_POST['bsc_assistance_nonce'] ?? null;
		if ( ! is_string( $nonce ) || ! self::permitted( $id ) || ! wp_verify_nonce( wp_unslash( $nonce ), 'bsc_assistance_' . $id ) ) {
			return;
		}
		$type = $_POST['bsc_assistance_type'] ?? null;
		$value = self::normalize( array( 'type' => $type, 'minutes' => $_POST['bsc_assistance_minutes'] ?? '' ) );
		if ( $type !== $value['type'] ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				WC_Admin_Meta_Boxes::add_error( 'Revisa el tipo de ayuda y los minutos. Se conservó la clasificación anterior.' );
			}
			return;
		}
		$order = wc_get_order( $id );
		if ( ! $order instanceof WC_Order || ! self::eligible( $order ) ) {
			return;
		}
		$before = self::normalize( $order->get_meta( self::META, true ) );
		if ( $before === $value ) {
			return;
		}
		// Who changed the review, when and from what. Only the operator's account number: no names or contact data.
		$log = $order->get_meta( self::LOG, true );
		$log = is_array( $log ) ? array_slice( $log, -( self::LOG_SIZE - 1 ) ) : array();
		$log[] = array(
			'by' => (int) get_current_user_id(), 'at' => time(),
			'from' => $before['type'], 'from_minutes' => $before['minutes'],
			'to' => $value['type'], 'minutes' => $value['minutes'],
		);
		$order->update_meta_data( self::LOG, $log );
		if ( 'unknown' === $type ) {
			$order->delete_meta_data( self::META );
		} else {
			$order->update_meta_data( self::META, $value );
		}
		$order->save_meta_data();
	}
}
