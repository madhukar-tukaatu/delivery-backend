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
            // Pickups
            'pickup_request_shipments',
            'pickup_attempts',
            // Transfers & Dispatches
            'dispatch_manifest_items',
            'transfer_batch_items',
            'shipment_transfer_batch_items',
            'transfer_shipment_trackers',
            // Deliveries & Runs
            'delivery_assignments',
            'delivery_attempts',
            'delivery_run_items',
            // Routing, Items & Tracking
            'shipment_items',
            'tracking_events',
            'shipment_tracking_events',
            'shipment_lifecycle_events',
            'shipment_route_steps',
            'delivery_route_segments',
            // Charges, POD & Settlements
            'shipment_price_breakdowns',
            'shipment_charge_breakdowns',
            'invoice_items',
            'pod_records',
            'pod_collections',
            'pod_payment_sessions',
            'merchant_settlement_items',
            'inter_branch_statement_lines',
            'shipment_branch_shares',
            'branch_commission_bills',
            // Logs & Notifications
            'webhook_delivery_logs',
            'notification_logs',
            'sms_logs',
            'email_logs',
        ];

        $shipmentHasSoftDeletes = Schema::hasColumn('shipments', 'deleted_at');
        $pickupHasSoftDeletes = Schema::hasTable('pickup_requests') && Schema::hasColumn('pickup_requests', 'deleted_at');

        $missingShipment = static function ($q) use ($shipmentHasSoftDeletes): void {
            $q->whereNull('s.id');
            if ($shipmentHasSoftDeletes) {
                $q->orWhereNotNull('s.deleted_at');
            }
        };

        $missingPickup = static function ($q) use ($pickupHasSoftDeletes): void {
            $q->whereNull('p.id');
            if ($pickupHasSoftDeletes) {
                $q->orWhereNotNull('p.deleted_at');
            }
        };

        $rows = [];
        foreach ($tablesByShipment as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'shipment_id')) {
                continue;
            }
            $count = DB::table($table . ' as t')
                ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                ->whereNotNull('t.shipment_id')
                ->where($missingShipment)
                ->count();
            $rows[] = [$table, $count];
        }

        if (Schema::hasTable('pickup_run_items') && Schema::hasTable('pickup_requests')) {
            $count = DB::table('pickup_run_items as t')
                ->leftJoin('pickup_requests as p', 'p.id', '=', 't.pickup_request_id')
                ->where($missingPickup)
                ->count();
            $rows[] = ['pickup_run_items (missing pickup)', $count];
        }

        if (Schema::hasTable('invoices')) {
            $unpaidCount = DB::table('invoices as t')
                ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                ->whereNotNull('t.shipment_id')
                ->where($missingShipment)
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

        DB::transaction(function () use ($tablesByShipment, $missingShipment, $missingPickup): void {
            foreach ($tablesByShipment as $table) {
                if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'shipment_id')) {
                    continue;
                }
                DB::table($table . ' as t')
                    ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                    ->whereNotNull('t.shipment_id')
                    ->where($missingShipment)
                    ->delete();
            }

            if (Schema::hasTable('pickup_request_shipments') && Schema::hasTable('pickup_requests')) {
                DB::table('pickup_request_shipments as t')
                    ->leftJoin('pickup_requests as p', 'p.id', '=', 't.pickup_request_id')
                    ->where($missingPickup)
                    ->delete();
            }

            if (Schema::hasTable('pickup_run_items') && Schema::hasTable('pickup_requests')) {
                DB::table('pickup_run_items as t')
                    ->leftJoin('pickup_requests as p', 'p.id', '=', 't.pickup_request_id')
                    ->where($missingPickup)
                    ->delete();
            }

            if (Schema::hasTable('invoices')) {
                DB::table('invoices as t')
                    ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                    ->whereNotNull('t.shipment_id')
                    ->where($missingShipment)
                    ->where('t.status', '!=', 'paid')
                    ->whereRaw('COALESCE(t.paid_amount, 0) = 0')
                    ->delete();

                DB::table('invoices as t')
                    ->leftJoin('shipments as s', 's.id', '=', 't.shipment_id')
                    ->whereNotNull('t.shipment_id')
                    ->where($missingShipment)
                    ->update(['t.shipment_id' => null]);
            }

            if (Schema::hasTable('pickup_runs') && Schema::hasTable('pickup_run_items')) {
                $prSets = [];
                if (Schema::hasColumn('pickup_runs', 'expected_count')) {
                    $prSets[] = "expected_count = (SELECT COUNT(*) FROM pickup_run_items pri WHERE pri.pickup_run_id = pr.id AND pri.status != 'removed')";
                }
                if (Schema::hasColumn('pickup_runs', 'picked_up_count')) {
                    $prSets[] = "picked_up_count = (SELECT COUNT(*) FROM pickup_run_items pri WHERE pri.pickup_run_id = pr.id AND pri.status = 'picked_up')";
                }
                if (Schema::hasColumn('pickup_runs', 'failed_count')) {
                    $prSets[] = "failed_count = (SELECT COUNT(*) FROM pickup_run_items pri WHERE pri.pickup_run_id = pr.id AND pri.status = 'failed')";
                }
                if ($prSets !== []) {
                    DB::statement('UPDATE pickup_runs pr SET ' . implode(', ', $prSets));
                }

                DB::statement("
                    UPDATE pickup_runs pr
                    SET status = 'cancelled'
                    WHERE status NOT IN ('closed', 'cancelled')
                      AND (SELECT COUNT(*) FROM pickup_run_items pri WHERE pri.pickup_run_id = pr.id AND pri.status != 'removed') = 0
                ");
            }

            if (Schema::hasTable('delivery_runs') && Schema::hasTable('delivery_run_items')) {
                $drSets = [
                    "expected_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed')",
                    "delivered_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status = 'delivered')",
                    "failed_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status = 'failed')",
                    "returned_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed' AND dri.outcome = 'returned')",
                    "cod_expected = COALESCE((SELECT ROUND(SUM(dri.cod_amount), 2) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed'), 0)",
                    "cod_collected = COALESCE((SELECT ROUND(SUM(CASE WHEN dri.status = 'delivered' AND dri.payment_method = 'cash' THEN dri.collected_amount ELSE 0 END), 2) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed'), 0)",
                ];
                if (Schema::hasColumn('delivery_runs', 'reattempt_count')) {
                    $drSets[] = "reattempt_count = (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed' AND dri.outcome = 'reattempt')";
                }
                if (Schema::hasColumn('delivery_runs', 'online_collected')) {
                    $drSets[] = "online_collected = COALESCE((SELECT ROUND(SUM(CASE WHEN dri.status = 'delivered' AND dri.payment_method = 'online' THEN dri.collected_amount ELSE 0 END), 2) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed'), 0)";
                }
                DB::statement('UPDATE delivery_runs dr SET ' . implode(', ', $drSets));

                $cancelSets = ["status = 'cancelled'"];
                if (Schema::hasColumn('delivery_runs', 'cancelled_at')) {
                    $cancelSets[] = 'cancelled_at = COALESCE(cancelled_at, NOW())';
                }
                DB::statement(
                    'UPDATE delivery_runs dr SET ' . implode(', ', $cancelSets) . "
                    WHERE status NOT IN ('closed', 'cancelled')
                      AND (SELECT COUNT(*) FROM delivery_run_items dri WHERE dri.delivery_run_id = dr.id AND dri.status != 'removed') = 0"
                );
            }

            if (Schema::hasTable('marketplace_bills') && Schema::hasTable('invoices') && Schema::hasColumn('marketplace_bills', 'total_amount')) {
                $deletedFilter = Schema::hasColumn('invoices', 'deleted_at') ? 'AND i.deleted_at IS NULL' : '';
                DB::statement("
                    UPDATE marketplace_bills mb
                    SET total_amount = COALESCE((SELECT ROUND(SUM(i.total_amount), 2) FROM invoices i WHERE i.marketplace_bill_id = mb.id {$deletedFilter}), 0)
                ");
            }

            if (Schema::hasTable('merchant_settlements') && Schema::hasTable('merchant_settlement_items') && Schema::hasColumn('merchant_settlement_items', 'net_amount')) {
                $sets = [];
                foreach (['total_amount', 'net_payable'] as $col) {
                    if (Schema::hasColumn('merchant_settlements', $col)) {
                        $sets[] = "{$col} = COALESCE((SELECT ROUND(SUM(msi.net_amount), 2) FROM merchant_settlement_items msi WHERE msi.merchant_settlement_id = ms.id), 0)";
                    }
                }
                if ($sets !== []) {
                    DB::statement('UPDATE merchant_settlements ms SET ' . implode(', ', $sets));
                }
            }

            if (
                Schema::hasTable('inter_branch_statements')
                && Schema::hasTable('inter_branch_statement_lines')
                && Schema::hasColumn('inter_branch_statement_lines', 'statement_id')
            ) {
                $ibsSets = [];
                if (Schema::hasColumn('inter_branch_statements', 'total_amount')) {
                    $ibsSets[] = 'total_amount = COALESCE((SELECT ROUND(SUM(l.amount), 2) FROM inter_branch_statement_lines l WHERE l.statement_id = ibs.id), 0)';
                }
                if (Schema::hasColumn('inter_branch_statements', 'line_count')) {
                    $ibsSets[] = 'line_count = (SELECT COUNT(*) FROM inter_branch_statement_lines l WHERE l.statement_id = ibs.id)';
                }
                if ($ibsSets !== []) {
                    DB::statement('UPDATE inter_branch_statements ibs SET ' . implode(', ', $ibsSets));
                }
            }
        });

        $this->info('Orphan cleanup and totals recalculation completed.');
        return self::SUCCESS;
    }
}
