<?php
declare(strict_types=1);

namespace BSC\Chat\Domain\Sales;

final readonly class ProductOffer {
    public function __construct(
        public string $name, public int $unitCents, public bool $available,
        public ?string $family = null, public ?int $ml = null,
    ) {
        if ($unitCents < 0 || trim($name) === '' || ($ml !== null && $ml < 1)) {
            throw new \DomainException('invalid_offer');
        }
    }

    public function price(): string {
        $cents = $this->unitCents;
        $fraction = $cents % 100 ? ',' . sprintf('%02d', $cents % 100) : '';
        return '$' . number_format(intdiv($cents, 100), 0, ',', '.') . $fraction;
    }
}
