<?php
declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Inbox\Conversation;

interface ConversationStore {
    public function get(string $id): Conversation;
    public function saveIfVersion(Conversation $next, int $expected): bool;
}
