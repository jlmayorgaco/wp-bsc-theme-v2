<?php
declare(strict_types=1);

namespace BSC\Chat\Infrastructure\AI;

use BSC\Chat\Domain\Assistant\{Intent, SafeContext};
use BSC\Chat\Ports\IntentClassifier;

final readonly class DeepSeekClassifier implements IntentClassifier {
    private const URL = 'https://api.deepseek.com/chat/completions';

    /** El transporte inyectado acepta los argumentos de wp_remote_post. */
    public function __construct(
        #[\SensitiveParameter] private string $key,
        private string $promptFile,
        private \Closure $post,
    ) {}

    public function classify(SafeContext $context): Intent {
        if (trim($this->key) === '' || !is_readable($this->promptFile)) {
            throw new \RuntimeException('classifier_not_configured');
        }
        $prompt = trim((string) file_get_contents($this->promptFile));
        if ($prompt === '' || stripos($prompt, 'json') === false) {
            throw new \RuntimeException('invalid_prompt');
        }
        try {
            $payload = [
                'model' => 'deepseek-flash',
                'thinking' => ['type' => 'disabled'],
                'stream' => false,
                'max_tokens' => 96,
                'response_format' => ['type' => 'json_object'],
                'messages' => [
                    ['role' => 'system', 'content' => $prompt],
                    ['role' => 'user', 'content' => $context->text],
                ],
            ];
            $response = ($this->post)(self::URL, [
                'timeout' => 8, 'redirection' => 0, 'sslverify' => true,
                'limit_response_size' => 32768,
                'headers' => ['Authorization' => 'Bearer ' . $this->key, 'Content-Type' => 'application/json'],
                'body' => json_encode($payload, JSON_THROW_ON_ERROR),
            ]);
            if (!is_array($response) || ($response['response']['code'] ?? 0) !== 200
                || !is_string($response['body'] ?? null)) {
                throw new \RuntimeException('classifier_http_failure');
            }
            $data = json_decode($response['body'], true, 16, JSON_THROW_ON_ERROR);
            $first = $data['choices'][0] ?? null;
            $text = $first['message']['content'] ?? null;
            if (($first['finish_reason'] ?? '') !== 'stop' || !is_string($text) || trim($text) === '') {
                throw new \RuntimeException('classifier_empty');
            }
            $result = json_decode($text, true, 4, JSON_THROW_ON_ERROR);
            if (!is_array($result) || array_keys($result) !== ['intent'] || !is_string($result['intent'])) {
                throw new \RuntimeException('classifier_schema');
            }
            return Intent::tryFrom($result['intent']) ?? throw new \RuntimeException('classifier_intent');
        } catch (\JsonException $e) {
            throw new \RuntimeException('classifier_invalid_json');
        }
    }
}
