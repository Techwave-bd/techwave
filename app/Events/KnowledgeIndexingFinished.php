<?php

namespace App\Events;

use App\Models\AutomationWorkspace;
use App\Models\ClientAutomationSetup;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class KnowledgeIndexingFinished implements ShouldBroadcastNow
{
    public function __construct(private int $workspaceId) {}

    public function broadcastOn(): PrivateChannel
    {
        $key = AutomationWorkspace::query()->whereKey($this->workspaceId)->value('key');
        if (is_string($key) && preg_match('/^client-setup-([1-9][0-9]*)$/D', $key, $matches)) {
            $userId = ClientAutomationSetup::query()->with('order:id,user_id')->find($matches[1])?->order?->user_id;
            if ($userId) {
                return new PrivateChannel('user.'.$userId.'.notifications');
            }
        }

        return new PrivateChannel('automation.knowledge.'.$this->workspaceId);
    }

    public function broadcastAs(): string
    {
        return 'knowledge.indexing-finished';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
