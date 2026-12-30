<?php
declare(strict_types=1);

namespace BSC\Chat\Application\Sales;

use BSC\Chat\Domain\Assistant\{Decision, Intent, SafeContext};
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Sales\SizeOptions;
use BSC\Chat\Ports\ReplyComposer;

final readonly class Advise {
    public function __construct(private ReplyComposer $copy) {}

    public function handle(Intent $intent, Conversation $thread, ?SizeOptions $sizes, SafeContext $context): Decision {
        $template = match ($intent) {
            Intent::Explore => 'explore',
            Intent::PriceConcern => 'price-concern',
            Intent::CompareSizes => 'compare-sizes',
            Intent::LowerSpend => 'lower-spend',
            Intent::Pause => 'pause',
            Intent::Decline => 'decline-offer',
            Intent::Buy => 'buy',
            default => throw new \InvalidArgumentException('not_sales'),
        };
        // El paquete de referencia no abre carritos ni emite enlaces.
        if ($intent === Intent::Buy) {
            return new Decision('handoff', $this->copy->render('buy'), 'checkout_requested');
        }
        $data = [];
        if ($intent === Intent::CompareSizes || $intent === Intent::LowerSpend) {
            // La muestra no interpreta topes, moneda ni condiciones de entrega.
            if (preg_match('/\d|\$|\b(?:mil|pesos|presupuesto|env[ií]o|domicilio)\b/iu', $context->text)) {
                return new Decision('handoff', $this->copy->render('handoff'), 'check_constraints');
            }
            $perMl = $intent === Intent::CompareSizes;
            $ranked = $sizes?->usableFor($thread) ? $sizes->ranked($perMl) : null;
            if (!$ranked) {
                return new Decision('handoff', $this->copy->render('handoff'), 'unverified_comparison');
            }
            [$best, $other] = $ranked;
            $data = ['best' => $best->name, 'price' => $best->price(),
                     'other' => $other->name, 'other_price' => $other->price()];
            if ($perMl) {
                $data['volume'] = (string) $best->ml;
                $data['unit'] = '$' . number_format($best->unitCents / $best->ml / 100, 2, ',', '.');
                $data['other_unit'] = '$' . number_format($other->unitCents / $other->ml / 100, 2, ',', '.');
            }
        }
        return new Decision('reply', $this->copy->render($template, $data), $template);
    }
}
