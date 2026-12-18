<?php
declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Domain\Assistant\Decision;
use BSC\Chat\Ports\{Catalog, ReplyComposer};

final readonly class CheckStock {
    public function __construct(private Catalog $catalog, private ReplyComposer $copy) {}

    public function handle(string $query): Decision {
        $matches = $this->catalog->find($query, 2);
        if (!$matches) {
            return new Decision('handoff', $this->copy->render('handoff'), 'unverified_product');
        }
        if (count($matches) > 1) {
            return new Decision('clarify', $this->copy->render('clarify'), 'ambiguous_product');
        }
        $offer = $matches[0];
        $template = $offer->available ? 'available' : 'sold-out';
        $text = $this->copy->render($template, ['product' => $offer->name, 'price' => $offer->price()]);
        return new Decision('reply', $text, $template);
    }
}
