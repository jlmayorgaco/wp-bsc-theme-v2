<?php
/** Bandeja local de atención y simulador de WhatsApp e Instagram. */

namespace BSC\Chat_Demo;

defined( 'ABSPATH' ) || exit;

if ( ! is_admin() || ( 'production' === wp_get_environment_type() && ! ( defined( 'BSC_CHAT_DEMO_ENABLED' ) && BSC_CHAT_DEMO_ENABLED ) ) ) {
	return;
}

require_once __DIR__ . '/assistant.php';
require_once __DIR__ . '/inbox.php';
require_once __DIR__ . '/admin.php';

Admin::register();
