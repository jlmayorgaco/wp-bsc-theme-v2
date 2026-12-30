<?php
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Ports\ReplyComposer;

final readonly class MarkdownReplies implements ReplyComposer {
    private const ALLOWED = [
        'greeting', 'available', 'sold-out', 'clarify', 'scope', 'handoff', 'reminder',
        'explore', 'price-concern', 'compare-sizes', 'lower-spend', 'pause', 'decline-offer', 'buy',
    ];

    public function __construct(private string $directory) {}

    public function render(string $template, array $variables = []): string {
        if (!in_array($template, self::ALLOWED, true)) {
            throw new \InvalidArgumentException('unknown_template');
        }
        $path = $this->directory . '/' . $template . '.md';
        if (!is_readable($path) || trim((string) ($body = file_get_contents($path))) === '') {
            throw new \RuntimeException('template_missing');
        }
        $data = [];
        foreach ($variables as $key => $value) {
            $data['{{' . $key . '}}'] = $value;
        }
        $result = strtr(trim($body), $data);
        if (str_contains($result, '{{')) {
            throw new \RuntimeException('missing_placeholder');
        }
        return $result;
    }
}
