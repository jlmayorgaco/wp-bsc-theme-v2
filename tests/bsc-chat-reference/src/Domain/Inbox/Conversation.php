<?php
declare(strict_types=1);

namespace BSC\Chat\Domain\Inbox;

final readonly class Conversation {
    public function __construct(
        public string $id, public string $state, public ?int $owner,
        public int $version, public int $generation,
    ) {
        if (!in_array($state, ['bot', 'waiting', 'human', 'resolved'], true)
            || ($state === 'human') !== ($owner !== null)
            || ($owner !== null && $owner < 1) || $version < 1 || $generation < 1) {
            throw new \DomainException('invalid_thread');
        }
    }

    public function take(int $agent): self {
        if (!in_array($this->state, ['bot', 'waiting'], true)) {
            throw new \DomainException('not_claimable');
        }
        return new self($this->id, 'human', $agent, $this->version + 1, $this->generation + 1);
    }

    public function requestHuman(): self {
        if ($this->state !== 'bot') {
            return $this;
        }
        return new self($this->id, 'waiting', null, $this->version + 1, $this->generation + 1);
    }

    public function acceptsBotReply(int $generation): bool {
        return $this->state === 'bot' && $this->generation === $generation;
    }
}
