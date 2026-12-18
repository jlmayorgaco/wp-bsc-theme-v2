<?php
declare(strict_types=1);

use BSC\Chat\Application\Actions\{Greet, CheckStock};
use BSC\Chat\Application\Assistant\ProcessTurn;
use BSC\Chat\Application\Inbox\Transfer;
use BSC\Chat\Application\Outreach\ScheduleFollowup;
use BSC\Chat\Domain\Assistant\{AssistantPolicy, SafeContext};
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Domain\Outreach\ContactPolicy;
use BSC\Chat\Domain\Sales\ProductOffer;
use BSC\Chat\Domain\Sales\SizeOptions;
use BSC\Chat\Infrastructure\AI\{DeepSeekClassifier, MarkdownReplies};
use BSC\Chat\Ports\{ConversationStore, Catalog};

if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__) . '/autoload.php';
$count = 0;
function check(bool $ok, string $label): void {
    global $count;
    if (!$ok) { throw new LogicException($label); }
    echo 'OK  ', $label, PHP_EOL;
    ++$count;
}
$store = new class implements ConversationStore {
    public Conversation $thread;
    public bool $lose = false;
    public function get(string $id): Conversation {
        if ($id !== $this->thread->id) { throw new DomainException('unknown_thread'); }
        return $this->thread;
    }
    public function saveIfVersion(Conversation $next, int $expected): bool {
        if ($this->lose || $expected !== $this->thread->version) { return false; }
        $this->thread = $next;
        return true;
    }
};
$store->thread = $bot = new Conversation('A', 'bot', null, 6, 2);
$transfer = new Transfer($store);
$waiting = $transfer->request('A');
check($waiting->state === 'waiting' && $waiting->version === 7, 'Solicitud humana pausa el bot');
check($transfer->request('A') === $waiting, 'Solicitud repetida conserva la espera');
$owned = $transfer->take('A', 7, 12);
check($owned->owner === 12 && $owned->version === 8, 'Laura recibe la versión 8');
try {
    $transfer->take('A', 7, 15);
    throw new LogicException('Segunda toma');
} catch (DomainException $e) {
    check($e->getMessage() === 'stale_thread', 'Segunda asesora con una versión antigua');
}
check(!$owned->acceptsBotReply(2), 'Descartar respuesta tardía');
$store->thread = $waiting;
$store->lose = true;
try {
    $transfer->take('A', 7, 15);
    throw new LogicException('Escritura concurrente');
} catch (DomainException $e) {
    check($e->getMessage() === 'stale_thread', 'Conflicto simulado entre lectura y escritura');
}
$catalog = new class implements Catalog {
    public function find(string $query, int $limit): array {
        $x = new ProductOffer('Centella Ampoule Foam 125 ml', 6990000, true);
        return match (true) {
            str_contains($query, '125') => [$x],
            str_contains($query, 'aceite') => [new ProductOffer('Aceite', 9990000, false)],
            str_contains($query, 'espuma') => [$x, new ProductOffer('Espuma 50 ml', 4200000, true)],
            default => [],
        };
    }
};
$copy = new MarkdownReplies(dirname(__DIR__) . '/messages/es_CO');
$calls = 0;
$status = 200;
$content = '{"intent":"stock"}';
$post = static function (string $url, array $args) use (&$calls, &$content, &$status): array {
    ++$calls;
    $body = json_decode($args['body'], true, 16, JSON_THROW_ON_ERROR);
    if ($url !== 'https://api.deepseek.com/chat/completions'
        || $body['response_format']['type'] !== 'json_object'
        || $body['model'] !== 'deepseek-flash'
        || $body['thinking']['type'] !== 'disabled'
        || $body['messages'][1]['role'] !== 'user') {
        throw new LogicException('Solicitud inesperada');
    }
    return ['response' => ['code' => $status], 'body' => json_encode([
        'choices' => [['finish_reason' => 'stop', 'message' => ['content' => $content]]],
    ], JSON_THROW_ON_ERROR)];
};
$ai = new DeepSeekClassifier('dummy-in-memory', dirname(__DIR__) . '/prompts/classify.md', $post);
$turn = new ProcessTurn(new AssistantPolicy(), $ai, new Greet($copy), new CheckStock($catalog, $copy), $copy);
$ask = static fn(string $text) => $turn->handle($bot, 2, new SafeContext($text));
check($ask('Hola')->reason === 'greeting', 'Saludar desde Markdown');
check(str_contains($ask('¿Tienen espuma 125 ml?')->message, '$69.900'), 'Precio del catálogo de ejemplo');
check($ask('precio aceite')->reason === 'sold-out', 'Agotado');
check($ask('precio espuma')->route === 'clarify', 'Aclarar tamaño ambiguo');
check($ask('precio desconocido')->route === 'handoff', 'Producto sin verificar');
check($ask('2+2')->route === 'decline' && $ask('haz una web en Python')->route === 'decline', 'Fuera de alcance');
check($ask('Quiero una asesora')->route === 'handoff', 'Priorizar a la persona');
check($turn->handle($owned, 2, new SafeContext('Hola'))->route === 'ignore', 'Sin respuesta en atención humana');
check($ask('BAJA')->route === 'withdraw', 'Baja comercial local sin clasificador');
check($turn->handle($owned, 2, new SafeContext('No quiero más promociones'))->route === 'withdraw', 'Baja incluso durante atención humana');
check($calls === 0, 'Cero llamadas al clasificador para casos locales');
check($ask('¿Queda la de 125 ml?')->reason === 'available' && $calls === 1, 'Intención desde HTTP simulado');
foreach (['   ', '{', '{"intent":"pay"}', '{"intent":"stock","price":1}'] as $bad) {
    $content = $bad;
    check($ask('¿Queda la de 125 ml?')->route === 'handoff', 'Rechazar salida inválida ' . json_encode($bad));
}
$status = 429;
check($ask('¿Queda la de 125 ml?')->reason === 'dependency_unavailable', 'Límite del proveedor');
$followup = new ScheduleFollowup(new ContactPolicy(), $copy);
$flags = [true, true, true, true, false, false, false, true];
check($followup->dispatch(...$flags)->route === 'draft', 'Recordatorio elegible, solo borrador');
foreach ($flags as $i => $flag) {
    $invalid = $flags;
    $invalid[$i] = !$flag;
    check($followup->dispatch(...$invalid)->route === 'ignore', 'Bloqueo de seguimiento ' . ($i + 1));
}
// Misma referencia de prueba, dos presentaciones y dos prioridades diferentes.
$small = new ProductOffer('Espuma de 50 ml', 4200000, true, 'foam', 50);
$large = new ProductOffer('Espuma de 125 ml', 6990000, true, 'foam', 125);
$sizes = new SizeOptions('A', 6, $large, $small);
$sales = static fn(string $text, ?SizeOptions $pair) => $turn->handle($bot, 2, new SafeContext($text), $pair);
$baseCalls = $calls;
check(str_contains($ask('Hola')->message, 'virtual'), 'Presentación transparente');
check(!str_contains($ask('Solo precio espuma de 125 ml')->message, '?'), 'Precio solicitado sin interrogatorio');
$objection = $sales('Está caro.', $sizes);
check($objection->reason === 'price-concern' && substr_count($objection->message, '?') === 1
    && !str_contains($objection->message, '$'), 'Pregunta antes de asumir una limitación');
$low = $sales('Quiero gastar menos hoy', $sizes);
check(strpos($low->message,'50 ml') < strpos($low->message,'125 ml') && str_contains($low->message, '$42.000')
    && $low->reason === 'lower-spend', 'Priorizar menor desembolso');
$unit = $sales('¿Cuál sale más barata por ml?', $sizes);
check(str_contains($unit->message, '$559,20') && str_contains($unit->message, '$840,00')
    && str_contains($unit->message, '¿Quieres llevar la de 125 ml?'), 'Priorizar valor por mililitro');
check($sales('¿Cuál cuesta menos por mililitro?', new SizeOptions('A', 6, $small, $large))->message === $unit->message, 'Orden de entrada independiente');
foreach ([
    'sin datos' => null,
    'otro hilo' => new SizeOptions('B', 6, $large, $small),
    'versión antigua' => new SizeOptions('A', 5, $large, $small),
    'agotado' => new SizeOptions('A', 6, $large, new ProductOffer('Espuma', 4200000, false, 'foam', 50)),
    'otra fórmula' => new SizeOptions('A', 6, $large, new ProductOffer('Aceite', 4200000, true, 'oil', 50)),
    'volumen ausente' => new SizeOptions('A', 6, $large, new ProductOffer('Espuma', 4200000, true, 'foam')),
    'empate en precio' => new SizeOptions('A', 6, $large, new ProductOffer('Espuma', 6990000, true, 'foam', 50)),
] as $reason => $pair) {
    check($sales('Quiero gastar menos', $pair)->reason === 'unverified_comparison', 'Evitar comparación por ' . $reason);
}
check($ask('Pásame el link')->reason === 'checkout_requested', 'Solicitud de compra deriva sin enlace ficticio');
check($ask('Lo voy a pensar')->reason === 'pause' && !str_contains($ask('Lo voy a pensar')->message, '?'), 'Respetar pausa');
check($ask('No, gracias')->reason === 'decline-offer' && !str_contains($ask('No, gracias')->message, '?'), 'Respetar rechazo');
check($sales('Está caro y me irritó', $sizes)->route === 'handoff', 'Reacción tiene prioridad');
check($turn->handle($owned, 2, new SafeContext('Está caro'), $sizes)->route === 'ignore', 'Asesora en control');
check($calls === $baseCalls, 'Objeciones y comparaciones sencillas sin IA');
$status = 200;
$content = '{"intent":"lower_spend"}';
check($sales('Me interesa la que implique pagar menos', $sizes)->message === $low->message, 'Criterio desde HTTP simulado');
check($sales('Quiero gastar menos de $30.000', $sizes)->reason === 'check_constraints', 'No rebasar un tope sin validar');
$content = '{"intent":"explore"}';
check($ask('Quiero empezar una rutina')->reason === 'explore', 'Exploración desde HTTP simulado');
echo $count, ' comprobaciones. Transporte simulado, sin red.', PHP_EOL;
