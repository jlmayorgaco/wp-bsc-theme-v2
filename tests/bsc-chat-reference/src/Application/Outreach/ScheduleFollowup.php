<?php
declare(strict_types=1);

namespace BSC\Chat\Application\Outreach;

use BSC\Chat\Domain\Assistant\Decision;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Ports\ReplyComposer;

final readonly class ScheduleFollowup {
    public function __construct(private ContactPolicy $policy, private ReplyComposer $copy) {}

    /** Fragmento de la evaluación al vencer el plazo. Solo prepara el texto local. */
    public function dispatch(bool $optedIn, bool $channelAllowed, bool $timeAllowed,
        bool $exclusionsCleared, bool $alreadyOrdered, bool $underHumanCare,
        bool $alreadySent, bool $stillAvailable): Decision {
        if (!$this->policy->evaluate($optedIn, $channelAllowed, $timeAllowed, $exclusionsCleared,
            $alreadyOrdered, $underHumanCare, $alreadySent, $stillAvailable)) {
            return new Decision('ignore', '', 'suppressed');
        }
        return new Decision('draft', $this->copy->render('reminder'), 'eligible_for_review');
    }
}
