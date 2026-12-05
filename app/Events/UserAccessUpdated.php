<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class UserAccessUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly ?int $userId = null,
        public readonly ?string $roleName = null,
        public readonly string $action = 'permissions_updated',
    ) {}

    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        $channels = [
            new PrivateChannel('admin.dashboard'),
        ];

        if ($this->userId && $this->userId > 0) {
            $channels[] = new PrivateChannel("staff.{$this->userId}");
        }

        return $channels;
    }

    public function broadcastAs(): string
    {
        return 'user.access.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'user_id' => $this->userId,
            'role_name' => $this->roleName,
            'action' => $this->action,
            'occurred_at' => now()->toIso8601String(),
        ];
    }
}
