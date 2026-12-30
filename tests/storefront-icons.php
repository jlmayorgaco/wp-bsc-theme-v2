<?php
/**
 * Regression test for the Font Awesome subset (#314).
 *
 * Every fa-* class written in templates, scripts or plugins must be defined in the stylesheet the
 * storefront actually loads, and that stylesheet must stay much smaller than the full Font Awesome one.
 *
 * Run with: php tests/storefront-icons.php
 */

$root = dirname( __DIR__ );

function bsc_icons_assert( bool $ok, string $label ): void {
	if ( ! $ok ) {
		fwrite( STDERR, "FAIL $label\n" );
		exit( 1 );
	}
	echo "PASS $label\n";
}

// The enqueue must point at the trimmed stylesheet, not at the full one.
$enqueue = (string) file_get_contents( $root . '/scripts/script_init.php' );
bsc_icons_assert( false !== strpos( $enqueue, 'vendor/fontawesome/bsc-icons.min.css' ), 'The storefront enqueues the trimmed Font Awesome CSS' );
bsc_icons_assert( false === strpos( $enqueue, "'/vendor/fontawesome/all.min.css'" ), 'The storefront no longer enqueues the full Font Awesome CSS' );

$shipped = $root . '/vendor/fontawesome/bsc-icons.min.css';
$full    = $root . '/vendor/fontawesome/all.min.css';
bsc_icons_assert( is_file( $shipped ) && is_file( $full ), 'Both the trimmed and the source stylesheet exist' );
$css = (string) file_get_contents( $shipped );

// Icon classes defined by the shipped CSS (selectors of ".fa-name:before" rules).
preg_match_all( '/\.(fa-[a-z0-9-]+):before/', $css, $defined );
$defined = array_flip( $defined[1] );

// Inventory of every fa-* class used in the theme and its plugins.
$skip_dirs = array( 'node_modules', 'vendor', 'php-vendor', 'tests', 'output', 'docs', '.git', 'sass', 'cicd', 'tools' );
$used      = array();
$iterator  = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
		static function ( SplFileInfo $file ) use ( $skip_dirs ): bool {
			return ! $file->isDir() || ! in_array( $file->getFilename(), $skip_dirs, true );
		}
	)
);
foreach ( $iterator as $file ) {
	if ( ! in_array( $file->getExtension(), array( 'php', 'js' ), true ) || str_ends_with( $file->getFilename(), '.min.js' ) ) {
		continue;
	}
	if ( preg_match_all( '/(?<![\w-])(fa-[a-z][a-z0-9-]*)/', (string) file_get_contents( $file->getPathname() ), $matches ) ) {
		foreach ( $matches[1] as $name ) {
			$used[ $name ][] = substr( $file->getPathname(), strlen( $root ) + 1 );
		}
	}
}
// Style-modifier classes of the base CSS, not glyphs.
$modifiers = array( 'fa-solid-900', 'fa-regular-400', 'fa-brands-400', 'fa-v4compatibility' );
$used      = array_diff_key( $used, array_flip( $modifiers ) );
bsc_icons_assert( count( $used ) >= 20, 'The inventory finds the icons in use (' . count( $used ) . ')' );

$missing = array();
foreach ( $used as $name => $files ) {
	if ( ! isset( $defined[ $name ] ) && ! preg_match( '/\.' . preg_quote( $name, '/' ) . '[{,.:\s]/', $css ) ) {
		$missing[] = $name . ' (' . $files[0] . ')';
	}
}
bsc_icons_assert( array() === $missing, 'Every fa-* class used in templates is defined in the shipped CSS' . ( $missing ? ': ' . implode( ', ', $missing ) : '' ) );

// Icons the storefront renders by name from PHP/JS logic (hearts, password eye, columns of the menu).
foreach ( array( 'fa-heart', 'fa-eye', 'fa-eye-slash', 'fa-angle-down', 'fa-angle-up', 'fa-whatsapp', 'fa-instagram', 'fa-tiktok', 'fa-truck', 'fa-circle-check' ) as $name ) {
	bsc_icons_assert( isset( $defined[ $name ] ), "Storefront icon $name is defined" );
}
// The style families and their glyph fonts must still resolve.
foreach ( array( 'Font Awesome 6 Free', 'Font Awesome 6 Brands' ) as $family ) {
	bsc_icons_assert( false !== strpos( $css, '@font-face{font-family:"' . $family . '"' ), "The $family @font-face is kept" );
}
preg_match_all( '/url\(\.\.\/webfonts\/([^)]+)\)/', $css, $fonts );
foreach ( $fonts[1] as $font ) {
	bsc_icons_assert( is_file( $root . '/vendor/webfonts/' . $font ), "Referenced webfont $font exists" );
}
bsc_icons_assert( false === strpos( $css, '.ttf' ), 'The trimmed CSS does not reference TTF fallbacks' );
bsc_icons_assert( false === strpos( $css, 'Font Awesome 5' ) && false === strpos( $css, '"FontAwesome"' ), 'The trimmed CSS drops the Font Awesome 5 and v4 families' );

$before = filesize( $full );
$after  = filesize( $shipped );
echo "INFO Font Awesome CSS: $before bytes before, $after bytes after\n";
bsc_icons_assert( $after < $before * 0.25, 'The trimmed CSS is under a quarter of the full CSS' );

// Only the families the storefront needs are loaded from fonts/ (the dlicon set is not referenced by any bundle).
foreach ( array( 'style.css', 'storefront-landing.css', 'woocommerce.css' ) as $bundle ) {
	$text = (string) file_get_contents( $root . '/' . $bundle );
	bsc_icons_assert( false === strpos( $text, 'dlicon' ), "$bundle does not load the unused dlicon font" );
	bsc_icons_assert( 0 === preg_match( '#fonts\.(?:googleapis|gstatic)\.com#', $text ), "$bundle loads no Google Fonts" );
}
