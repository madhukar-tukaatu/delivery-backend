<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Modules\Shipment\Models\Shipment;
use Modules\Shipment\Services\ShipmentDeletionService;

class DeleteShipmentCommand extends Command
{
    protected $signature = 'shipments:delete
        {tracking_number : Tracking number of the shipment to delete}
        {--force : Bypass financial/run locks (super admin override)}';

    protected $description = 'Delete a shipment and clean up all related pickups, deliveries, invoices, settlements, and run totals.';

    public function handle(ShipmentDeletionService $deletionService): int
    {
        $tracking = trim((string) $this->argument('tracking_number'));
        $force = (bool) $this->option('force');

        $shipment = Shipment::query()->where('tracking_number', $tracking)->first();
        if (! $shipment) {
            $this->error("Shipment {$tracking} not found.");
            return self::FAILURE;
        }

        $analysis = $deletionService->analyzeImpact($shipment);
        $this->info("Shipment #{$shipment->id} ({$shipment->tracking_number}) — status: {$shipment->status}");

        foreach ($analysis['warnings'] as $warning) {
            $this->line("  [WARN] {$warning}");
        }
        foreach ($analysis['blocking_reasons'] as $reason) {
            $this->error("  [BLOCK] {$reason}");
        }

        if (! $analysis['can_delete'] && ! $force) {
            $this->warn('Deletion blocked. Re-run with --force to override locks.');
            return self::FAILURE;
        }

        $actor = User::query()
            ->whereHas('roles', fn ($q) => $q->where('name', 'super_admin'))
            ->first() ?? User::query()->first();

        $deletionService->delete($shipment, $actor, $force);
        $this->info("Deleted {$tracking} and cleaned up all related records.");

        return self::SUCCESS;
    }
}
