<?php
declare(strict_types=1);
require_once __DIR__ . '/../../src/Domain/Analytics/EpisodePolicy.php';
require_once __DIR__ . '/../../src/Domain/Analytics/ResponseClock.php';
require_once __DIR__ . '/../../src/Application/Analytics/ProjectInteraction.php';

use BSC\Chat\Domain\Analytics\EpisodePolicy;
use BSC\Chat\Domain\Analytics\ResponseClock;
use BSC\Chat\Application\Analytics\ProjectInteraction;

function check_bi03(bool $ok, string $message): void {
    if (!$ok) { throw new RuntimeException($message); }
}
$event = static function (int $id, int $seconds, string $kind, string $actor, string $quality = 'useful', ?string $ref = null): array {
    return [
        'event_key' => hash('sha256', (string) $id),
        'thread_id' => '11111111-1111-4111-8111-111111111111',
        'channel' => 'whatsapp', 'purpose' => 'purchase',
        'occurred_at' => gmdate('Y-m-d H:i:s', 1700000000 + $seconds) . '.000000',
        'received_at' => gmdate('Y-m-d H:i:s', 1700000000 + $seconds + 5) . '.000000',
        'kind' => $kind, 'actor' => $actor, 'quality' => $quality, 'ref' => $ref,
    ];
};
$events = [
    $event(1, 0, 'message.in', 'customer'),
    $event(2, 2, 'message.in', 'customer'),
    $event(3, 4, 'message.in', 'customer'),
    $event(4, 5, 'reply.useful', 'bot', 'ack'),
    $event(5, 8, 'reply.useful', 'bot'),
    $event(6, 10, 'handoff.requested', 'system', 'useful', hash('sha256', 'h1')),
    $event(7, 12, 'handoff.answered', 'agent', 'useful', hash('sha256', 'h1')),
    $event(8, 20, 'handoff.requested', 'system', 'useful', hash('sha256', 'h2')),
    $event(9, 25, 'handoff.answered', 'agent', 'useful', hash('sha256', 'h2')),
    $event(10, 30, 'thread.resolved', 'agent'),
];
$projector = new ProjectInteraction(new EpisodePolicy(), new ResponseClock());
$result = $projector->project($events);
check_bi03(count($result) === 1, 'one episode');
check_bi03($result[0]['metrics']['first_useful_seconds'] === 8.0, 'first useful');
check_bi03($result[0]['metrics']['handoff_seconds'] === [2.0, 5.0], 'handoffs');
check_bi03($result[0]['metrics']['turns'] === 2, 'burst turns');
check_bi03($result[0]['metrics']['resolution_seconds'] === 30.0, 'resolution');
check_bi03($result === $projector->project(array_reverse(array_merge($events, $events))), 'replay');
echo "BI03 OK\n";

$pending = $projector->project([
    $event(11, 0, 'message.in', 'customer'),
    $event(12, 1, 'reply.useful', 'agent', 'note'),
    $event(13, 2, 'reply.useful', 'bot', 'empty'),
    $event(14, 3, 'reply.useful', 'agent', 'failed'),
    $event(15, 4, 'handoff.requested', 'system', 'useful', hash('sha256', 'pending')),
]);
check_bi03($pending[0]['metrics']['first_useful_seconds'] === null, 'unanswered is null');
check_bi03($pending[0]['metrics']['pending_handoffs'] === 1, 'pending handoff');
check_bi03($pending[0]['metrics']['resolution_seconds'] === null, 'unresolved');
$late = [
    $event(20, 0, 'message.in', 'customer'),
    $event(21, 90000, 'message.in', 'customer'),
];
check_bi03(count($projector->project($late)) === 2, 'inactivity split');
$late[] = $event(22, 45000, 'message.in', 'customer');
check_bi03(count($projector->project($late)) === 1, 'late bridge rebuild');
check_bi03(count($projector->project([
    $event(30, 0, 'message.in', 'customer'),
    $event(31, 1, 'thread.resolved', 'agent'),
    $event(32, 2, 'message.in', 'customer'),
])) === 2, 'resolution closes episode');
$customer = $projector->project([
    $event(40, 0, 'message.in', 'customer'),
    $event(41, 4, 'reply.useful', 'bot'),
    $event(42, 9, 'message.in', 'customer'),
    $event(43, 10, 'message.in', 'customer'),
]);
check_bi03($customer[0]['metrics']['customer_seconds'] === [5.0], 'customer wait');
check_bi03($customer[0]['metrics']['turns'] === 3, 'customer burst');
$early = $projector->project([
    $event(50, -5, 'handoff.answered', 'agent', 'useful', hash('sha256', 'x')),
    $event(51, 0, 'message.in', 'customer'),
    $event(52, 1, 'handoff.requested', 'system', 'useful', hash('sha256', 'x')),
]);
check_bi03($early[0]['metrics']['handoff_seconds'] === [] && $early[0]['metrics']['pending_handoffs'] === 1, 'no negative waits');
$must_fail = static function (callable $operation): void {
    try { $operation(); } catch (InvalidArgumentException $error) { return; }
    throw new RuntimeException('Expected invalid input');
};
$bad = $events[0];
$bad['body'] = 'private';
$must_fail(fn() => $projector->project([$bad]));
$bad = $events[0];
$bad['occurred_at'] = '2026-02-31 00:00:00.000000';
$must_fail(fn() => $projector->project([$bad]));
$bad = $events[0];
$bad['kind'] = 'reply.useful';
$must_fail(fn() => $projector->project([$events[0], $bad]));
$hash = static fn(string $key): string => hash('sha256', $key);
$comment = static function (int $id, string $object, ?string $parent, string $kind, string $actor, ?string $topic = null) use ($hash): array {
    return [
        'event_key' => $hash('event' . $id), 'account_key' => $hash('account'),
        'media_key' => $hash('media'), 'object_key' => $hash($object),
        'parent_key' => $parent === null ? null : $hash($parent),
        'kind' => $kind, 'actor' => $actor,
        'occurred_at' => gmdate('Y-m-d H:i:s', 1700000000 + $id) . '.000000',
        'received_at' => gmdate('Y-m-d H:i:s', 1700000001 + $id) . '.000000',
        'topic' => $topic, 'label_source' => $topic === null ? null : 'human',
    ];
};
$comments = [
    $comment(1, 'root', null, 'comment.created', 'customer', 'price'),
    $comment(2, 'team', 'root', 'comment.replied', 'agent'),
    $comment(3, 'public', 'team', 'comment.replied', 'customer'),
    $comment(4, 'private', 'root', 'private.message', 'customer'),
    $comment(5, 'root', null, 'comment.edited', 'customer', 'stock'),
];
$summary = $projector->comments($comments);
check_bi03(count($summary) === 1 && $summary[0]['topic'] === 'stock', 'edited root once');
check_bi03($summary[0]['team_replies'] === 1 && $summary[0]['public_replies'] === 1 && $summary[0]['private_messages'] === 1, 'separate reply types');
check_bi03($summary === $projector->comments(array_reverse(array_merge($comments, $comments))), 'comment replay');
$comments[] = $comment(6, 'root', null, 'comment.deleted', 'system');
check_bi03($projector->comments($comments)[0]['deleted'] === true, 'deleted root');
echo "BI03 adversarial OK\n";

require_once __DIR__ . '/../../src/Ports/InteractionProjectionStore.php';
$store = new class implements \BSC\Chat\Ports\InteractionProjectionStore {
    public array $facts = [];
    public function replace(string $threadId, callable $build): void {
        $next = $build();
        $this->facts[$threadId] = $next;
    }
};
$thread = $events[0]['thread_id'];
$projector->rebuild($thread, fn() => array_slice($late, 0, 2), $store);
check_bi03(count($store->facts[$thread]) === 2, 'initial projections');
$projector->rebuild($thread, fn() => $late, $store);
check_bi03(count($store->facts[$thread]) === 1, 'late removes obsolete episode');
$bad = $events[0];
$bad['thread_id'] = '22222222-2222-4222-8222-222222222222';
$must_fail(fn() => $projector->rebuild($thread, fn() => [$bad], $store));
check_bi03(count($store->facts[$thread]) === 1, 'failed rebuild unchanged');
$support = $event(70, 100, 'message.in', 'customer');
$support['purpose'] = 'support';
check_bi03(count($projector->project([$events[0], $support])) === 2, 'separate purposes');
$short = new ProjectInteraction(new EpisodePolicy(10), new ResponseClock());
check_bi03(count($short->project([$event(80, 0, 'message.in', 'customer'), $event(81, 10, 'message.in', 'customer')])) === 2, 'configurable boundary');
$micro = $event(91, 1, 'reply.useful', 'agent');
$micro['occurred_at'] = gmdate('Y-m-d H:i:s', 1700000000) . '.500000';
check_bi03($projector->project([$event(90, 0, 'message.in', 'customer'), $micro])[0]['metrics']['first_useful_seconds'] === 0.5, 'subsecond UTC');
echo "BI03 rebuild and boundaries OK\n";
