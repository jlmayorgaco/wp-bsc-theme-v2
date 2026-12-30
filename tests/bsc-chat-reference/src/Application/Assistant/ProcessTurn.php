<?php
declare(strict_types=1);

namespace BSC\Chat\Application\Assistant;

use BSC\Chat\Application\Actions\{Greet, CheckStock};
use BSC\Chat\Application\Sales\Advise;
use BSC\Chat\Domain\Sales\SizeOptions;
use BSC\Chat\Domain\Assistant\{AssistantPolicy, Intent, Decision, SafeContext};
use BSC\Chat\Domain\Inbox\Conversation;
use BSC\Chat\Ports\{IntentClassifier, ReplyComposer};

final readonly class ProcessTurn {
    public function __construct(
        private AssistantPolicy $policy, private IntentClassifier $classifier,
        private Greet $greet, private CheckStock $stock, private ReplyComposer $copy,
    ) {}

    // Solo decide. El coordinador persistente tramita handoff y revisa generación al enviar.
    public function handle(Conversation $thread, int $generation, SafeContext $context, ?SizeOptions $sizes = null): Decision {
        // En producción ProcessEvent atiende la baja incluso con el bot pausado.
        if ($this->policy->isOptOut($context)) {
            return new Decision('withdraw', '', 'marketing_opt_out');
        }
        if (!$thread->acceptsBotReply($generation)) {
            return new Decision('ignore', '', 'paused_or_stale');
        }
        try {
            $intent = $this->policy->local($context) ?? $this->classifier->classify($context);
            return match ($intent) {
                Intent::Greet => $this->greet->handle(),
                Intent::Stock => $this->stock->handle($context->text),
                Intent::Human => new Decision('handoff', $this->copy->render('handoff'), 'human'),
                Intent::Other => new Decision('decline', $this->copy->render('scope'), 'off_topic'),
                Intent::Explore, Intent::PriceConcern, Intent::CompareSizes, Intent::LowerSpend,
                Intent::Pause, Intent::Decline, Intent::Buy => (new Advise($this->copy))->handle(
                    $intent, $thread, $sizes, $context
                ),
            };
        } catch (\RuntimeException $e) {
            return new Decision('handoff', '', 'dependency_unavailable');
        }
    }
}
