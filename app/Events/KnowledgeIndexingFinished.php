<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

class KnowledgeIndexingFinished implements ShouldBroadcastNow
{
    public function __construct(private int $workspaceId) {}

    public function broadcastOn(): PrivateChannel
    {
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
