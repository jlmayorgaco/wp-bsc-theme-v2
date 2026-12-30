<?php
declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

final readonly class Decision {
    public function __construct(
        public string $route,
        public string $message,
        public string $reason,
    ) {}
}
