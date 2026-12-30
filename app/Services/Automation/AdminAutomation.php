<?php

namespace App\Services\Automation;

use App\Models\AutomationWorkspace;
use App\Models\Product;
use App\Models\Service;

class AdminAutomation
{
    public function catalog(): array
    {
        return [
            'services' => Service::query()->where('is_active', true)->get(['id', 'slug', 'card_title', 'short_description'])
                ->each(fn($service) => $service->url = route('client.services.details', $service->slug)),
            'products' => Product::query()->where('is_published', true)->get(['id', 'slug', 'name'])
                ->each(fn($product) => $product->url = route('client.products.show', $product->slug)),
        ];
    }

    public function context(AutomationWorkspace $workspace, string $message): array
    {
        if ($workspace->key !== 'techwave') {
            throw new \LogicException('Admin context requires the Techwave workspace.');
        }

        return $this->catalog() + [
            'instructions' => $workspace->instructions,
            'fallback' => $workspace->fallback,
            // Preserve the previous admin search's top five matches without the client plan threshold.
            'knowledge_context' => app(ClientAutomation::class)->knowledgeContext($workspace, mb_substr($message, 0, 4000), -1.0),
        ];
    }
}
