<?php

declare(strict_types=1);

namespace Modules\Webhook\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Modules\Webhook\Models\WebhookDeliveryLog;
use Modules\Webhook\Services\WebhookService;

class SendWebhookJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public array $backoff = [60, 300, 900];

    public function __construct(
        public int $logId
    ) {
    }

    public function handle(WebhookService $service): void
    {
        $log = WebhookDeliveryLog::query()->find($this->logId);

        if (! $log) {
            return;
        }

        if ($log->status === 'success') {
            return;
        }

        try {
            $service->sendLog($log);
        } catch (\Throwable $e) {
            Log::warning('SendWebhookJob failed for log ' . $this->logId . ': ' . $e->getMessage());
            throw $e;
        }
    }
}
