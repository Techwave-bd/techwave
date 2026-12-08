<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;

class AutomationConversationChanged implements ShouldBroadcast
{
    public function __construct(private int $workspaceId) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('automation.conversations.'.$this->workspaceId);
    }

    public function broadcastAs(): string
    {
        return 'conversation.changed';
    }

    public function broadcastWith(): array
    {
        return [];
    }
}
