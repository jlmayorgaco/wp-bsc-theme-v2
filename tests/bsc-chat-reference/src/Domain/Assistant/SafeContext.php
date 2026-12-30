<?php
declare(strict_types=1);

namespace BSC\Chat\Domain\Assistant;

final readonly class SafeContext {
    // Este ejemplo solo admite texto sintético o ya depurado por el llamador.
    public function __construct(public string $text) {
        if (trim($text) === '' || strlen($text) > 600
            || preg_match('/@|https?:|(?:\d[\s().+-]*){7}/i', $text)) {
            throw new \InvalidArgumentException('unsafe_or_empty_context');
        }
    }
}
