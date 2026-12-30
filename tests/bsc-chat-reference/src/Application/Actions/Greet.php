<?php
declare(strict_types=1);

namespace BSC\Chat\Application\Actions;

use BSC\Chat\Domain\Assistant\Decision;
use BSC\Chat\Ports\ReplyComposer;

final readonly class Greet {
    public function __construct(private ReplyComposer $copy) {}

    public function handle(): Decision {
        return new Decision('reply', $this->copy->render('greeting'), 'greeting');
    }
}
