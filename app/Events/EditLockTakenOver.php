<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class EditLockTakenOver implements ShouldBroadcastNow
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public readonly int $previousUserId,
        public readonly string $resourceType,
        public readonly string|int $resourceId,
        public readonly string $takenOverByName,
    ) {}

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel("user.{$this->previousUserId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'edit.lock.taken_over';
    }

    public function broadcastWith(): array
    {
        return [
            'resource_type' => $this->resourceType,
            'resource_id' => (string) $this->resourceId,
            'taken_over_by' => $this->takenOverByName,
            'message' => "{$this->takenOverByName} took over editing {$this->resourceType} #{$this->resourceId}.",
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}
