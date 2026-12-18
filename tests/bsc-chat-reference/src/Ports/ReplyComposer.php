<?php
declare(strict_types=1);

namespace BSC\Chat\Ports;

interface ReplyComposer {
    /** @param array<string,string> $variables */
    public function render(string $template, array $variables = []): string;
}
