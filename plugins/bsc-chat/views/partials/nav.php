<?php
/**
 * Barra de navegación común del módulo (PANEL.md, sección 2).
 *
 * Variables: `$nav` (sección => pantallas, como devuelve Screens::navigation())
 * y `$current` (slug de la pantalla activa). Si `$nav` no llega, se consulta el
 * registro de pantallas. Cada sección aparece solo si la persona puede ver alguna
 * de sus pantallas; el enlace lleva a la primera.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

$sections = array(
	'inicio'           => 'Inicio',
	'conversaciones'   => 'Conversaciones',
	'campanas'         => 'Campañas',
	'automatizaciones' => 'Automatizaciones',
	'asistente'        => 'Asistente',
	'informes'         => 'Informes',
	'equipo'           => 'Equipo',
	'ajustes'          => 'Ajustes',
);
if ( ! isset( $nav ) ) {
	$nav = class_exists( '\BSC\Chat\Admin\Screens' ) ? \BSC\Chat\Admin\Screens::navigation() : array();
}
$current  = isset( $current ) ? (string) $current : '';
$sections = array_intersect_key( $sections, $nav );
?>
<nav class="bsc-chat-nav" aria-label="Chat BSC">
	<ul class="bsc-chat-nav__links">
		<?php
		foreach ( $sections as $key => $label ) :
			$first  = reset( $nav[ $key ] );
			$active = isset( $nav[ $key ][ $current ] );
			?>
			<li>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $first['slug'] ) ); ?>"<?php echo $active ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
			</li>
		<?php endforeach; ?>
	</ul>
	<label class="bsc-chat-nav__select">Sección
		<select data-nav-select>
			<?php
			foreach ( $sections as $key => $label ) :
				$first  = reset( $nav[ $key ] );
				$active = isset( $nav[ $key ][ $current ] );
				?>
				<option value="<?php echo esc_url( admin_url( 'admin.php?page=' . $first['slug'] ) ); ?>"<?php echo $active ? ' selected' : ''; ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
</nav>
