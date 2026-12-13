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

    public function entitled(Order $order): bool
    {
        return $order->payment_status === 'paid'
            && in_array($order->status, ['active', 'pending'], true)
            && ($order->isActive() || $order->renewals->contains(fn (Order $renewal) => $renewal->isActive()));
    }

    public function knowledgeContext(?AutomationWorkspace $workspace, string $message): array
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

        return DB::connection('knowledge')->table('knowledge.chunks')
            ->where('workspace_id', $workspace->id)
            ->whereRaw("metadata->>'embedding_model' = ?", [$embeddings->model()])
            ->whereRaw('vector_dims(embedding) = ?', [count($vector)])
            ->where(function ($query) use ($sources): void {
                foreach ($sources as $source) {
                    $query->orWhere(fn ($pair) => $pair->where('source_id', $source->id)
                        ->where('source_revision', $source->indexed_revision));
                }
            })
            ->orderByRaw('embedding <=> CAST(? AS vector)', [json_encode($vector, JSON_THROW_ON_ERROR)])
            ->limit(5)->get(['content as text'])->all();
    }

    public function settings(): array
    {
        return AutomationWorkspace::query()->where('key', 'techwave')->value('integration_settings') ?? [];
    }

    public function workflow(Order $order, array $settings): array
    {
        $option = $order->servicePlan->serviceOption->slug;

        return [
            $settings['client_workflows'][$option] ?? $settings['client_n8n_url'] ?? config('automation.client_n8n_url'),
            $settings['client_n8n_token'] ?? config('automation.client_n8n_token'),
        ];
    }

    public function payload(ClientAutomationSetup $setup, Order $order, array $settings, ?AutomationWorkspace $workspace, string $message): array
    {
        $option = $order->servicePlan->serviceOption->slug;

        return [
            'setup_id' => $setup->id,
            'order_id' => $order->id,
            'service_option' => $option,
            'service_settings' => $settings['client_service_settings'][$option] ?? (object) [],
            'plan_id' => $order->servicePlan->id,
            'plan_instructions' => $settings['client_plan_instructions'][$order->servicePlan->id] ?? '',
            'business_data' => (object) [],
            'reply_settings' => array_intersect_key($setup->business_data, self::REPLY_FIELDS),
            'knowledge_context' => $this->knowledgeContext($workspace, $message),
            'message' => $message,
        ];
    }
}
