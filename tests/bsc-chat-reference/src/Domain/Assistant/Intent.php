<?php
declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

enum Intent: string {
    case Greet = 'greeting';
    case Stock = 'stock';
    case Human = 'human';
    case Other = 'other';
    case Explore = 'explore';
    case PriceConcern = 'price_concern';
    case CompareSizes = 'compare_sizes';
    case LowerSpend = 'lower_spend';
    case Pause = 'pause';
    case Decline = 'decline_offer';
    case Buy = 'buy';
}
