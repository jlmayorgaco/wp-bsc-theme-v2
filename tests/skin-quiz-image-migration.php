<?php
/**
 * Skin Quiz selfie lifecycle with synthetic images: interrupted/resumed migration,
 * permissions, retention and erasure. Uses its own table prefix, temp folders and
 * restores every option it touches. Never run against a live store.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 'Set BSC_LOCAL_INTEGRATION=1 in a local WordPress installation.' );
}
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 'Local site required.' );
}
if ( defined( 'BSC_SKIN_QUIZ_PRIVATE_DIR' ) ) {
	exit( 'BSC_SKIN_QUIZ_PRIVATE_DIR is already defined; refusing to use a real private folder.' );
}

$failures = array();
$checks   = 0;
function sq_check( $condition, string $label ): void {
	global $checks, $failures;
	++$checks;
	echo ( $condition ? 'PASS ' : 'FAIL ' ) . $label . PHP_EOL;
	if ( ! $condition ) { $failures[] = $label; }
}
function sq_rrmdir( string $dir ): void {
	if ( ! is_dir( $dir ) ) { return; }
	foreach ( scandir( $dir ) as $item ) {
		if ( '.' === $item || '..' === $item ) { continue; }
		$path = $dir . '/' . $item;
		is_dir( $path ) ? sq_rrmdir( $path ) : unlink( $path );
	}
	rmdir( $dir );
}
function sq_files( string $dir ): array {
	$out = array();
	foreach ( is_dir( $dir ) ? scandir( $dir ) : array() as $item ) {
		if ( '.' !== $item && '..' !== $item && 'index.php' !== $item && is_file( $dir . '/' . $item ) ) { $out[] = $item; }
	}
	sort( $out );
	return $out;
}

$S     = 'BSC_Growth_Skin_Quiz_Store';
$root  = rtrim( str_replace( '\\', '/', (string) ( getenv( 'BSC_TEST_TMP' ) ?: sys_get_temp_dir() ) ), '/' ) . '/bsc-sq313-' . bin2hex( random_bytes( 4 ) );
$uploads = $root . '/uploads';
$legacy  = $uploads . '/bsc-private/skin-quiz';
$private = $root . '/private/skin-quiz';
mkdir( $legacy, 0777, true );
define( 'BSC_SKIN_QUIZ_PRIVATE_DIR', $private );

global $wpdb;
$old_prefix = $wpdb->prefix;
$option_keys = array( 'bsc_skin_quiz_migration_cursor', 'bsc_skin_quiz_private_migration_2_done', 'bsc_skin_quiz_migration_error', 'bsc_skin_quiz_migration_pending_unlink', 'bsc_skin_quiz_submissions', 'bsc_skin_quiz_photo_retention_days' );
$snapshot = array();
foreach ( $option_keys as $key ) { $snapshot[ $key ] = get_option( $key, '__absent__' ); }
foreach ( $option_keys as $key ) { delete_option( $key ); }

add_filter( 'upload_dir', static function ( $dirs ) use ( $uploads ) {
	$dirs['basedir'] = $uploads; $dirs['path'] = $uploads; return $dirs;
}, PHP_INT_MAX );
add_filter( 'pre_schedule_event', '__return_true', PHP_INT_MAX );
$wpdb->prefix = 'zz313_';
$tables = array( $S::runs_table(), $S::events_table() );

try {
	$install = new ReflectionMethod( $S, 'install_tables' );
	$install->setAccessible( true );
	$install->invoke( null );
	sq_check( $wpdb->get_var( "SHOW TABLES LIKE '" . $S::runs_table() . "'" ) === $S::runs_table(), 'isolated test table exists' );

	$img = static function ( int $n ) {
		$im = imagecreatetruecolor( 8, 8 );
		imagefill( $im, 0, 0, imagecolorallocate( $im, $n * 20, 80, 120 ) );
		ob_start(); imagejpeg( $im ); return ob_get_clean();
	};
	$insert = static function ( string $path, string $expires = '2999-01-01 00:00:00' ) use ( $wpdb, $S ) {
		$wpdb->insert( $S::runs_table(), array( 'created_at' => '2026-01-01 00:00:00', 'expires_at' => $expires, 'image_path' => $path, 'image_mime' => 'image/jpeg', 'answers_json' => '{}', 'ai_json' => '{}' ) );
		return (int) $wpdb->insert_id;
	};

	// 1. Interrupted / resumed migration without loss or duplication.
	$ids = $hashes = array();
	for ( $i = 1; $i <= 5; $i++ ) {
		$path = "{$legacy}/selfie-{$i}.jpg";
		file_put_contents( $path, $img( $i ) );
		$id = $insert( $path );
		$ids[] = $id; $hashes[ $id ] = hash_file( 'sha256', $path );
	}
	// Crash 1: process dies on the DB update of the 3rd row (after the file copy).
	$updates = 0;
	$crash = static function ( $query ) use ( &$updates ) {
		if ( str_contains( $query, 'UPDATE' ) && str_contains( $query, 'bsc_skin_quiz_runs' ) && str_contains( $query, 'image_path' ) && 3 === ++$updates ) {
			throw new RuntimeException( 'simulated crash' );
		}
		return $query;
	};
	add_filter( 'query', $crash );
	try { $S::migrate_legacy_images(); sq_check( false, 'simulated crash interrupts the batch' ); } catch ( RuntimeException $e ) { sq_check( true, 'simulated crash interrupts the batch' ); }
	remove_filter( 'query', $crash );
	sq_check( ! get_option( 'bsc_skin_quiz_private_migration_2_done' ), 'migration not marked done after crash' );
	sq_check( 2 === (int) get_option( 'bsc_skin_quiz_migration_cursor' ) || $ids[1] === (int) get_option( 'bsc_skin_quiz_migration_cursor' ), 'cursor stays on last verified row' );
	sq_check( 3 === count( sq_files( $legacy ) ), 'unmigrated legacy files still present (no loss)' );

	// Crash 2 on resume: the public copy cannot be removed after the DB commit.
	$block = static function ( $file ) use ( $legacy ) { return str_contains( wp_normalize_path( (string) $file ), 'selfie-3.jpg' ) ? '' : $file; };
	add_filter( 'wp_delete_file', $block );
	$S::migrate_legacy_images();
	remove_filter( 'wp_delete_file', $block );
	sq_check( (bool) get_option( 'bsc_skin_quiz_migration_error' ), 'stuck unlink is reported' );
	sq_check( ! empty( get_option( 'bsc_skin_quiz_migration_pending_unlink' ) ), 'pending unlink recorded for resume' );
	// Final resume.
	$S::migrate_legacy_images();
	sq_check( (bool) get_option( 'bsc_skin_quiz_private_migration_2_done' ), 'migration completes after resume' );
	sq_check( ! get_option( 'bsc_skin_quiz_migration_pending_unlink' ) && ! get_option( 'bsc_skin_quiz_migration_error' ), 'no pending state or error remains' );
	sq_check( array() === sq_files( $legacy ), 'no selfie left in the public legacy folder' );
	$private_files = sq_files( $private );
	sq_check( 5 === count( $private_files ), 'exactly one private copy per run (no duplicates, no loss)' );
	$all_ok = true;
	foreach ( $ids as $id ) {
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT image_path FROM ' . $S::runs_table() . ' WHERE id = %d', $id ), ARRAY_A );
		if ( ! is_file( $row['image_path'] ) || hash_file( 'sha256', $row['image_path'] ) !== $hashes[ $id ] || ! str_starts_with( wp_normalize_path( $row['image_path'] ), wp_normalize_path( $private ) . '/' ) ) { $all_ok = false; }
	}
	sq_check( $all_ok, 'every row points to an identical private copy' );
	// Re-running a finished migration is a no-op.
	$S::migrate_legacy_images();
	sq_check( 5 === count( sq_files( $private ) ), 'repeat run does not duplicate files' );

	// 2. Permissions and layout.
	sq_check( ! str_starts_with( wp_normalize_path( $private ), wp_normalize_path( ABSPATH ) ), 'private folder is outside the web root' );
	sq_check( is_file( $private . '/index.php' ), 'private folder has an index guard' );
	if ( '\\' !== DIRECTORY_SEPARATOR ) {
		$bad = array();
		foreach ( $private_files as $f ) { if ( ( fileperms( $private . '/' . $f ) & 0077 ) ) { $bad[] = $f; } }
		sq_check( ! $bad, 'migrated selfies are owner-only (0600)' );
		sq_check( 0700 === ( fileperms( $private ) & 0777 ), 'private folder is 0700' );
	} else {
		echo 'SKIP POSIX permission bits (Windows host)' . PHP_EOL;
	}
	$is_safe = new ReflectionMethod( $S, 'is_safe_private_path' );
	$is_safe->setAccessible( true );
	file_put_contents( $root . '/outside.jpg', 'x' );
	sq_check( ! $is_safe->invoke( null, $root . '/outside.jpg' ) && ! $is_safe->invoke( null, $private . '/../outside.jpg' ), 'paths outside the private folder are rejected' );

	// 3. Retention: expired rows lose row and file; fresh rows keep both.
	$expired_private = $private . '/expired.jpg'; file_put_contents( $expired_private, $img( 1 ) );
	$expired_id = $insert( $expired_private, '2000-01-01 00:00:00' );
	$legacy_expired = $legacy . '/expired-legacy.jpg'; file_put_contents( $legacy_expired, $img( 2 ) );
	$legacy_id = $insert( $legacy_expired, '2000-01-01 00:00:00' );
	$fresh = $ids[0];
	$fresh_path = $wpdb->get_var( $wpdb->prepare( 'SELECT image_path FROM ' . $S::runs_table() . ' WHERE id = %d', $fresh ) );
	$S::cleanup_expired_runs();
	$exists = static fn( int $id ) => (bool) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . $S::runs_table() . ' WHERE id = %d', $id ) );
	sq_check( ! $exists( $expired_id ) && ! file_exists( $expired_private ), 'expired private selfie: row and file deleted' );
	sq_check( ! $exists( $legacy_id ) && ! file_exists( $legacy_expired ), 'expired unmigrated (legacy) selfie: row and file deleted' );
	sq_check( $exists( $fresh ) && is_file( $fresh_path ), 'non-expired selfie is kept' );
	// Row whose file is already gone must not block retention.
	$gone_id = $insert( $private . '/never-existed.jpg', '2000-01-01 00:00:00' );
	$S::cleanup_expired_runs();
	sq_check( ! $exists( $gone_id ), 'expired row with missing file is still deleted' );
	// A path outside every allowed folder is never unlinked.
	$outside_id = $insert( $root . '/outside.jpg', '2000-01-01 00:00:00' );
	$S::cleanup_expired_runs();
	sq_check( $exists( $outside_id ) && is_file( $root . '/outside.jpg' ), 'file outside private/legacy folders is not touched' );
	$wpdb->delete( $S::runs_table(), array( 'id' => $outside_id ) );

	// 4. Erasure of a run during an interrupted migration leaves no orphan.
	$wpdb->query( 'DELETE FROM ' . $S::runs_table() );
	foreach ( sq_files( $private ) as $f ) { unlink( $private . '/' . $f ); }
	delete_option( 'bsc_skin_quiz_private_migration_2_done' );
	$path = "{$legacy}/erase-me.jpg"; file_put_contents( $path, $img( 3 ) );
	$erase_id = $insert( $path );
	$updates = 0;
	$crash = static function ( $query ) use ( &$updates ) {
		if ( str_contains( $query, 'UPDATE' ) && str_contains( $query, 'image_path' ) ) { throw new RuntimeException( 'simulated crash' ); }
		return $query;
	};
	add_filter( 'query', $crash );
	try { $S::migrate_legacy_images(); } catch ( RuntimeException $e ) { /* expected */ }
	remove_filter( 'query', $crash );
	sq_check( 1 === count( sq_files( $private ) ) && is_file( $path ), 'crash after copy leaves the original and one private copy' );
	sq_check( true === $S::delete_run( $erase_id ), 'erasing the run succeeds' );
	sq_check( array() === sq_files( $private ) && array() === sq_files( $legacy ), 'erase mid-migration leaves no selfie file anywhere' );
	$S::migrate_legacy_images();
	sq_check( (bool) get_option( 'bsc_skin_quiz_private_migration_2_done' ) && ! get_option( 'bsc_skin_quiz_migration_pending_unlink' ), 'migration unblocks after the run was erased' );

	// 5. Pending unlink whose row vanished (erased by another path) must not block forever.
	delete_option( 'bsc_skin_quiz_private_migration_2_done' );
	$path = "{$legacy}/ghost.jpg"; file_put_contents( $path, $img( 4 ) );
	$ghost_new = $private . '/legacy-9999-ghost.jpg'; copy( $path, $ghost_new );
	update_option( 'bsc_skin_quiz_migration_pending_unlink', array( 'old' => $path, 'new' => $ghost_new, 'id' => 9999 ), false );
	$S::migrate_legacy_images();
	sq_check( ! file_exists( $path ) && ! file_exists( $ghost_new ) && ! get_option( 'bsc_skin_quiz_migration_pending_unlink' ) && (bool) get_option( 'bsc_skin_quiz_private_migration_2_done' ), 'orphaned pending state is cleaned and migration finishes' );

	// 6. A missing source must stop the cursor. Restoring the original must resume the same row.
	delete_option( 'bsc_skin_quiz_private_migration_2_done' );
	$path = "{$legacy}/recover.jpg";
	$recover_id = $insert( $path );
	$cursor = (int) get_option( 'bsc_skin_quiz_migration_cursor' );
	$S::migrate_legacy_images();
	sq_check( ! get_option( 'bsc_skin_quiz_private_migration_2_done' ) && $cursor === (int) get_option( 'bsc_skin_quiz_migration_cursor' ), 'missing source does not skip the affected run' );
	sq_check( str_contains( (string) get_option( 'bsc_skin_quiz_migration_error' ), 'rutina ' . $recover_id ), 'operator can identify the blocked run' );
	$original = $img( 6 );
	file_put_contents( $path, $original );
	$S::migrate_legacy_images();
	$restored = $wpdb->get_var( $wpdb->prepare( 'SELECT image_path FROM ' . $S::runs_table() . ' WHERE id = %d', $recover_id ) );
	sq_check( ! file_exists( $path ) && is_file( $restored ) && $original === file_get_contents( $restored ), 'restoring a missing original resumes migration without loss' );
	sq_check( get_option( 'bsc_skin_quiz_private_migration_2_done' ) && ! get_option( 'bsc_skin_quiz_migration_error' ), 'successful recovery clears the error' );

	// 7. Image support actually installed (selfie validation uses getimagesize, no Imagick needed).
	echo 'INFO imagick=' . ( extension_loaded( 'imagick' ) ? 'yes' : 'no' ) . ' gd=' . ( extension_loaded( 'gd' ) ? 'yes' : 'no' ) . PHP_EOL;
	$gd = function_exists( 'gd_info' ) ? gd_info() : array();
	sq_check( ! empty( $gd['JPEG Support'] ) && ! empty( $gd['PNG Support'] ) && ! empty( $gd['WebP Support'] ), 'GD handles JPEG, PNG and WebP (the three accepted selfie types)' );
} finally {
	foreach ( $tables as $table ) { $wpdb->query( "DROP TABLE IF EXISTS {$table}" ); }
	$wpdb->prefix = $old_prefix;
	foreach ( $option_keys as $key ) {
		if ( '__absent__' === $snapshot[ $key ] ) { delete_option( $key ); } else { update_option( $key, $snapshot[ $key ], false ); }
	}
	sq_rrmdir( $root );
}
echo PHP_EOL . ( $failures ? 'FAILED ' . count( $failures ) . ' of ' . $checks : 'OK ' . $checks . ' checks' ) . PHP_EOL;
exit( $failures ? 1 : 0 );
