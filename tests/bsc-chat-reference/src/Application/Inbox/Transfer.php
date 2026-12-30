<?php
declare(strict_types=1);

namespace BSC\Chat\Application\Inbox;

use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Ports\ConversationStore;

final readonly class Transfer {
    public function __construct(private ConversationStore $threads) {}

    // El controlador ya autenticó al actor. El almacén se limita a su equipo.
    public function take(string $id, int $version, int $actor): Conversation {
        $current = $this->threads->get($id);
        if ($current->version !== $version) {
            throw new \DomainException('stale_thread');
        }
        return $this->commit($current->take($actor), $version);
    }

    public function request(string $id): Conversation {
        $current = $this->threads->get($id);
        $next = $current->requestHuman();
        return $next === $current ? $current : $this->commit($next, $current->version);
    }

    private function commit(Conversation $next, int $expected): Conversation {
        if (!$this->threads->saveIfVersion($next, $expected)) {
            throw new \DomainException('stale_thread');
        }
        return $next;
    }
}
