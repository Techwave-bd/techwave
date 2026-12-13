<?php

namespace App\Services\Knowledge;

use App\Models\AutomationWorkspace;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class KnowledgeEmbeddings
{
    public function model(): string
    {
        return 'openai:'.config('automation.knowledge_embedding_model');
    }

    public function hasApiKey(AutomationWorkspace $workspace): bool
    {
        return filled($this->apiKey($workspace));
    }

    private function apiKey(AutomationWorkspace $workspace): ?string
    {
        if (str_starts_with($workspace->key, 'client-setup-')) {
            return AutomationWorkspace::query()->where('key', 'techwave')->value('integration_settings')['knowledge_openai_key']
                ?? config('automation.knowledge_openai_key');
        }

        return $workspace->integration_settings['knowledge_openai_key']
            ?? ($workspace->company_id === null ? config('automation.knowledge_openai_key') : null);
    }

    public function embed(array $texts, AutomationWorkspace $workspace): array
    {
        $key = $this->apiKey($workspace);
        if (blank($key)) {
            throw new RuntimeException('The workspace has no OpenAI API key configured.');
        }

        $dimensions = config('automation.knowledge_dimensions');
        $model = config('automation.knowledge_embedding_model');
        $response = Http::withToken($key)->asJson()->acceptJson()
            ->withoutRedirecting()->connectTimeout(5)->timeout(20)
            ->post('https://api.openai.com/v1/embeddings', [
                'model' => $model,
                'dimensions' => $dimensions,
                'input' => array_values($texts),
                'encoding_format' => 'float',
            ]);
        if (! $response->successful()) {
            throw new RuntimeException('Embedding provider returned HTTP '.$response->status().'.');
        }

        $tokens = $response->json('usage.prompt_tokens', $response->json('usage.total_tokens'));
        if (is_int($tokens) && $tokens > 0) {
            // USD $0.02 per million input tokens is 20 billionths of a dollar per token.
            $rate = $model === 'text-embedding-3-small' ? 20 : null;
            DB::table('automation_workspaces')->where('id', $workspace->id)->incrementEach([
                'openai_embedding_tokens' => $tokens,
                'openai_embedding_cost_nanos' => $tokens * ($rate ?? 0),
                'openai_embedding_unpriced_tokens' => $rate === null ? $tokens : 0,
            ]);
        }

        $vectors = [];
        foreach ($response->json('data', []) as $item) {
            $index = $item['index'] ?? null;
            $vector = $item['embedding'] ?? null;
            if (! is_int($index) || ! array_key_exists($index, $texts) || isset($vectors[$index])
                || ! is_array($vector) || ! array_is_list($vector) || count($vector) !== $dimensions
                || array_filter($vector, fn ($value) => (! is_int($value) && ! is_float($value)) || ! is_finite($value))
                || ! array_filter($vector)) {
                throw new RuntimeException('Embedding provider returned an invalid vector.');
            }
            $vectors[$index] = $vector;
        }
        if (count($vectors) !== count($texts)) {
            throw new RuntimeException('Embedding provider returned an incomplete batch.');
        }
        ksort($vectors);

        return $vectors;
    }
}
