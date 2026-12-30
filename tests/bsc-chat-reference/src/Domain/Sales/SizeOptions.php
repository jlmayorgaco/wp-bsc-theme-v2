<?php
declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

use BSC\Chat\Domain\Inbox\Conversation;

// La aplicación aporta dos variantes públicas recién consultadas para este turno.
// El modelo nunca genera estos datos ni los precios.
final readonly class SizeOptions {
    public function __construct(
        public string $threadId, public int $version,
        public ProductOffer $first, public ProductOffer $second,
    ) {}

    public function usableFor(Conversation $thread): bool {
        $a = $this->first;
        $b = $this->second;
        return $thread->id === $this->threadId && $thread->version === $this->version
            && trim((string) $a->family) !== '' && $a->family === $b->family
            && $a->available && $b->available && $a->unitCents > 0 && $b->unitCents > 0
            && $a->ml !== null && $b->ml !== null && $a->ml !== $b->ml;
    }

    /** @return null|array{ProductOffer, ProductOffer} Preferida y alternativa. */
    public function ranked(bool $perMl): ?array {
        $a = $this->first;
        $b = $this->second;
        if (!$a->ml || !$b->ml) { return null; }
        $left = $a->unitCents * ($perMl ? $b->ml : 1);
        $right = $b->unitCents * ($perMl ? $a->ml : 1);
        if ($left === $right) { return null; }
        return $left < $right ? [$a, $b] : [$b, $a];
    }
}
