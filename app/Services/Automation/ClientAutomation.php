<?php

namespace App\Services\Automation;

use App\Models\AutomationWorkspace;
use App\Models\ClientAutomationSetup;
use App\Models\Order;
use App\Services\Knowledge\KnowledgeEmbeddings;
use Illuminate\Support\Facades\DB;

class ClientAutomation
{
    public const REPLY_FIELDS = [
        'assistant_name' => 'Assistant name',
        'assistant_designation' => 'Designation',
        'reply_language' => 'Preferred language',
        'reply_tone' => 'Tone and writing style',
        'reply_instructions' => 'Extra reply instructions',
    ];

    public const SERVICE_OPTIONS = ['restaurant-automation', 'e-commerce-automation', 'garments-automation'];

    public const DEFAULT_FEATURES = [
        'messenger' => true,
        'whatsapp' => true,
        'voice' => true,
        'order_collection' => false,
        'appointment_booking' => false,
        'crm_integration' => false,
    ];

    public const DEFAULT_FALLBACKS = [
        'messenger' => 'Sorry, automated replies are currently unavailable on Messenger.',
        'whatsapp' => 'Sorry, automated replies are currently unavailable on WhatsApp.',
        'voice' => 'Sorry, voice messages are currently unavailable. Please send your question as text.',
        'order_collection' => 'Sorry, I can’t take orders here. Please contact our team to place an order.',
        'appointment_booking' => 'Sorry, I can’t book appointments here. Please contact our team to schedule one.',
        'crm_integration' => 'Sorry, I can’t access or update customer records here. Please contact our team for help.',
    ];

    public const DEFAULT_SIMILARITY = 0.30;

    public const DEFAULT_PROMPT = "You are the assistant for this client's business. Use the saved name, designation, preferred language and tone. Never invent identity or business details. Use only relevant PDF excerpts for business facts. When the answer is missing, say so and offer a useful follow-up.";

    public function features(Order $order, array $settings): array
    {
        $saved = $settings['client_plan_features'][$order->service_plan_id] ?? [];
        $features = self::DEFAULT_FEATURES;
        foreach ($features as $name => $default) {
            $features[$name] = (bool) ($saved[$name] ?? $default);
        }

        return $features;
    }

    public function fallbacks(Order $order, array $settings): array
    {
        $saved = $settings['client_plan_fallbacks'][$order->service_plan_id] ?? [];

        return array_intersect_key(array_filter($saved, fn ($text) => is_string($text) && filled($text)), self::DEFAULT_FALLBACKS)
            + self::DEFAULT_FALLBACKS;
    }

    public function blockedInput(Order $order, array $settings, string $channel, bool $voice): ?string
    {
        $features = $this->features($order, $settings);
        if (! in_array($channel, ['messenger', 'whatsapp'], true)) {
            return 'unsupported';
        }
        if (! $features[$channel]) {
            return $channel;
        }

        return $voice && ! $features['voice'] ? 'voice' : null;
    }

    public function blockedAction(Order $order, array $settings, mixed $feature): ?string
    {
        return in_array($feature, ['order_collection', 'appointment_booking', 'crm_integration'], true)
            && ! $this->features($order, $settings)[$feature] ? $feature : null;
    }

    public function allows(Order $order, array $settings, string $channel, bool $voice = false): bool
    {
        return $this->blockedInput($order, $settings, $channel, $voice) === null;
    }

    public function eligibleOrder(?ClientAutomationSetup $setup): ?Order
    {
        if (! $setup || $setup->paused) {
            return null;
        }

        $order = Order::query()->with(['renewals', 'service', 'servicePlan.serviceOption'])->find($setup->order_id);
        if (! $order || $order->service?->slug !== 'business-automation'
            || ! in_array($order->servicePlan?->serviceOption?->slug, ClientAutomation::SERVICE_OPTIONS, true)
            || ! $this->entitled($order)) {
            return null;
        }

        return $order;
    }

    public function entitled(Order $order): bool
    {
        return $order->payment_status === 'paid'
            && in_array($order->status, ['active', 'pending'], true)
            && ($order->isActive() || $order->renewals->contains(fn (Order $renewal) => $renewal->isActive()));
    }

    private function chunks(AutomationWorkspace $workspace, iterable $sources, int $dimensions): \Illuminate\Database\Query\Builder
    {
        return DB::connection('knowledge')->table('knowledge.chunks')
            ->where('workspace_id', $workspace->id)
            ->whereRaw("metadata->>'embedding_model' = ?", [app(KnowledgeEmbeddings::class)->model()])
            ->whereRaw('vector_dims(embedding) = ?', [$dimensions])
            ->where(function ($query) use ($sources): void {
                foreach ($sources as $source) {
                    $query->orWhere(fn ($pair) => $pair->where('source_id', $source->id)
                        ->where('source_revision', $source->indexed_revision));
                }
            });
    }

    public function knowledgeStatus(?AutomationWorkspace $workspace, \Illuminate\Support\Collection $sources): array
    {
        $indexed = $sources->filter(fn ($source) => $source->enabled && $source->status === 'indexed'
            && $source->indexing_driver === 'laravel' && filled($source->indexed_revision));
        if (! $workspace || $indexed->isEmpty()) {
            return ['status' => 'no_indexed_sources', 'indexed_sources' => 0, 'eligible_chunks' => 0];
        }

        try {
            $query = $this->chunks($workspace, $indexed, (int) config('automation.knowledge_dimensions'));
            $counts = $query->groupBy('source_id')->selectRaw('source_id, COUNT(*) AS total')->get();
        } catch (\PDOException $error) {
            report($error);

            return ['status' => 'unavailable', 'indexed_sources' => $indexed->count(), 'eligible_chunks' => null];
        }

        return [
            'status' => $counts->count() === $indexed->count() ? 'ready' : 'missing_chunks',
            'indexed_sources' => $indexed->count(),
            'eligible_chunks' => (int) $counts->sum('total'),
            'missing_source_ids' => $indexed->pluck('id')->diff($counts->pluck('source_id'))->values()->all(),
        ];
    }

    public function knowledgeContext(?AutomationWorkspace $workspace, string $message, float $minimum = self::DEFAULT_SIMILARITY): array
    {
        if (! $workspace) {
            return [];
        }

        $sources = $workspace->sources()->where('enabled', true)->where('status', 'indexed')
            ->where('indexing_driver', 'laravel')->whereNotNull('indexed_revision')->get(['id', 'indexed_revision']);
        if ($sources->isEmpty()) {
            return [];
        }

        $embeddings = app(KnowledgeEmbeddings::class);
        $vector = $embeddings->embed([$message], $workspace)[0];

        $encoded = json_encode($vector, JSON_THROW_ON_ERROR);

        return $this->chunks($workspace, $sources, count($vector))
            ->select(['source_id', 'source_revision', 'chunk_index', 'content as text'])
            ->selectRaw('1 - (embedding <=> CAST(? AS vector)) AS similarity', [$encoded])
            ->whereRaw('1 - (embedding <=> CAST(? AS vector)) >= ?', [$encoded, $minimum])
            ->orderByDesc('similarity')->orderBy('source_id')->orderBy('chunk_index')
            ->limit(5)->get()->all();
    }

    public function settings(): array
    {
        return AutomationWorkspace::query()->where('key', 'techwave')->value('integration_settings') ?? [];
    }

    public function workflow(Order $order, array $settings, ClientAutomationSetup $setup, ?AutomationWorkspace $workspace): array
    {
        $this->assertSetupScope($setup, $order, $workspace);

        $dedicated = $workspace?->integration_settings['dedicated_workflow'] ?? null;
        if ($dedicated !== null) {
            // Always resolve the URL and its credential as a pair.
            return [$dedicated['url'] ?? null, $dedicated['token'] ?? null];
        }

        $option = $order->servicePlan->serviceOption->slug;

        return [
            $settings['client_workflows'][$option] ?? $settings['client_n8n_url'] ?? config('automation.client_n8n_url'),
            $settings['client_n8n_token'] ?? config('automation.client_n8n_token'),
        ];
    }

    public function recordWorkflowUsage(AutomationWorkspace $workspace, string $eventId, mixed $usage): void
    {
        if (! is_array($usage) || ! is_int($usage['total_tokens'] ?? null) || $usage['total_tokens'] < 0) {
            return;
        }
        $cost = $usage['cost_usd'] ?? null;
        $nanos = is_numeric($cost) && $cost >= 0 && $cost < 1_000_000
            ? (int) round((float) $cost * 1_000_000_000) : null;

        rescue(fn () => $workspace->workflowUsage()->createOrFirst(
            ['event_id' => $eventId],
            ['tokens' => $usage['total_tokens'], 'cost_nanos' => $nanos],
        ));
    }

    private function assertSetupScope(ClientAutomationSetup $setup, Order $order, ?AutomationWorkspace $workspace): void
    {
        if ($setup->order_id != $order->id || ($workspace && $workspace->key !== 'client-setup-'.$setup->id)) {
            throw new \LogicException('The automation setup does not match this order or workspace.');
        }
    }

    public function context(ClientAutomationSetup $setup, Order $order, array $settings, ?AutomationWorkspace $workspace): array
    {
        $this->assertSetupScope($setup, $order, $workspace);
        $option = $order->servicePlan->serviceOption->slug;

        return [
            'setup_id' => $setup->id,
            'workspace_id' => $workspace?->id,
            'order_id' => $order->id,
            'service_option' => $option,
            'core_prompt' => $settings['client_core_prompt'] ?? self::DEFAULT_PROMPT,
            'service_settings' => (object) array_intersect_key($settings['client_service_settings'][$option] ?? [], array_flip(['behavior', 'reply_instructions'])),
            'plan_id' => $order->servicePlan->id,
            'plan_instructions' => $settings['client_plan_instructions'][$order->servicePlan->id] ?? '',
            'client_prompt' => $workspace?->instructions ?? '',
            'features' => $this->features($order, $settings),
            'feature_fallbacks' => $this->fallbacks($order, $settings),
            'reply_settings' => (object) array_intersect_key($setup->business_data ?? [], self::REPLY_FIELDS),
            'minimum_similarity' => (float) ($settings['client_minimum_similarity'] ?? self::DEFAULT_SIMILARITY),
        ];
    }

    public function payload(ClientAutomationSetup $setup, Order $order, array $settings, ?AutomationWorkspace $workspace, string $message): array
    {
        $context = $this->context($setup, $order, $settings, $workspace);

        return $context + [
            'business_data' => (object) [],
            'knowledge_context' => $this->knowledgeContext($workspace, $message, $context['minimum_similarity']),
            'message' => $message,
        ];
    }
}
