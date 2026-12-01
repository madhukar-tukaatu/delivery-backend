<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CleanupShipmentOrphansCommand extends Command
{
    protected $signature = 'shipments:cleanup-orphans
        {--dry-run : Show orphan counts without modifying the database}';

    protected $description = 'Remove orphaned child rows left behind by manual shipment/pickup deletions and recalculate run/settlement totals.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $tablesByShipment = [
            'pickup_request_shipments',
            'delivery_assignments',
            'delivery_run_items',
            'pod_records',
            'merchant_settlement_items',
            'inter_branch_statement_lines',
            'shipment_branch_shares',
            'branch_commission_bills',
            'shipment_tracking_events',
            'shipment_items',
        ];

        $rows = [];
        foreach ($tablesByShipment as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'shipment_id')) {
                continue;
            }
            $count = DB::table($table . ' as t')
                ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                ->whereNotNull('t.shipment_id')
                ->whereNull('s.id')
                ->count();
            $rows[] = [$table, $count];
        }

        if (Schema::hasTable('pickup_run_items') && Schema::hasTable('pickup_requests')) {
            $count = DB::table('pickup_run_items as t')
                ->leftJoin('pickup_requests as p', 'p.id', '=', 't.pickup_request_id')
                ->whereNull('p.id')
                ->count();
            $rows[] = ['pickup_run_items (missing pickup)', $count];
        }

        if (Schema::hasTable('invoices')) {
            $unpaidCount = DB::table('invoices as t')
                ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                ->whereNotNull('t.shipment_id')
                ->whereNull('s.id')
                ->where('t.status', '!=', 'paid')
                ->whereRaw('COALESCE(t.paid_amount, 0) = 0')
                ->count();
            $rows[] = ['invoices (unpaid orphans)', $unpaidCount];
        }

        $this->table(['Table', 'Orphan Count'], $rows);

        if ($dryRun) {
            $this->info('Dry run complete. Re-run without --dry-run to clean up.');
            return self::SUCCESS;
        }

        DB::transaction(function () use ($tablesByShipment): void {
            foreach ($tablesByShipment as $table) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'shipment_id')) {
                    continue;
                }
                DB::table($table . ' as t')
                    ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                    ->whereNotNull('t.shipment_id')
                    ->whereNull('s.id')
                    ->delete();
            }

            if (Schema::hasTable('pickup_request_shipments') && Schema::hasTable('pickup_requests')) {
                DB::table('pickup_request_shipments as t')
                    ->leftJoin('pickup_requests as p', 'p.id', '=', 't.pickup_request_id')
                    ->whereNull('p.id')
                    ->delete();
            }

            if (Schema::hasTable('pickup_run_items') && Schema::hasTable('pickup_requests')) {
                DB::table('pickup_run_items as t')
                    ->leftJoin('pickup_requests as p', 'p.id', '=', 't.pickup_request_id')
                    ->whereNull('p.id')
                    ->delete();
            }

            if (Schema::hasTable('invoices')) {
                DB::table('invoices as t')
                    ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                    ->whereNotNull('t.shipment_id')
                    ->whereNull('s.id')
                    ->where('t.status', '!=', 'paid')
                    ->whereRaw('COALESCE(t.paid_amount, 0) = 0')
                    ->delete();

                DB::table('invoices as t')
                    ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                    ->whereNotNull('t.shipment_id')
                    ->whereNull('s.id')
                    ->update(['t.shipment_id' => null]);
            }

            if (Schema::hasTable('pickup_runs') && Schema::hasTable('pickup_run_items')) {
                DB::statement("
                    UPDATE pickup_runs pr
                    SET
                      expected_count = (SELECT COUNT(*) FROM pickup_run_items pri WHERE pri.pickup_run_id = pr.id AND pri.status != 'removed'),
                      picked_up_count = (SELECT COUNT(*) FROM pickup_run_items pri WHERE pri.pickup_run_id = pr.id AND pri.status = 'picked_up'),
                      failed_count = (SELECT COUNT(*) FROM pickup_run_items pri WHERE pri.pickup_run_id = pr.id AND pri.status = 'failed')
                ");
            }

            if (Schema::hasTable('delivery_runs') && Schema::hasTable('delivery_run_items')) {
                DB::statement("
                    UPDATE delivery_runs dr
                    SET
                      expected_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed'),
                      delivered_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed' AND dri.outcome = 'delivered'),
                      failed_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed' AND dri.outcome = 'failed'),
                      returned_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed' AND dri.outcome = 'returned'),
                      cod_expected = COALESCE((SELECT ROUND(SUM(dri.cod_expected), 2) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed'), 0),
                      cod_collected = COALESCE((SELECT ROUND(SUM(dri.cod_collected), 2) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed'), 0)
                ");
            }

            if (Schema::hasTable('marketplace_bills') && Schema::hasTable('invoices')) {
                DB::statement('
                    UPDATE marketplace_bills mb
                    SET total_amount = COALESCE((SELECT ROUND(SUM(i.total_amount), 2) FROM invoices i WHERE i.marketplace_bill_id = mb.id AND i.deleted_at IS NULL), 0)
                ');
            }

            if (Schema::hasTable('merchant_settlements') && Schema::hasTable('merchant_settlement_items')) {
                DB::statement('
                    UPDATE merchant_settlements ms
                    SET
                      total_amount = COALESCE((SELECT ROUND(SUM(msi.net_amount), 2) FROM merchant_settlement_items msi WHERE msi.merchant_settlement_id = ms.id), 0),
                      net_payable = COALESCE((SELECT ROUND(SUM(msi.net_amount), 2) FROM merchant_settlement_items msi WHERE msi.merchant_settlement_id = ms.id), 0)
                ');
            }
        });

        $this->info('Orphan cleanup and totals recalculation completed.');
        return self::SUCCESS;
    }
}
