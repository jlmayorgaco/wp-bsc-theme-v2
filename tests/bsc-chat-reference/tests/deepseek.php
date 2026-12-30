<?php
declare(strict_types=1);

use BSC\Chat\Domain\Assistant\{Intent, SafeContext};
use BSC\Chat\Infrastructure\AI\DeepSeekClassifier;

if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/autoload.php';

if ($argc > 2 || ($argc === 2 && $argv[1] !== '--live')) {
    fwrite(STDERR, "Uso: php tests/deepseek.php [--live]\n");
    exit(2);
}
$live = $argc === 2;
$key = $live ? trim((string) getenv('BSC_CHAT_DEEPSEEK_KEY')) : 'offline';
if ($live && ($key === '' || preg_match('/[\x00-\x20\x7f]/', $key))) {
    fwrite(STDERR, "Se requiere BSC_CHAT_DEEPSEEK_KEY en el entorno. Sin solicitudes.\n");
    exit(2);
}
if ($live && !extension_loaded('curl')) {
    fwrite(STDERR, "Active la extensión cURL en el PHP de consola. Sin solicitudes.\n");
    exit(2);
}

// Una sola petición con texto sintético. No se admite texto, clave ni destino por argumentos.
$fixture = '¿Qué precio tiene la espuma de 125 ml?';
$sent = 0;
$transport = static function (string $url, #[SensitiveParameter] array $options) use ($live, $fixture, &$sent): array {
    $payload = json_decode($options['body'], true, 16, JSON_THROW_ON_ERROR);
    if (++$sent !== 1 || $url !== 'https://api.deepseek.com/chat/completions'
        || $payload['model'] !== 'deepseek-flash' || $payload['stream'] !== false
        || $payload['messages'][1] !== ['role'=>'user','content'=>$fixture]
        || count($payload['messages']) !== 2 || $payload['messages'][0]['role'] !== 'system'
        || $payload['thinking']['type'] !== 'disabled' || $payload['response_format']['type'] !== 'json_object'
        || $payload['max_tokens'] > 96 || $options['timeout'] > 8 || !$options['sslverify']
        || $options['redirection'] !== 0 || $options['limit_response_size'] > 32768) {
        throw new RuntimeException('request_rejected');
    }
    if (!$live) {
        return ['response'=>['code'=>200], 'body'=>json_encode([
            'choices'=>[['finish_reason'=>'stop', 'message'=>['content'=>'{"intent":"stock"}']]],
        ], JSON_THROW_ON_ERROR)];
    }
    $body = '';
    $handle = curl_init($url);
    if (!$handle || !curl_setopt_array($handle, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $options['body'],
        CURLOPT_HTTPHEADER => ['Content-Type: application/json','Authorization: '.$options['headers']['Authorization']],
        CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => $options['timeout'], CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_WRITEFUNCTION => static function ($connection, string $chunk) use (&$body, $options): int {
            if (strlen($body) + strlen($chunk) > $options['limit_response_size']) { return 0; }
            $body .= $chunk;
            return strlen($chunk);
        },
    ]) || curl_exec($handle) === false) {
        throw new RuntimeException('connection_failure');
    }
    $code = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
    if (200 !== $code) { fwrite(STDERR, 'HTTP '.(int)$code.PHP_EOL); }
    return ['response'=>['code'=>$code], 'body'=>$body];
};
try {
    $ai = new DeepSeekClassifier($key, dirname(__DIR__).'/prompts/classify.md', $transport);
    if ($ai->classify(new SafeContext($fixture)) !== Intent::Stock || $sent !== 1) {
        throw new RuntimeException('unexpected_result');
    }
    echo $live ? 'OK · DeepSeek en línea' : 'OK · Transporte simulado sin red', ' · stock', PHP_EOL;
} catch (Throwable $failure) {
    fwrite(STDERR, "Prueba fallida. Compruebe transporte, cuota y contrato de la respuesta.\n");
    exit(1);
}
