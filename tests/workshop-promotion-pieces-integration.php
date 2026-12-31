<?php
/**
 * CAP-12 / #170: every storefront piece that promotes workshops, checked with synthetic workshops.
 *
 * Pieces: agenda page (hero, next-date banner, cards, invitation), home carousel, header menu,
 * footer, ticket product page and search, chat offers, cart and form booking, the availability
 * email, the WhatsApp consult link and the page cache window. Scenarios: nothing bookable
 * (zero seats, past date, closed date), a next confirmed date, seats running out, and no workshop at all.
 *
 * Real workshops are hidden from every query during the run. Mail and network are blocked before
 * WordPress loads. Fixture posts, the ticket product, bookings, slides and options are deleted in finally.
 * Run with BSC_LOCAL_INTEGRATION=1.
 */
if ( 'cli' !== PHP_SAPI || '1' !== getenv( 'BSC_LOCAL_INTEGRATION' ) ) {
	exit( 1 );
}
$cap12_mail = array();
$GLOBALS['wp_filter']['pre_wp_mail'][ PHP_INT_MAX ][] = array(
	'function'      => static function ( $short, $atts ) use ( &$cap12_mail ) {
		$cap12_mail[] = array( 'subject' => (string) ( $atts['subject'] ?? '' ), 'message' => (string) ( $atts['message'] ?? '' ) );
		return true;
	},
	'accepted_args' => 2,
);
$GLOBALS['wp_filter']['pre_http_request'][ PHP_INT_MAX ][] = array( 'function' => static fn() => new WP_Error( 'blocked' ), 'accepted_args' => 0 );
require dirname( __DIR__, 4 ) . '/wp-load.php';
if ( 'bsc.local' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
	exit( 2 );
}
add_filter( 'pre_http_request', static fn() => new WP_Error( 'blocked' ), PHP_INT_MAX );

$ok = 0; $bad = 0;
$c = function ( $r, $d ) use ( &$ok, &$bad ) { echo ( $r ? 'PASS ' : 'FAIL ' ) . $d . PHP_EOL; $r ? $ok++ : $bad++; };

global $wpdb;
$table    = bsc_workshops_table();
$tag      = 'cap12p-' . strtolower( wp_generate_password( 6, false ) );
$now      = time();
$agenda   = bsc_workshops_public_url();
$visible  = array(); // Workshop ids the storefront may see during the run.
$fixtures = array( 'workshops' => array(), 'slides' => array(), 'products' => array() );
$rev      = get_option( 'bsc_workshops_availability_rev', null );
$cron     = array( 'bsc_workshops_mail_now' => wp_next_scheduled( 'bsc_workshops_mail_now' ) );

$only_fixtures = static function ( WP_Query $query ) use ( &$visible ): void {
	if ( 'bsc_workshop' === $query->get( 'post_type' ) ) {
		$query->set( 'post__in', $visible ? $visible : array( 0 ) );
	}
};
$only_fixture_posts = static function ( array $all ) use ( &$visible ): array {
	return array_values( array_filter( $all, static fn( $p ) => in_array( (int) $p->ID, $visible, true ) ) );
};

/** The rendered agenda page (template, header and footer). */
$render_page = static function (): string {
	ob_start();
	include get_template_directory() . '/page-talleres.php';
	return (string) ob_get_clean();
};
$render_home = static function (): string {
	sleep( 1 ); // bsc_workshops_public_availability() memoizes per second.
	ob_start();
	include get_template_directory() . '/components/swiper.php';
	return (string) ob_get_clean();
};
$dom = static function ( string $html ): DOMXPath {
	$doc = new DOMDocument();
	libxml_use_internal_errors( true );
	$doc->loadHTML( '<?xml encoding="utf-8"?>' . $html );
	libxml_clear_errors();
	return new DOMXPath( $doc );
};
$text = static fn( DOMNode $n ): string => trim( preg_replace( '/\s+/u', ' ', (string) $n->textContent ) );
/** Links and buttons a keyboard reaches: real elements, an href, a name. */
$keyboard_ok = static function ( DOMXPath $x, string $scope ) use ( $text ): array {
	$problems = array();
	foreach ( $x->query( $scope . '//a' ) as $a ) {
		if ( '' === trim( $a->getAttribute( 'href' ) ) ) {
			$problems[] = 'a sin href: ' . $text( $a );
		} elseif ( '' === $text( $a ) && '' === trim( $a->getAttribute( 'aria-label' ) ) && ! $x->query( './/img[@alt!=""]', $a )->length ) {
			$problems[] = 'a sin nombre: ' . $a->getAttribute( 'href' );
		}
	}
	foreach ( $x->query( $scope . '//button' ) as $b ) {
		if ( '' === $text( $b ) && '' === trim( $b->getAttribute( 'aria-label' ) ) ) {
			$problems[] = 'button sin nombre';
		}
	}
	foreach ( $x->query( $scope . '//*[@tabindex]' ) as $n ) {
		if ( (int) $n->getAttribute( 'tabindex' ) > 0 ) {
			$problems[] = 'tabindex positivo';
		}
	}
	foreach ( $x->query( $scope . '//*[@onclick][not(self::a or self::button or self::input)]' ) as $n ) {
		$problems[] = 'clic en elemento no enfocable';
	}
	return $problems;
};
/** Agenda links of a rendered piece, with their visible label. */
$agenda_links = static function ( DOMXPath $x, string $scope ) use ( $text ): array {
	$links = array();
	foreach ( $x->query( $scope . '//a[@href]' ) as $a ) {
		if ( bsc_workshops_is_agenda_link( $a->getAttribute( 'href' ) ) ) {
			$links[] = array( $text( $a ), $a->getAttribute( 'href' ) );
		}
	}
	return $links;
};
$chat_offers = static function ( int $workshop ): array {
	if ( ! class_exists( '\BSC\Chat\Infrastructure\Store\WorkshopCatalog' ) ) {
		return array( 'missing' );
	}
	$rows = array_filter( ( new \BSC\Chat\Infrastructure\Store\WorkshopCatalog() )->offers( 1 ), static fn( $o ) => $workshop === $o['workshop_id'] );
	return array_values( array_map( static fn( $o ) => array( $o['slot_key'], $o['start'] ), $rows ) );
};
$book = static function ( int $workshop, string $slot, int $seats, string $suffix ) use ( $wpdb, $table, $tag, $now ): bool {
	return 1 === $wpdb->insert( $table, array(
		'workshop_id' => $workshop, 'slot_key' => $slot, 'order_id' => 0, 'email_hash' => hash( 'sha256', $tag . $suffix ),
		'name' => 'Fixture', 'email' => '', 'seats' => $seats, 'amount' => 0, 'status' => 'confirmed', 'created_at' => $now,
	) );
};

add_action( 'pre_get_posts', $only_fixtures );
add_filter( 'bsc_workshops_availability_posts', $only_fixture_posts );
$switch_filter = static fn() => 0;
add_filter( 'pre_option_bsc_offer_schedule_enabled', $switch_filter );

try {
	$workshop = wp_insert_post( array( 'post_type' => 'bsc_workshop', 'post_title' => 'Taller ' . $tag, 'post_status' => 'publish', 'post_excerpt' => 'Fixture' ) );
	$fixtures['workshops'][] = $workshop;
	$visible = array( $workshop );
	$k = array( 'past' => wp_generate_uuid4(), 'full' => wp_generate_uuid4(), 'shut' => wp_generate_uuid4(), 'next' => wp_generate_uuid4(), 'later' => wp_generate_uuid4() );
	$start = array( 'past' => $now - DAY_IN_SECONDS, 'full' => $now + 2 * DAY_IN_SECONDS, 'shut' => $now + 3 * DAY_IN_SECONDS, 'next' => $now + 5 * DAY_IN_SECONDS, 'later' => $now + 9 * DAY_IN_SECONDS );
	$slot  = static fn( string $name, int $capacity, bool $open = true ) => array( 'label' => "Fecha {$name} {$tag}", 'capacity' => $capacity, 'start' => $start[ $name ], 'open' => $open );
	$closed_slots = array( $k['past'] => $slot( 'past', 5 ), $k['full'] => $slot( 'full', 1 ), $k['shut'] => $slot( 'shut', 4, false ) );
	update_post_meta( $workshop, '_bsc_workshop_settings', array( 'price' => 50000, 'venue' => 'Sede fixture', 'image' => 0, 'slots' => $closed_slots ) );
	$c( $book( $workshop, $k['full'], 1, '-full' ), 'fixture: the only seat of the upcoming date is taken' );

	// Home slides promoting workshops: booking label to WhatsApp with a date, and a neutral agenda link.
	foreach ( array(
		'promo'   => array( '_slide_button_text' => 'Reserva tu cupo', '_slide_button_link' => 'https://wa.link/clase', '_slide_subtitle' => 'Sábado ' . $tag ),
		'agenda'  => array( '_slide_button_text' => 'Conoce los talleres', '_slide_button_link' => $agenda . '?utm_source=home' ),
	) as $name => $meta ) {
		$id = wp_insert_post( array( 'post_type' => 'home_slide', 'post_title' => "Slide {$name} {$tag}", 'post_status' => 'publish', 'menu_order' => -1000 ) );
		foreach ( $meta as $key => $value ) {
			update_post_meta( $id, $key, $value );
		}
		$fixtures['slides'][ $name ] = $id;
	}

	/* ---------- 1. Nothing bookable: zero seats, past date, closed date ---------- */
	$a = bsc_workshops_public_availability( $now );
	$c( ! $a['open'] && 0 === $a['expires'], 'closed: zero seats, a past date and a closed date offer nothing' );

	$html = $render_page();
	$x    = $dom( $html );
	$main = '//main[@id="talleres"]';
	$c( '' !== $html && 1 === $x->query( $main )->length, 'closed: the agenda page renders' );
	$c( 0 === $x->query( $main . '//input[@name="slot"]' )->length && false === strpos( $html, '¡ Reservar !' ), 'closed: no card offers a date to book' );
	$c( false === strpos( $html, "Fecha past {$tag}" ) && false === strpos( $html, "Fecha full {$tag}" ) && false === strpos( $html, "Fecha shut {$tag}" ), 'closed: no edition date is printed' );
	$c( 0 === $x->query( $main . '//*[contains(@class,"bsc-workshops__next")]' )->length, 'closed: no "next workshop" countdown' );
	$c( false === stripos( $html, 'Quierooo asistir' ) && false === stripos( $html, 'Cupos muuuy limitados' ) && false === stripos( $html, 'Quiero ir a mi taller' ), 'closed: hero and invitation stop inviting to attend' );
	$c( false === stripos( $html, 'agotad' ), 'closed: no sold-out wording next to an invitation' );
	$hero = $x->query( $main . '//a[contains(@class,"bsc-workshops__hero-cta")]' )->item( 0 );
	$c( $hero && 'Avísame de nuevas fechas' === $text( $hero ) && '#talleres-agenda' === $hero->getAttribute( 'href' ), 'closed: hero asks for a notice and jumps to the agenda' );
	$consent = $x->query( $main . '//form[contains(@class,"bsc-workshops__booking")]//input[@name="consent"]' );
	$box     = $consent->item( 0 );
	$c( 1 === $consent->length && 'checkbox' === $box->getAttribute( 'type' ) && $box->hasAttribute( 'required' ) && ! $box->hasAttribute( 'checked' ) && 'yes' === $box->getAttribute( 'value' ), 'closed: the notice needs an explicit, unticked opt-in' );
	$c( $box && 'label' === $box->parentNode->nodeName && '' !== $text( $box->parentNode ), 'closed: the opt-in has a visible label' );
	$c( 0 === $x->query( $main . '//input[@type="hidden"][@name="consent"]' )->length, 'closed: no hidden consent signs anyone up' );
	$c( 2 === $x->query( $main . '//form[contains(@class,"bsc-workshops__booking")]//label/input[@name="name" or @name="email"]' )->length, 'closed: name and email fields are labelled' );
	$wa = $x->query( $main . '//a[contains(@class,"bsc-workshops__private-link")]' )->item( 0 );
	$c( $wa && preg_match( '#^https://(wa\.me|api\.whatsapp\.com)/#', $wa->getAttribute( 'href' ) ), 'closed: a WhatsApp consult stays available' );
	$problems = $keyboard_ok( $x, $main );
	$c( ! $problems, 'closed: agenda links and buttons are keyboard-reachable with a name' . ( $problems ? ' (' . implode( '; ', array_slice( $problems, 0, 3 ) ) . ')' : '' ) );

	// Header menu and footer: they name the workshops and lead to the agenda, never to a date.
	$menu   = array_values( array_filter( $agenda_links( $x, '//header' ), static fn( $l ) => '' !== $l[0] ) );
	$footer = $agenda_links( $x, '//footer' );
	$c( $menu && ! array_filter( $menu, static fn( $l ) => bsc_workshops_is_booking_label( $l[0] ) || str_contains( $l[1], '#' ) && ! str_ends_with( $l[1], '#talleres-agenda' ) ), 'menu: the workshops entry is a neutral link to the agenda' );
	$c( $footer && ! array_filter( $footer, static fn( $l ) => bsc_workshops_is_booking_label( $l[0] ) ), 'footer: the workshops link is neutral' );
	$front = (string) file_get_contents( get_template_directory() . '/front-page.php' );
	$c( 1 === preg_match( '#<a href="<\?php echo esc_url\( bsc_workshops_public_url\(\) \); \?>">([^<]+)</a>#', $front, $m ) && ! bsc_workshops_is_booking_label( $m[1] ), 'home: the discover block links to the agenda with a neutral label' );

	// Home carousel.
	$home = $render_home();
	$hx   = $dom( $home );
	$slide_buttons = static function ( DOMXPath $hx, string $title ) use ( $text ): array {
		$out = array();
		foreach ( $hx->query( '//*[contains(@class,"swiper-slide")]' ) as $s ) {
			if ( str_contains( $s->ownerDocument->saveHTML( $s ), $title ) ) {
				foreach ( $hx->query( './/a[@href]', $s ) as $a ) {
					$out[] = array( $text( $a ), $a->getAttribute( 'href' ) );
				}
			}
		}
		return $out;
	};
	$c( false === strpos( $home, 'Sábado ' . $tag ) && false === stripos( $home, 'Reserva tu cupo' ), 'home: the closed promotion drops its date and booking label' );
	$home_links = array_values( array_filter( $agenda_links( $hx, '' ), static fn( $l ) => '' !== $l[0] ) );
	$c( $home_links && ! array_filter( $home_links, static fn( $l ) => 'Avísame de nuevas fechas' !== $l[0] || ! str_ends_with( $l[1], '#talleres-agenda' ) ), 'home: workshop slides ask for a notice on the agenda' );
	$c( false === strpos( $home, 'wa.link/clase' ), 'home: the WhatsApp booking link is not offered' );

	// Chat, cart, form booking.
	$c( array() === $chat_offers( $workshop ), 'chat: no session is offered to quote or book' );
	$product = bsc_workshops_product( $workshop );
	$fixtures['products'][] = is_int( $product ) ? $product : 0;
	$c( is_int( $product ) && $product > 0, 'ticket product exists for the fixture' );
	foreach ( array( 'past', 'full', 'shut' ) as $name ) {
		$c( 0 === bsc_workshops_cart_available( array( 'product_id' => $product, 'bsc_workshop_slot' => $k[ $name ] ) ), "cart: the {$name} date holds zero bookable seats" );
		$c( 'full' === bsc_workshops_add_to_cart( $workshop, $k[ $name ], 1 ), "form: booking the {$name} date is refused" );
	}

	// Ticket product page and search.
	$ticket = wc_get_product( $product );
	$c( $ticket && 'hidden' === $ticket->get_catalog_visibility() && ! bsc_search_product_is_eligible( $ticket ), 'search: the ticket product is never listed' );
	$c( $ticket && 'not_public' === bsc_merchant_center_exclusion_reason( $ticket ), 'feed: the ticket product is not exported to ads' );
	$redirects = false;
	foreach ( $GLOBALS['wp_filter']['template_redirect']->callbacks ?? array() as $callbacks ) {
		foreach ( $callbacks as $cb ) {
			if ( $cb['function'] instanceof Closure && str_contains( (string) ( new ReflectionFunction( $cb['function'] ) )->getFileName(), 'talleres' . DIRECTORY_SEPARATOR . 'checkout.php' ) ) {
				$redirects = true;
			}
		}
	}
	$c( $redirects, 'product page: the ticket page sends visitors to the agenda instead of an add-to-cart' );

	// Availability email: nobody gets "Hay cupos" while nothing is bookable.
	$wait_email = $tag . '@example.invalid';
	$wpdb->insert( $table, array(
		'workshop_id' => $workshop, 'slot_key' => '', 'order_id' => 0, 'email_hash' => hash( 'sha256', $wait_email ), 'name' => 'Fixture',
		'email' => $wait_email, 'seats' => 0, 'amount' => 0, 'status' => 'waiting', 'created_at' => $now,
	) );
	$wait_id = (int) $wpdb->insert_id;
	bsc_workshops_queue_waiting( $workshop, bsc_workshops_settings( $workshop ) );
	$c( 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT mail_due FROM {$table} WHERE id = %d", $wait_id ) ), 'email: a closed workshop does not queue availability notices' );
	$wpdb->update( $table, array( 'mail_due' => $now - 1 ), array( 'id' => $wait_id ) );
	$before = count( $cap12_mail );
	bsc_workshops_send_due_mail( get_post( $workshop ), $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $wait_id ) ) );
	$c( count( $cap12_mail ) === $before && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT notice_sent FROM {$table} WHERE id = %d", $wait_id ) ), 'email: even a due notice is not sent without a bookable date' );

	// WhatsApp consult message: asks for information, promises no date.
	$wa_url = bsc_get_whatsapp_url( 'talleres' );
	parse_str( (string) wp_parse_url( $wa_url, PHP_URL_QUERY ), $wa_query );
	$wa_text = (string) ( $wa_query['text'] ?? '' );
	$c( str_contains( $wa_text, 'información' ) && ! preg_match( '/reserv|cupo|\d{1,2}\s+de\s+\p{L}+/iu', $wa_text ), 'whatsapp: the workshop message asks for information without promising a date' );

	/* ---------- 2. A next confirmed date ---------- */
	update_post_meta( $workshop, '_bsc_workshop_settings', array( 'price' => 50000, 'venue' => 'Sede fixture', 'image' => 0, 'slots' => $closed_slots + array(
		$k['later'] => $slot( 'later', 3 ),
		$k['next']  => $slot( 'next', 2 ),
	) ) );
	$a = bsc_workshops_public_availability( $now );
	$c( $a['open'] && $workshop === $a['workshop'] && $k['next'] === $a['slot'] && $start['next'] === $a['expires'], 'open: the next confirmed date is the one promoted' );
	$c( bsc_workshops_cache_ttl( 300, $start['next'] - 30 ) === 30 && bsc_workshops_cache_ttl( 300, $now ) <= 300, 'cache: the public window never outlives the promoted date' );

	$html = $render_page();
	$x    = $dom( $html );
	$next = $x->query( $main . '//*[contains(@class,"bsc-workshops__next")][@data-start]' )->item( 0 );
	$c( $next && (string) $start['next'] === $next->getAttribute( 'data-start' ), 'open: the countdown shows the next confirmed date' );
	$checked = $x->query( $main . '//input[@name="slot"][@checked]' );
	$c( 1 === $checked->length && $k['next'] === $checked->item( 0 )->getAttribute( 'value' ), 'open: the booking form preselects the next confirmed date' );
	$enabled = array();
	foreach ( $x->query( $main . '//input[@name="slot"][not(@disabled)]' ) as $input ) {
		$enabled[] = $input->getAttribute( 'value' );
	}
	sort( $enabled );
	$expected = array( $k['next'], $k['later'] );
	sort( $expected );
	$c( $expected === $enabled, 'open: only dates with seats can be picked (past, full and closed cannot)' );
	$c( false === strpos( $html, "Fecha past {$tag}" ), 'open: the past date is not listed' );
	$c( false !== strpos( $html, '¡ Reservar !' ) && false !== strpos( $html, 'Quierooo asistir' ), 'open: the agenda invites to book' );
	$hero = $x->query( $main . '//a[contains(@class,"bsc-workshops__hero-cta")]' )->item( 0 );
	$c( $hero && '#talleres-agenda' === $hero->getAttribute( 'href' ), 'open: the hero leads to the agenda' );
	$problems = $keyboard_ok( $x, $main );
	$c( ! $problems, 'open: agenda links and buttons are keyboard-reachable with a name' . ( $problems ? ' (' . implode( '; ', array_slice( $problems, 0, 3 ) ) . ')' : '' ) );
	$radios = $x->query( $main . '//label[contains(@class,"bsc-workshops__slot")]/input[@type="radio"]' );
	$c( $radios->length >= 2, 'open: dates are native radio buttons inside their label' );

	$home       = $render_home();
	$home_links = array_values( array_filter( $agenda_links( $dom( $home ), '' ), static fn( $l ) => '' !== $l[0] ) );
	$c( $home_links && ! array_filter( $home_links, static fn( $l ) => ! str_contains( $l[1], 'talleres-agenda' ) && ! str_contains( $l[1], 'utm_source=home' ) ), 'home: workshop slides lead to the agenda' );
	$c( (bool) array_filter( $home_links, static fn( $l ) => 'Ver fechas y cupos' === $l[0] && str_ends_with( $l[1], '#talleres-agenda' ) ), 'home: the booking slide now offers the dates on the agenda' );
	$c( (bool) array_filter( $home_links, static fn( $l ) => 'Conoce los talleres' === $l[0] ), 'home: a neutral agenda slide keeps its own label' );

	$offers = $chat_offers( $workshop );
	usort( $offers, static fn( $p, $q ) => $p[1] <=> $q[1] );
	$c( array( array( $k['next'], $start['next'] ), array( $k['later'], $start['later'] ) ) === $offers, 'chat: only the bookable dates are offered, the next one first' );

	bsc_workshops_queue_waiting( $workshop, bsc_workshops_settings( $workshop ) );
	$due = (int) $wpdb->get_var( $wpdb->prepare( "SELECT mail_due FROM {$table} WHERE id = %d", $wait_id ) );
	$c( $due > 0, 'email: an open date queues the notice for whoever asked for it' );
	$before = count( $cap12_mail );
	bsc_workshops_send_due_mail( get_post( $workshop ), $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE id = %d", $wait_id ) ) );
	$mail = $cap12_mail[ $before ] ?? null;
	$c( $mail && str_starts_with( $mail['subject'], 'Hay cupos disponibles' ) && str_contains( $mail['message'], 'talleres' ) && str_contains( $mail['message'], 'Ver agenda' ), 'email: the notice links to the agenda (blocked, not delivered)' );

	/* ---------- 3. Seats run out and the promotion moves or closes ---------- */
	$fired = array();
	add_action( 'bsc_workshops_availability_changed', static function ( $reason ) use ( &$fired ) { $fired[] = $reason; } );
	$c( $book( $workshop, $k['next'], 2, '-next' ), 'fixture: the next date sells out' );
	bsc_workshops_availability_changed( 'order_status' );
	$a = bsc_workshops_public_availability( $now );
	$c( $a['open'] && $k['later'] === $a['slot'] && $start['later'] === $a['expires'] && array( 'order_status' ) === $fired, 'sold out: cache layers are notified and the promotion moves to the following date' );
	$html = $render_page();
	$x    = $dom( $html );
	$next = $x->query( $main . '//*[contains(@class,"bsc-workshops__next")][@data-start]' )->item( 0 );
	$checked = $x->query( $main . '//input[@name="slot"][@checked]' );
	$c( $next && (string) $start['later'] === $next->getAttribute( 'data-start' ) && 1 === $checked->length && $k['later'] === $checked->item( 0 )->getAttribute( 'value' ), 'sold out: agenda countdown and form now point to the following date' );
	$c( 1 === $x->query( $main . '//input[@name="slot"][@value="' . $k['next'] . '"][@disabled]' )->length, 'sold out: the full date cannot be picked' );
	$c( 'full' === bsc_workshops_add_to_cart( $workshop, $k['next'], 1 ), 'sold out: booking the full date is refused' );
	$c( array( array( $k['later'], $start['later'] ) ) === $chat_offers( $workshop ), 'sold out: the chat drops the full date' );

	$c( ! bsc_workshops_availability_from( array( $workshop => array( 'settings' => bsc_workshops_settings( $workshop ), 'counts' => bsc_workshops_counts( $workshop ) ) ), $start['later'] + 1 )['open'], 'date passed: once the last date starts nothing is offered' );
	$c( 10 === bsc_workshops_cache_ttl( 300, $start['later'] - 10 ), 'date passed: the cache window ends when the date starts' );

	$c( $book( $workshop, $k['later'], 3, '-later' ), 'fixture: the last date sells out' );
	$a = bsc_workshops_public_availability( $now );
	$html = $render_page();
	$c( ! $a['open'] && false === strpos( $html, '¡ Reservar !' ) && false !== strpos( $html, 'Avísame de nuevas fechas' ), 'all sold out: the agenda falls back to the notice' );
	$c( false !== stripos( $render_home(), 'Avísame de nuevas fechas' ), 'all sold out: the home carousel falls back to the notice' );

	/* ---------- 4. No workshop published at all ---------- */
	$visible = array();
	$html = $render_page();
	$x    = $dom( $html );
	$wa   = $x->query( $main . '//*[contains(@class,"bsc-workshops__empty")]//a' )->item( 0 );
	$hero = $x->query( $main . '//a[contains(@class,"bsc-workshops__hero-cta")]' )->item( 0 );
	$c( $wa && 'Consultar por WhatsApp' === $text( $wa ) && preg_match( '#^https://(wa\.me|api\.whatsapp\.com)/#', $wa->getAttribute( 'href' ) ), 'no date: the agenda offers a WhatsApp consult' );
	$c( $hero && 'Consultar próximas fechas' === $text( $hero ) && 0 === $x->query( $main . '//form' )->length, 'no date: no form, the hero offers to consult' );
	$c( false !== stripos( $render_home(), 'Avísame de nuevas fechas' ), 'no date: the home carousel never invites to book' );
} catch ( Throwable $error ) {
	$c( false, 'unexpected error: ' . get_class( $error ) . ' ' . $error->getMessage() . ' @' . basename( $error->getFile() ) . ':' . $error->getLine() );
} finally {
	remove_action( 'pre_get_posts', $only_fixtures );
	remove_filter( 'bsc_workshops_availability_posts', $only_fixture_posts );
	remove_filter( 'pre_option_bsc_offer_schedule_enabled', $switch_filter );
	foreach ( $fixtures['slides'] as $id ) {
		wp_delete_post( $id, true );
	}
	foreach ( $fixtures['products'] as $id ) {
		if ( $id && ( $p = wc_get_product( $id ) ) ) {
			$p->delete( true );
		}
	}
	foreach ( $fixtures['workshops'] as $id ) {
		$wpdb->delete( $table, array( 'workshop_id' => $id ) );
		wp_delete_post( $id, true );
	}
	if ( function_exists( 'WC' ) && WC()->cart ) {
		WC()->cart->empty_cart();
	}
	null === $rev ? delete_option( 'bsc_workshops_availability_rev' ) : update_option( 'bsc_workshops_availability_rev', $rev, false );
	if ( ! $cron['bsc_workshops_mail_now'] ) {
		wp_clear_scheduled_hook( 'bsc_workshops_mail_now' );
	}
	$left = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_title LIKE %s", '%' . $wpdb->esc_like( $tag ) . '%' ) );
	$c( 0 === $left && 0 === (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE email_hash IN (%s,%s,%s,%s)", hash( 'sha256', $tag . '-full' ), hash( 'sha256', $tag . '-next' ), hash( 'sha256', $tag . '-later' ), hash( 'sha256', $tag . '@example.invalid' ) ) ), 'cleanup: fixtures removed' );
}
echo "$ok passed, $bad failed" . PHP_EOL;
exit( $bad ? 1 : 0 );
