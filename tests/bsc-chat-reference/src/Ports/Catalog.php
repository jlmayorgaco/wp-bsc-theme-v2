<?php
declare(strict_types=1);

namespace BSC\Chat\Ports;

interface Catalog {
    /** @return list<\BSC\Chat\Domain\Sales\ProductOffer> */
    public function find(string $query, int $limit): array;
}
