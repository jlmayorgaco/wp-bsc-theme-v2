<?php
/** Entry and preview share the same validation as bulk imports. */
defined( 'ABSPATH' ) || exit;
if ( ! isset( $f ) || ! bsc_business_can_manage_finance() ) {
	return;
}
$kind = bsc_business_filter( 'kind', BSC_Business_Inputs::TYPES, 'cost' );
$targets = BSC_Business_Inputs::targets( $kind, $f );
$ref = bsc_business_filter( 'ref', $targets, (string) array_key_first( $targets ) );
$book = BSC_Business_Ledger::load( $prev['from'] );
$fields = BSC_Business_Inputs::FIELDS[ $kind ];
$token = bsc_business_filter( 'preview' );
$preview = $token ? get_transient( 'bsc_bi_preview_' . get_current_user_id() . '_' . sanitize_key( $token ) ) : null;
$draft_id = sanitize_key( bsc_business_filter( 'draft' ) );
$draft = $draft_id ? ( get_transient( 'bsc_bi_preview_' . get_current_user_id() . '_' . $draft_id )['draft'] ?? array() ) : array();
$source = static function ( array $inv ): string {
	$amount = static fn( $v ) => BSC_Business_Inputs::format( 'cost', $v );
	return 'Factura ' . $inv['code'] . ' · ' . $inv['qty'] . ' uds. por ' . $amount( $inv['amount'] ) . ' ' . $inv['currency']
		. ' de ' . $amount( $inv['subtotal'] ) . ' a tasa ' . $inv['fx'] . ' · ' . $amount( $inv['shared'] ) . ' COP repartidos por '
		. ( 'value' === $inv['basis'] ? 'valor de compra' : 'cantidad sobre ' . $inv['units'] . ' uds.' );
};
$hints = array(
	'cost' => 'Empieza por las referencias vendidas. Registra el costo de una unidad ya en bodega con importación y transporte de entrada incluidos. Elige la primera fecha a la que aplica. Cada costo se mantiene hasta que entre en vigor el siguiente. Si desconoces el costo, deja la fila sin completar.',
	'order' => 'Indica importes reales de este pedido. El cobro a contrastar incluye envío e impuestos y resta devoluciones antes de comisiones. Si hubo devolución indica cuánto impuesto se devolvió y qué costo de mercancía se recuperó. Escribe 0 cuando corresponda.',
	'rule' => 'Aplica gastos por pedido desde una fecha y solo a los campos sin dato real. La comisión suma un importe fijo y un porcentaje del cobro original. Los pedidos calculados con la tarifa se marcan como estimados.',
	'quote' => 'Registra condiciones por referencia. Convierte el precio de origen a COP y suma los gastos de importación por unidad. Si ya tienes el costo puesto en bodega en COP, escribe ese valor como precio de origen, 1 para la tasa y 0 para importación. Esta información no cambia el costo de las ventas anteriores.',
	'budget' => 'Dinero disponible para mercancía, flete internacional y demás gastos de importación. El escenario central usa este monto. El plan no compromete fondos. Un presupuesto de 0 desactiva los escenarios.',
);
$labels = array(
	'cost' => 'quote' === $kind ? 'Precio unitario en moneda de origen' : 'Costo unitario en bodega (COP)',
	'freight' => 'Costo de guía (COP)', 'packing' => 'Empaque (COP)', 'fee' => 'rule' === $kind ? 'Comisión fija (COP)' : 'Comisión total (COP)',
	'other' => 'Otros gastos variables (COP)', 'tax_back' => 'Impuesto devuelto (COP)', 'recovered' => 'Costo recuperado (COP)',
	'verified' => 'Cobro neto según el medio de pago (COP)', 'percent' => 'Comisión variable (%)', 'supplier' => 'Proveedor',
	'expires' => 'Vigente hasta', 'fx' => 'COP por unidad de moneda de origen', 'logistics' => 'Importación por unidad (COP)',
	'price' => 'Precio de venta tras descuentos, sin impuestos (COP)', 'variable' => 'Gastos de venta por unidad (COP)',
	'lead' => 'Días de entrega', 'review' => 'Días entre compras', 'safety' => 'Días de seguridad', 'minimum' => 'Mínimo por referencia',
	'pack' => 'Múltiplo de compra', 'incoming' => 'Unidades en tránsito', 'eta' => 'Llegada, solo si hay tránsito',
	'monthly' => 'Demanda en 30 días, vacía para usar historial', 'amount' => 'Presupuesto disponible (COP)',
);
?>
<h2>Registro de costos y compras</h2>
<p>Los valores en blanco quedan pendientes. Usa cero solo si confirmaste que no hubo gasto. El registro es privado y no modifica inventario, precios ni pedidos.</p>
<nav class="bsc-business__nav" aria-label="Tipo de dato">
	<?php foreach ( BSC_Business_Inputs::TYPES as $key => $name ) : ?>
		<a href="<?php echo esc_url( $edit( $key ) ); ?>" <?php if ( $kind === $key ) : ?>aria-current="page"<?php endif; ?>><?php echo esc_html( $name ); ?></a>
	<?php endforeach; ?>
</nav>
<?php if ( ! $targets ) : ?>
	<p>No hay registros de este tipo en el corte actual.</p>
	<?php return; ?>
<?php endif; ?>
<?php if ( $preview && $preview['kind'] === $kind && $preview['snapshot'] === $report['snapshot'] ) : ?>
	<h3>Revisar antes de guardar · <?php echo esc_html( 1 === count( $preview['changes'] ) ? '1 fila' : count( $preview['changes'] ) . ' filas' ); ?></h3>
	<?php if ( ! empty( $preview['invoice'] ) ) :
		$bill = $preview['invoice'];
		?>
		<p><strong>Factura <?php echo esc_html( $bill['code'] ); ?></strong> · <?php echo esc_html( $bill['units'] ); ?> unidades.
		Total puesto en bodega <?php echo esc_html( BSC_Business_Inputs::format( 'cost', $bill['landed'] ) ); ?> COP.
		Diferencia por redondeo unitario <?php echo esc_html( BSC_Business_Inputs::format( 'cost', $bill['difference'] ) ); ?> COP.</p>
		<p>Al confirmar, el costo unitario de esta factura se aplicará a las ventas desde la fecha elegida hasta el siguiente cambio de costo. No se promedia con las existencias de otros lotes.</p>
	<?php endif; ?>
	<p>Se muestran hasta 20 cambios. Cada fila reemplaza el registro de la misma referencia y fecha, incluidos los campos que se dejen vacíos. Las otras fechas se conservan.</p>
	<div class="bsc-business__scroll">
		<table class="widefat striped"><thead><tr><th>Referencia</th><th>Desde</th><th>Valores anteriores → nuevos</th></tr></thead><tbody>
		<?php foreach ( array_slice( $preview['changes'], 0, 20 ) as $change ) :
			$target = $change['ref'];
			$prior = $book[ $kind ][ $target ][ $change['date'] ] ?? array();
			$diff = array();
			if ( isset( $prior['invoice'] ) ) {
				$diff[] = 'Antes · ' . $source( $prior['invoice'] );
			}
			if ( isset( $change['data']['invoice'] ) ) {
				$diff[] = $source( $change['data']['invoice'] );
			}
			foreach ( $fields as $field => $_ ) {
				$old = $prior[ $field ] ?? null;
				$new = $change['data'][ $field ];
				if ( $old !== $new ) {
					$diff[] = $labels[ $field ] . ' · ' . BSC_Business_Inputs::format( $field, $old ) . ' → ' . BSC_Business_Inputs::format( $field, $new );
				}
			}
			?>
			<tr><th scope="row"><?php echo esc_html( $target . ' · ' . $targets[ $target ] ); ?></th><td><?php echo esc_html( $change['date'] ); ?></td><td><?php echo esc_html( implode( ' / ', $diff ) ); ?></td></tr>
		<?php endforeach; ?>
		</tbody></table>
	</div>
	<form class="bsc-business__filters" method="post" action="<?php echo esc_url( $private_url ); ?>">
		<?php $nonce( $kind, 'confirm' ); ?>
		<input type="hidden" name="preview" value="<?php echo esc_attr( $token ); ?>">
		<button class="button button-primary">Confirmar y recalcular</button>
		<?php if ( ! empty( $preview['draft'] ) ) : ?>
			<a class="button" href="<?php echo esc_url( add_query_arg( 'draft', $token, $edit( 'cost' ) ) ); ?>">Editar factura</a>
		<?php endif; ?>
		<a class="button" href="<?php echo esc_url( $edit( $kind, $ref ) ); ?>">Cancelar</a>
	</form>
	<?php return; ?>
<?php elseif ( $token ) : ?>
	<p class="bsc-business__warning">La vista previa caducó o cambió el corte. Vuelve a revisar la información.</p>
<?php endif; ?>
<p><?php echo esc_html( $hints[ $kind ] ); ?></p>
<?php if ( 'cost' === $kind ) : ?>
	<details class="bsc-business__actions" <?php if ( $draft ) : ?>open<?php endif; ?>>
		<summary><strong>Calcular costos desde una factura de importación</strong></summary>
		<p>Usa una factura completa, con una sola moneda. El subtotal es el valor de la mercancía tras descuentos. Suma en gastos comunes el flete y demás cargos de entrada que aún no estén incluidos.</p>
		<form method="post" action="<?php echo esc_url( $private_url ); ?>">
			<?php $nonce( 'cost', 'invoice' ); ?>
			<div class="bsc-business__fields">
				<label>Código de factura o lote<input type="text" name="invoice[code]" maxlength="80" value="<?php echo esc_attr( $draft['code'] ?? '' ); ?>" required></label>
				<label>Aplicar costos desde<input type="date" name="invoice[date]" max="<?php echo esc_attr( $today ); ?>" value="<?php echo esc_attr( $draft['date'] ?? '' ); ?>" required></label>
				<label>Moneda de origen<input type="text" name="invoice[currency]" maxlength="3" placeholder="USD, KRW, COP…" value="<?php echo esc_attr( $draft['currency'] ?? '' ); ?>" required></label>
				<label>COP por unidad de moneda de origen<input type="text" inputmode="decimal" name="invoice[fx]" value="<?php echo esc_attr( $draft['fx'] ?? '' ); ?>" required></label>
				<label>Subtotal en moneda de origen<input type="text" inputmode="decimal" name="invoice[subtotal]" value="<?php echo esc_attr( $draft['subtotal'] ?? '' ); ?>" required></label>
				<label>Gastos comunes totales (COP)<input type="text" inputmode="decimal" name="invoice[shared]" value="<?php echo esc_attr( $draft['shared'] ?? '' ); ?>" required></label>
				<label>Repartir gastos según
					<select name="invoice[basis]" required>
						<option value="">Selecciona un criterio</option>
						<option value="value" <?php selected( $draft['basis'] ?? '', 'value' ); ?>>Valor de compra</option>
						<option value="units" <?php selected( $draft['basis'] ?? '', 'units' ); ?>>Número de unidades</option>
					</select>
				</label>
			</div>
			<label for="bsc-invoice-lines"><strong>Referencia, unidades e importe total de la línea en moneda de origen</strong></label>
			<p id="bsc-invoice-help">Pega tres columnas de Excel sin encabezados o sepáralas con punto y coma. Usa una línea por referencia, sin separadores de miles. La referencia que tienes abierta es <?php echo esc_html( $ref ); ?>.</p>
			<textarea class="large-text code" rows="5" id="bsc-invoice-lines" name="lines" aria-describedby="bsc-invoice-help" placeholder="P123;12;96,50&#10;P456;8;72" required><?php echo esc_textarea( $draft['lines'] ?? '' ); ?></textarea>
			<p><button class="button button-primary">Calcular y revisar factura</button></p>
		</form>
	</details>
<?php endif; ?>
<?php if ( 'budget' !== $kind ) : ?>
	<form class="bsc-business__filters" method="get">
		<input type="hidden" name="page" value="bsc-reports"><input type="hidden" name="tab" value="negocio"><input type="hidden" name="bi" value="costs">
		<input type="hidden" name="kind" value="<?php echo esc_attr( $kind ); ?>">
		<label>Elegir registro
			<select name="ref">
				<?php foreach ( $targets as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $key, $ref ); ?>><?php echo esc_html( $key . ' · ' . $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<button class="button">Abrir</button>
	</form>
<?php endif; ?>
<?php $values = BSC_Business_Inputs::values( $kind, $ref, $f, $book, $today ); ?>
<h3><?php echo esc_html( $ref . ' · ' . $targets[ $ref ] ); ?></h3>
<?php if ( isset( $book[ $kind ][ $ref ] ) ) : ?>
	<p class="bsc-business__warning">Estás viendo el registro vigente. Para un cambio de costo o tarifa que entra en vigor después, usa una fecha nueva. Mantener la misma fecha corrige el registro anterior.</p>
<?php endif; ?>
<form action="<?php echo esc_url( $private_url ); ?>" method="post">
	<?php $nonce( $kind, 'entry' ); ?>
	<input type="hidden" name="ref" value="<?php echo esc_attr( $ref ); ?>">
	<div class="bsc-business__fields">
		<label>Vigente desde
			<input type="date" name="date" required value="<?php echo esc_attr( $values['date'] ); ?>" max="<?php echo esc_attr( $today ); ?>" <?php wp_readonly( 'order', $kind ); ?>>
		</label>
		<?php foreach ( $fields as $field => $_ ) :
			$is_date = in_array( $field, array( 'expires', 'eta' ), true );
			$optional = 'order' === $kind || in_array( $field, array( 'eta', 'monthly' ), true );
			?>
			<label><?php echo esc_html( $labels[ $field ] ); ?>
				<input type="<?php echo $is_date ? 'date' : 'text'; ?>" name="fields[<?php echo esc_attr( $field ); ?>]" value="<?php echo esc_attr( $values[ $field ] ); ?>" <?php if ( ! $optional ) : ?>required<?php endif; ?> <?php if ( ! $is_date && 'supplier' !== $field ) : ?>inputmode="decimal"<?php endif; ?>>
			</label>
		<?php endforeach; ?>
	</div>
	<p><button class="button button-primary">Revisar datos</button></p>
</form>
<?php if ( ! empty( $book[ $kind ][ $ref ] ) ) : ?>
	<details><summary>Historial por fecha de vigencia</summary>
	<?php foreach ( $book[ $kind ][ $ref ] as $valid => $row ) :
		$parts = isset( $row['invoice'] ) ? array( $source( $row['invoice'] ) ) : array();
		foreach ( $fields as $field => $_ ) {
			$parts[] = $labels[ $field ] . ' · ' . BSC_Business_Inputs::format( $field, $row[ $field ] );
		}
		?>
		<p><strong><?php echo esc_html( $valid ); ?></strong> <?php echo esc_html( implode( ' / ', $parts ) ); ?></p>
	<?php endforeach; ?>
	</details>
<?php endif; ?>
<?php if ( 'budget' !== $kind ) : ?>
	<h3>Carga en lote</h3>
	<p>La plantilla incluye las referencias de este corte y los últimos datos guardados. Usa las columnas originales, fechas AAAA-MM-DD e importes sin separador de miles. Si el costo aplica a ventas anteriores, ajusta la fecha. Se ignoran filas sin valores.</p>
	<?php $download( $kind, 'Descargar plantilla CSV' ); ?>
	<form class="bsc-business__filters" method="post" enctype="multipart/form-data" action="<?php echo esc_url( $private_url ); ?>">
		<?php $nonce( $kind, 'upload' ); ?>
		<label>Archivo CSV en UTF-8, hasta 4 MB <input type="file" name="data" accept=".csv,text/csv" required></label>
		<button class="button">Validar archivo</button>
	</form>
<?php endif; ?>
