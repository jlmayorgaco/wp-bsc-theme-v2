<?php
declare(strict_types=1);

namespace BSC\Chat\Ports;

use BSC\Chat\Domain\Assistant\{Intent, SafeContext};

interface IntentClassifier {
    public function classify(SafeContext $context): Intent;
}
