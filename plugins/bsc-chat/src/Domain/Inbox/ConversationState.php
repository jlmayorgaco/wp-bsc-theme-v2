<?php
/**
 * Estados del hilo.
 *
 * @package BSC\Chat
 */

declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

enum ConversationState: string {
	case Bot      = 'bot';
	case Waiting  = 'waiting';
	case Human    = 'human';
	case Resolved = 'resolved';
}
