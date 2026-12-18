<?php
/**
 * Isolated dispatch label checks. Run with php -n tests/order-labels.php.
 */
if ( PHP_SAPI !== 'cli' ) {
	exit;
}

define( 'ABSPATH', __DIR__ );
function add_action( ...$args ): void {}
function wp_json_file_decode( $path, $options ) { return json_decode( file_get_contents( $path ), $options['associative'], 512, JSON_THROW_ON_ERROR ); }
function wp_strip_all_tags( $text ) { return strip_tags( $text ); }
function remove_accents( $text ) { return strtr( $text, array( 'á' => 'a' ) ); }

class WC_Order {
	public function get_order_number() { return 123; }
	public function get_date_created() { return new class { public function date( $format ) { return '2025'; } }; }
	public function get_shipping_first_name() { return 'Inés'; }
	public function get_shipping_last_name() { return 'Peña'; }
	public function get_shipping_phone() { return ''; }
	public function get_billing_phone() { return '3000000000'; }
	public function get_shipping_address_1() { return 'Calle 10 #22-13'; }
	public function get_shipping_address_2() { return 'Apto 8'; }
	public function get_shipping_city() { return 'Bogotá'; }
	public function get_shipping_state() { return ''; }
	public function get_billing_state() { return ''; }
	public function get_shipping_country() { return 'CO'; }
	public function get_customer_note() { return 'Avisar (portería)'; }
	public function get_meta( $key ) { return '_shipping_barrio' === $key ? 'Centro' : ''; }
}

require_once dirname( __DIR__ ) . '/admin/class-bsc-order-labels.php';

function check_label( bool $condition, string $description ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $description );
	}
}

$order        = BSC_Order_Label_ViewModel::from_order( new WC_Order() );
$order->state = 'Bogotá D.C.';
$lines        = BSC_Order_Label_Layout::lines( $order );
check_label(
	array_column( $lines, 'text' ) === array(
		'/ 2025',
		'Contiene: Cosméticos',
		'INÉS PEÑA',
		'3000000000',
		'Bogotá',
		'Calle 10 #22-13, Apto 8, Centro',
		'Observaciones:',
		'COSMETICOS, DELICADO! NO PONER PESO ENCIMA',
		'Avisar (portería)',
	),
	'Label fields, accent handling, fallback phone or line order changed.'
);
check_label( 180.9779 === $lines[2]['y'] && 9.0 === $lines[2]['size'], 'Recipient moved on the artboard.' );

$long                = clone $order;
$long->city          = 'Tunja';
$long->state         = 'Boyacá';
$long->address_line1 = str_repeat( 'W', 170 );
$long->observations  = str_repeat( 'Nota de entrega. ', 120 );
$lines               = BSC_Order_Label_Layout::lines( $long );
check_label( in_array( 'Tunja (Boyacá)', array_column( $lines, 'text' ), true ), 'Missing department.' );
check_label( str_contains( implode( '', array_column( $lines, 'text' ) ), 'Apto 8, Centro' ), 'Lost address complement.' );
foreach ( $lines as $line ) {
	check_label( $line['y'] <= ( $line['notes'] ? 341 : 258 ), 'Text crossed the divider or the logo.' );
}

$pdf = bsc_build_order_labels_pdf( array( $order, $long ), 100, 153 );
check_label( 2 === substr_count( $pdf, '/MediaBox [0 0 283.465 433.701]' ), 'Wrong number or size of pages.' );
check_label( 1 === substr_count( $pdf, '/Subtype /Form' ) && 2 === substr_count( $pdf, '/Artwork Do' ), 'Artwork must be shared.' );
check_label( 2 === substr_count( $pdf, '/FontFile2' ), 'Missing embedded Helvetica subsets.' );
check_label( str_contains( $pdf, '/BaseF2 9.0000 Tf' ), 'Missing fallback face for accented capitals.' );
check_label( str_contains( $pdf, 'Avisar \(porter' ), 'Parentheses were not escaped.' );
check_label( str_contains( bsc_build_order_labels_pdf( array( $order ), 100, 150 ), '/MediaBox [0 0 283.465 425.197]' ), 'Custom size ignored.' );
echo "Dispatch label checks passed.\n";
