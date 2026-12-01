<?php

declare(strict_types=1);

namespace Modules\Shipment\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Billing\Models\InterBranchStatement;
use Modules\Billing\Models\Invoice;
use Modules\Billing\Models\MarketplaceBill;
use Modules\Delivery\Models\DeliveryRun;
use Modules\Delivery\Models\DeliveryRunItem;
use Modules\Pickup\Models\PickupRequest;
use Modules\Pickup\Models\PickupRun;
use Modules\Pickup\Models\PickupRunItem;
use Modules\Settlement\Models\MerchantSettlement;
use Modules\Shipment\Models\Shipment;

class ShipmentDeletionService
{
    public function analyzeImpact(Shipment $shipment): array
    {
        $blockingReasons = [];
        $warnings = [];

        // 1. Pickups (pivot + direct shipment_id)
        $pivotPickupIds = Schema::hasTable('pickup_request_shipments')
            ? DB::table('pickup_request_shipments')
                ->where('shipment_id', $shipment->id)
                ->pluck('pickup_request_id')
                ->all()
            : [];

        $pickups = PickupRequest::query()
            ->where(function ($q) use ($shipment, $pivotPickupIds): void {
                $q->where('shipment_id', $shipment->id);
                if (! empty($pivotPickupIds)) {
                    $q->orWhereIn('id', $pivotPickupIds);
                }
            })
            ->get();

        $pickupImpact = [];
        $pickupRunIds = [];
        foreach ($pickups as $pickup) {
            $otherCount = Schema::hasTable('pickup_request_shipments')
                ? DB::table('pickup_request_shipments')
                    ->where('pickup_request_id', $pickup->id)
                    ->where('shipment_id', '!=', $shipment->id)
                    ->count()
                : 0;

            $action = $otherCount === 0 ? 'cancel_or_delete_pickup' : 'detach_from_pickup';
            $pickupImpact[] = [
                'id' => $pickup->id,
                'request_number' => $pickup->request_number,
                'status' => $pickup->status,
                'other_shipments_count' => $otherCount,
                'action' => $action,
            ];

            if ($pickup->pickup_run_id) {
                $pickupRunIds[] = (int) $pickup->pickup_run_id;
            }

            if ($otherCount === 0) {
                $warnings[] = "Pickup {$pickup->request_number} ({$pickup->status}) only contains this shipment and will be soft-deleted.";
            } else {
                $warnings[] = "Shipment will be detached from Pickup {$pickup->request_number} ({$otherCount} other shipment(s) remain).";
            }

            if (in_array((string) $pickup->status, ['picked_up', 'received', 'completed'], true)) {
                $blockingReasons[] = "Pickup {$pickup->request_number} is already {$pickup->status}.";
            }
        }

        // 2. Pickup Runs
        $pickupRunImpact = [];
        $uniquePickupRunIds = array_values(array_unique(array_filter($pickupRunIds)));
        if (! empty($uniquePickupRunIds)) {
            $runs = PickupRun::query()->whereIn('id', $uniquePickupRunIds)->get();
            foreach ($runs as $run) {
                $pickupRunImpact[] = [
                    'id' => $run->id,
                    'run_number' => $run->run_number,
                    'status' => $run->status,
                ];
                if (in_array((string) $run->status, ['in_progress', 'closed'], true)) {
                    $blockingReasons[] = "Pickup Run {$run->run_number} is currently {$run->status}.";
                } else {
                    $warnings[] = "Pickup Run {$run->run_number} counts will be recalculated.";
                }
            }
        }

        // 3. Deliveries & Delivery Runs
        $deliveryRunItems = DeliveryRunItem::query()
            ->where('shipment_id', $shipment->id)
            ->where('status', '!=', DeliveryRunItem::STATUS_REMOVED)
            ->get();

        $deliveryRunsImpact = [];
        if ($deliveryRunItems->isNotEmpty()) {
            $drIds = $deliveryRunItems->pluck('delivery_run_id')->unique()->values();
            $deliveryRuns = DeliveryRun::query()->whereIn('id', $drIds)->get();
            foreach ($deliveryRuns as $dr) {
                $deliveryRunsImpact[] = [
                    'id' => $dr->id,
                    'run_number' => $dr->run_number,
                    'status' => $dr->status,
                ];
                if (in_array((string) $dr->status, [DeliveryRun::STATUS_OUT, DeliveryRun::STATUS_CLOSED], true)) {
                    $blockingReasons[] = "Delivery Run {$dr->run_number} is {$dr->status}.";
                } else {
                    $warnings[] = "Shipment will be removed from Delivery Run {$dr->run_number} and run totals recalculated.";
                }
            }
        }

        // 4. Invoices & Marketplace Bills
        $invoices = Invoice::query()->where('shipment_id', $shipment->id)->get();
        $invoiceImpact = [];
        $marketplaceBillIds = [];
        foreach ($invoices as $inv) {
            $paidAmount = (float) ($inv->paid_amount ?? 0);
            $isPaid = $inv->status === 'paid' || $paidAmount > 0;
            $invoiceImpact[] = [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'status' => $inv->status,
                'total_amount' => (float) ($inv->total_amount ?? 0),
                'paid_amount' => $paidAmount,
                'marketplace_bill_id' => $inv->marketplace_bill_id,
            ];
            if ($inv->marketplace_bill_id) {
                $marketplaceBillIds[] = (int) $inv->marketplace_bill_id;
            }
            if ($isPaid) {
                $blockingReasons[] = "Invoice {$inv->invoice_number} has recorded payments ({$inv->status}). Reverse payment first or use Force Delete.";
            } else {
                $warnings[] = "Unpaid Invoice {$inv->invoice_number} will be soft-deleted.";
            }
        }

        $marketplaceBillsImpact = [];
        $uniqueBillIds = array_values(array_unique(array_filter($marketplaceBillIds)));
        if (! empty($uniqueBillIds)) {
            $bills = MarketplaceBill::query()->whereIn('id', $uniqueBillIds)->get();
            foreach ($bills as $bill) {
                $marketplaceBillsImpact[] = [
                    'id' => $bill->id,
                    'bill_number' => $bill->bill_number,
                    'status' => $bill->status,
                    'total_amount' => (float) ($bill->total_amount ?? 0),
                ];
                if (in_array((string) $bill->status, ['paid', 'partially_paid'], true)) {
                    $blockingReasons[] = "Marketplace Bill {$bill->bill_number} is {$bill->status}.";
                } else {
                    $warnings[] = "Marketplace Bill {$bill->bill_number} totals will be recalculated.";
                }
            }
        }

        // 5. POD / COD & Merchant Settlements
        $podRecords = Schema::hasTable('pod_records')
            ? DB::table('pod_records')->where('shipment_id', $shipment->id)->get()
            : collect();
        $podImpact = [];
        foreach ($podRecords as $pod) {
            $podImpact[] = [
                'id' => $pod->id,
                'amount' => (float) ($pod->amount ?? $pod->cod_amount ?? 0),
                'status' => $pod->status ?? 'pending',
            ];
            if (in_array((string) ($pod->status ?? ''), ['deposited', 'settled', 'verified'], true)) {
                $blockingReasons[] = "POD/COD record #{$pod->id} is already {$pod->status}.";
            } elseif (in_array((string) ($pod->status ?? ''), ['collected'], true)) {
                $warnings[] = "Collected POD/COD record #{$pod->id} will be removed.";
            }
        }

        $settlementItems = Schema::hasTable('merchant_settlement_items')
            ? DB::table('merchant_settlement_items')->where('shipment_id', $shipment->id)->get()
            : collect();
        $settlementImpact = [];
        if ($settlementItems->isNotEmpty()) {
            $settlementIds = $settlementItems->pluck('merchant_settlement_id')->unique()->values();
            $settlements = MerchantSettlement::query()->whereIn('id', $settlementIds)->get();
            foreach ($settlements as $s) {
                $settlementImpact[] = [
                    'id' => $s->id,
                    'settlement_number' => $s->settlement_number ?? "#{$s->id}",
                    'status' => $s->status,
                    'total_amount' => (float) ($s->total_amount ?? $s->net_payable ?? 0),
                ];
                if (in_array((string) $s->status, ['paid', 'settled', 'completed'], true)) {
                    $blockingReasons[] = "Merchant Settlement " . ($s->settlement_number ?? "#{$s->id}") . " is already {$s->status}.";
                } else {
                    $warnings[] = "Merchant Settlement " . ($s->settlement_number ?? "#{$s->id}") . " totals will be recalculated.";
                }
            }
        }

        // 6. Inter-Branch Statements & Branch Shares
        $statementLines = Schema::hasTable('inter_branch_statement_lines')
            ? DB::table('inter_branch_statement_lines')->where('shipment_id', $shipment->id)->get()
            : collect();
        $statementImpact = [];
        if ($statementLines->isNotEmpty()) {
            $stmtIds = $statementLines->pluck('inter_branch_statement_id')->unique()->values();
            $statements = InterBranchStatement::query()->whereIn('id', $stmtIds)->get();
            foreach ($statements as $stmt) {
                $statementImpact[] = [
                    'id' => $stmt->id,
                    'statement_number' => $stmt->statement_number ?? "#{$stmt->id}",
                    'status' => $stmt->status,
                    'total_amount' => (float) ($stmt->total_amount ?? 0),
                ];
                if (in_array((string) $stmt->status, ['issued', 'paid', 'received'], true)) {
                    $blockingReasons[] = "Inter-Branch Statement " . ($stmt->statement_number ?? "#{$stmt->id}") . " is {$stmt->status}.";
                } else {
                    $warnings[] = "Draft Inter-Branch Statement " . ($stmt->statement_number ?? "#{$stmt->id}") . " totals will be recalculated.";
                }
            }
        }

        $branchSharesCount = Schema::hasTable('shipment_branch_shares')
            ? DB::table('shipment_branch_shares')->where('shipment_id', $shipment->id)->count()
            : 0;
        if ($branchSharesCount > 0) {
            $warnings[] = "{$branchSharesCount} branch share split record(s) will be removed.";
        }

        return [
            'shipment' => [
                'id' => $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'status' => $shipment->status,
            ],
            'can_delete' => empty($blockingReasons),
            'requires_force' => ! empty($blockingReasons),
            'blocking_reasons' => array_values(array_unique($blockingReasons)),
            'warnings' => array_values(array_unique($warnings)),
            'impact' => [
                'pickups' => $pickupImpact,
                'pickup_runs' => $pickupRunImpact,
                'delivery_runs' => $deliveryRunsImpact,
                'invoices' => $invoiceImpact,
                'marketplace_bills' => $marketplaceBillsImpact,
                'pod_records' => $podImpact,
                'settlements' => $settlementImpact,
                'inter_branch_statements' => $statementImpact,
                'branch_shares_count' => $branchSharesCount,
            ],
        ];
    }

    public function delete(Shipment $shipment, ?User $actor = null, bool $force = false): array
    {
        $analysis = $this->analyzeImpact($shipment);

        if (! $analysis['can_delete']) {
            $canForce = $actor && ($actor->isSuperAdmin() || $actor->can('shipments.force_delete'));
            if (! $force || ! $canForce) {
                throw ValidationException::withMessages([
                    'shipment' => $analysis['blocking_reasons'],
                ]);
            }
        }

        return DB::transaction(function () use ($shipment, $analysis, $force): array {
            // 1. Handle Pickups & Pickup Runs
            $pivotPickupIds = Schema::hasTable('pickup_request_shipments')
                ? DB::table('pickup_request_shipments')
                    ->where('shipment_id', $shipment->id)
                    ->pluck('pickup_request_id')
                    ->all()
                : [];

            $pickups = PickupRequest::query()
                ->where(function ($q) use ($shipment, $pivotPickupIds): void {
                    $q->where('shipment_id', $shipment->id);
                    if (! empty($pivotPickupIds)) {
                        $q->orWhereIn('id', $pivotPickupIds);
                    }
                })
                ->get();

            if (Schema::hasTable('pickup_request_shipments')) {
                DB::table('pickup_request_shipments')->where('shipment_id', $shipment->id)->delete();
            }

            $touchedPickupRunIds = [];
            foreach ($pickups as $pickup) {
                $remainingIds = Schema::hasTable('pickup_request_shipments')
                    ? DB::table('pickup_request_shipments')
                        ->where('pickup_request_id', $pickup->id)
                        ->pluck('shipment_id')
                        ->all()
                    : [];

                if (empty($remainingIds)) {
                    if ($pickup->pickup_run_id) {
                        $touchedPickupRunIds[] = (int) $pickup->pickup_run_id;
                        PickupRunItem::query()->where('pickup_request_id', $pickup->id)->delete();
                    }
                    $pickup->delete();
                } else {
                    $updates = ['parcel_quantity' => count($remainingIds)];
                    if ((int) $pickup->shipment_id === (int) $shipment->id) {
                        $updates['shipment_id'] = (int) $remainingIds[0];
                    }
                    $pickup->update($updates);
                }
            }

            foreach (array_unique($touchedPickupRunIds) as $prId) {
                if ($run = PickupRun::query()->find($prId)) {
                    $active = $run->items()->where('status', '!=', PickupRunItem::STATUS_REMOVED)->get();
                    $run->update([
                        'expected_count' => $active->count(),
                        'picked_up_count' => $active->where('status', PickupRunItem::STATUS_PICKED_UP)->count(),
                        'failed_count' => $active->where('status', PickupRunItem::STATUS_FAILED)->count(),
                    ]);
                }
            }

            // 2. Handle Delivery Run Items & Delivery Runs
            $affectedDrIds = DeliveryRunItem::query()
                ->where('shipment_id', $shipment->id)
                ->pluck('delivery_run_id')
                ->unique()
                ->all();

            DeliveryRunItem::query()->where('shipment_id', $shipment->id)->delete();

            foreach ($affectedDrIds as $drId) {
                if ($dr = DeliveryRun::query()->find($drId)) {
                    $active = $dr->items()->where('status', '!=', DeliveryRunItem::STATUS_REMOVED)->get();
                    $dr->update([
                        'expected_count' => $active->count(),
                        'delivered_count' => $active->where('outcome', 'delivered')->count(),
                        'failed_count' => $active->where('outcome', 'failed')->count(),
                        'returned_count' => $active->where('outcome', 'returned')->count(),
                        'cod_expected' => round((float) $active->sum('cod_expected'), 2),
                        'cod_collected' => round((float) $active->sum('cod_collected'), 2),
                    ]);
                }
            }

            // 3. Handle Invoices & Marketplace Bills
            $invoices = Invoice::query()->where('shipment_id', $shipment->id)->get();
            $affectedBillIds = [];
            foreach ($invoices as $inv) {
                if ($inv->marketplace_bill_id) {
                    $affectedBillIds[] = (int) $inv->marketplace_bill_id;
                }
                $isPaid = $inv->status === 'paid' || (float) ($inv->paid_amount ?? 0) > 0;
                if ($isPaid && $force) {
                    // Keep paid financial ledger intact, detach shipment reference
                    $inv->update(['shipment_id' => null]);
                } else {
                    $inv->update(['marketplace_bill_id' => null]);
                    $inv->delete();
                }
            }

            foreach (array_unique($affectedBillIds) as $billId) {
                if ($bill = MarketplaceBill::query()->find($billId)) {
                    $remainingTotal = (float) Invoice::query()
                        ->where('marketplace_bill_id', $bill->id)
                        ->sum('total_amount');
                    $bill->update(['total_amount' => round($remainingTotal, 2)]);
                }
            }

            // 4. Handle POD & Merchant Settlements
            if (Schema::hasTable('pod_records')) {
                $podQuery = DB::table('pod_records')->where('shipment_id', $shipment->id);
                if ($force) {
                    $podQuery->delete();
                } else {
                    $podQuery->whereNotIn('status', ['deposited', 'settled', 'verified'])->delete();
                }
            }

            if (Schema::hasTable('merchant_settlement_items')) {
                $affectedSettlementIds = DB::table('merchant_settlement_items')
                    ->where('shipment_id', $shipment->id)
                    ->pluck('merchant_settlement_id')
                    ->unique()
                    ->all();

                DB::table('merchant_settlement_items')->where('shipment_id', $shipment->id)->delete();

                foreach ($affectedSettlementIds as $settlementId) {
                    if ($settlement = MerchantSettlement::query()->find($settlementId)) {
                        $sum = (float) DB::table('merchant_settlement_items')
                            ->where('merchant_settlement_id', $settlement->id)
                            ->sum('net_amount');
                        $updates = [];
                        if (Schema::hasColumn('merchant_settlements', 'total_amount')) {
                            $updates['total_amount'] = round($sum, 2);
                        }
                        if (Schema::hasColumn('merchant_settlements', 'net_payable')) {
                            $updates['net_payable'] = round($sum, 2);
                        }
                        if (! empty($updates)) {
                            $settlement->update($updates);
                        }
                    }
                }
            }

            // 5. Handle Inter-Branch Statements & Branch Shares
            if (Schema::hasTable('inter_branch_statement_lines')) {
                $affectedStmtIds = DB::table('inter_branch_statement_lines')
                    ->where('shipment_id', $shipment->id)
                    ->pluck('inter_branch_statement_id')
                    ->unique()
                    ->all();

                DB::table('inter_branch_statement_lines')->where('shipment_id', $shipment->id)->delete();

                foreach ($affectedStmtIds as $stmtId) {
                    if ($stmt = InterBranchStatement::query()->find($stmtId)) {
                        $sum = (float) DB::table('inter_branch_statement_lines')
                            ->where('inter_branch_statement_id', $stmt->id)
                            ->sum('amount');
                        $stmt->update(['total_amount' => round($sum, 2)]);
                    }
                }
            }

            if (Schema::hasTable('shipment_branch_shares')) {
                DB::table('shipment_branch_shares')->where('shipment_id', $shipment->id)->delete();
            }
            if (Schema::hasTable('branch_commission_bills')) {
                DB::table('branch_commission_bills')->where('shipment_id', $shipment->id)->delete();
            }

            // 6. Soft-delete the Shipment
            $shipment->delete();

            return $analysis;
        });
    }
}
