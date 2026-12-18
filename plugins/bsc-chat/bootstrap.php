<?php
/**
 * Register the chat module with WordPress.
 *
 * @package BSC_Chat
 */

declare(strict_types=1);

namespace BSC\Chat;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/src/Module.php';
require_once __DIR__ . '/src/Infrastructure/Security/Secrets.php';

Module::register();
