<?php
declare(strict_types=1);

namespace BSC\Chat\Domain\Outreach;

final class ContactPolicy {
    // Solo para recordatorios comerciales. Toda evidencia se obtiene en el servidor.
    public function evaluate(bool $optedIn, bool $channelAllowed, bool $timeAllowed,
        bool $exclusionsCleared, bool $alreadyOrdered, bool $underHumanCare,
        bool $alreadySent, bool $stillAvailable): bool {
        return $optedIn && $channelAllowed && $timeAllowed && $exclusionsCleared
            && !$alreadyOrdered && !$underHumanCare && !$alreadySent && $stillAvailable;
    }
}
