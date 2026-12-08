<?php

namespace Modules\Settlement\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use App\Support\FinanceBranchScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Modules\Merchant\Models\Merchant;
use Modules\POD\Models\PodRecord;
use Modules\Settlement\Models\MerchantSettlement;
use Modules\Settlement\Models\MerchantSettlementItem;
use Modules\Settlement\Services\SettlementHamroPayService;
use Modules\Settlement\Services\SettlementWorkflowService;
use Modules\Shipment\Models\Shipment;

class SettlementController extends Controller
{
    public function __construct(
        private SettlementWorkflowService $settlements,
        private SettlementHamroPayService $hamroPaySettlements,
    ) {}

    public function index(Request $request)
    {
        $query = MerchantSettlement::query()
            ->with([
                'items',
                'merchant:id,name,code,external_store_id,marketplace_id',
                'merchant.marketplace:id,name,code',
            ])
            ->latest();

        if ($request->user()->role === 'merchant') {
            $query->where('merchant_id', $request->user()->merchant_id);
        }

        // Branch users: only settlements with shipments owned by their branch.
        FinanceBranchScope::scopeSettlements($query, $request->user());

        $this->applySettlementFilters($query, $request);

        // Summary cards use the same branch scope + merchant/marketplace filters,
        // but not the status/date filters (so the cards stay meaningful).
        $summaryBase = MerchantSettlement::query();
        if ($request->user()->role === 'merchant') {
            $summaryBase->where('merchant_id', $request->user()->merchant_id);
        }
        FinanceBranchScope::scopeSettlements($summaryBase, $request->user());
        $summaryRequest = $request->duplicate($request->except(['status', 'from', 'to', 'search']));
        $this->applySettlementFilters($summaryBase, $summaryRequest);
        $monthStart = now()->startOfMonth();
        $agg = (clone $summaryBase)->selectRaw("
            SUM(CASE WHEN status IN ('pending','processing','approved') THEN 1 ELSE 0 END) pending_count,
            COALESCE(SUM(CASE WHEN status IN ('pending','processing','approved') THEN final_payable_amount ELSE 0 END),0) pending_amount,
            SUM(CASE WHEN status IN ('settled','paid') AND settled_at >= ? THEN 1 ELSE 0 END) paid_month_count,
            COALESCE(SUM(CASE WHEN status IN ('settled','paid') AND settled_at >= ? THEN final_payable_amount ELSE 0 END),0) paid_month_amount,
            SUM(CASE WHEN status IN ('settled','paid') THEN 1 ELSE 0 END) paid_count,
            COALESCE(SUM(CASE WHEN status IN ('settled','paid') THEN final_payable_amount ELSE 0 END),0) paid_amount
        ", [$monthStart, $monthStart])->first();

        $paginator = $query->paginate(min((int) $request->get('per_page', 20), 100));
        $paginator->getCollection()->transform(fn (MerchantSettlement $row) => $this->presentSettlement($row));

        $payload = $paginator->toArray();
        $payload['summary'] = [
            'pending_count' => (int) ($agg->pending_count ?? 0),
            'pending_amount' => round((float) ($agg->pending_amount ?? 0), 2),
            'paid_this_month_count' => (int) ($agg->paid_month_count ?? 0),
            'paid_this_month_amount' => round((float) ($agg->paid_month_amount ?? 0), 2),
            'paid_count' => (int) ($agg->paid_count ?? 0),
            'paid_amount' => round((float) ($agg->paid_amount ?? 0), 2),
            'since' => $monthStart->toDateString(),
        ];

        return ApiResponse::success($payload);
    }

    /**
     * Cash POD waiting for branch deposit (and shipment fallbacks).
     * This is where a rider cash-complete lands BEFORE any settlement row exists.
     */
    public function pendingCash(Request $request)
    {
        $perPage = (int) $request->get('per_page', 100);
        $merchantId = $request->filled('merchant_id') ? (int) $request->input('merchant_id') : null;
        $marketplaceId = $request->filled('marketplace_id') ? (int) $request->input('marketplace_id') : null;
        $merchantSearch = trim((string) $request->input('merchant', $request->input('q', '')));

        $user = $request->user();

        $recordsQuery = PodRecord::query();
        FinanceBranchScope::scopePodRecords($recordsQuery, $user);

        $records = $recordsQuery
            ->with([
                'shipment',
                'merchant:id,name,code,external_store_id,marketplace_id',
                'merchant.marketplace:id,name,code',
            ])
            ->where('status', 'collected')
            ->where(function ($q) {
                $q->whereNull('payment_destination')
                    ->orWhere('payment_destination', '!=', 'merchant');
            })
            ->when($merchantId, fn ($q) => $q->where('merchant_id', $merchantId))
            ->when($marketplaceId, function ($q) use ($marketplaceId) {
                $q->whereHas('merchant', fn ($mq) => $mq->where('marketplace_id', $marketplaceId));
            })
            ->when($merchantSearch !== '', function ($q) use ($merchantSearch) {
                if (ctype_digit($merchantSearch)) {
                    $q->where('merchant_id', (int) $merchantSearch);
                } else {
                    $q->whereHas('merchant', function ($mq) use ($merchantSearch) {
                        $like = '%'.$merchantSearch.'%';
                        $mq->where('name', 'like', $like)
                            ->orWhere('external_store_id', 'like', $like)
                            ->orWhere('code', 'like', $like);
                    });
                }
            })
            ->latest()
            ->limit($perPage)
            ->get();

        $coveredShipmentIds = $records->pluck('shipment_id')->filter()->all();

        // Fallback: shipment marked pending_deposit but POD row missing / wrong status.
        $orphanQuery = Shipment::query();
        FinanceBranchScope::scopeShipments($orphanQuery, $user);

        $orphanShipments = $orphanQuery
            ->with([
                'merchant:id,name,code,external_store_id,marketplace_id',
                'merchant.marketplace:id,name,code',
            ])
            ->where('status', 'delivered')
            ->where('settlement_status', 'pending_deposit')
            ->when($coveredShipmentIds !== [], fn ($q) => $q->whereNotIn('id', $coveredShipmentIds))
            ->when($merchantId, fn ($q) => $q->where('merchant_id', $merchantId))
            ->when($marketplaceId, function ($q) use ($marketplaceId) {
                $q->where(function ($inner) use ($marketplaceId) {
                    $inner->where('marketplace_id', $marketplaceId)
                        ->orWhereHas('merchant', fn ($mq) => $mq->where('marketplace_id', $marketplaceId));
                });
            })
            ->when($merchantSearch !== '', function ($q) use ($merchantSearch) {
                if (ctype_digit($merchantSearch)) {
                    $q->where('merchant_id', (int) $merchantSearch);
                } else {
                    $q->whereHas('merchant', function ($mq) use ($merchantSearch) {
                        $like = '%'.$merchantSearch.'%';
                        $mq->where('name', 'like', $like)
                            ->orWhere('external_store_id', 'like', $like)
                            ->orWhere('code', 'like', $like);
                    });
                }
            })
            ->latest('delivered_at')
            ->limit($perPage)
            ->get();

        // Resolve delivery runs and rider details for all shipments
        $allShipmentIds = $records->pluck('shipment_id')
            ->merge($orphanShipments->pluck('id'))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $runItems = collect();
        if (!empty($allShipmentIds)) {
            $runItems = DB::table('delivery_run_items')
                ->join('delivery_runs', 'delivery_runs.id', '=', 'delivery_run_items.delivery_run_id')
                ->leftJoin('users as riders', 'riders.id', '=', 'delivery_runs.rider_user_id')
                ->whereIn('delivery_run_items.shipment_id', $allShipmentIds)
                ->select([
                    'delivery_run_items.shipment_id',
                    'delivery_runs.id as delivery_run_id',
                    'delivery_runs.run_number',
                    'delivery_runs.status as run_status',
                    'delivery_runs.rider_user_id',
                    'delivery_runs.dispatched_at as run_dispatched_at',
                    'delivery_runs.completed_at as run_completed_at',
                    'riders.name as rider_name',
                    'riders.phone as rider_phone',
                ])
                ->orderByDesc('delivery_run_items.id')
                ->get()
                ->keyBy('shipment_id');
        }

        $allCollectorIds = $records->pluck('collected_by')->filter()->unique()->values()->all();
        $collectors = !empty($allCollectorIds)
            ? DB::table('users')->whereIn('id', $allCollectorIds)->select('id', 'name', 'phone')->get()->keyBy('id')
            : collect();

        $rows = $records->map(function (PodRecord $record) use ($runItems, $collectors) {
            $merchant = $record->merchant;
            $runInfo = $runItems->get($record->shipment_id);
            $collector = $collectors->get($record->collected_by);

            $riderName = $collector?->name ?? $runInfo?->rider_name ?? ($record->collected_by ? "Rider #{$record->collected_by}" : null);
            $riderPhone = $collector?->phone ?? $runInfo?->rider_phone;

            return [
                'id' => $record->id,
                'source' => 'pod_record',
                'pod_record_id' => $record->id,
                'shipment_id' => $record->shipment_id,
                'merchant_id' => $record->merchant_id,
                'merchant_name' => $this->merchantName($merchant),
                'external_store_id' => $merchant?->external_store_id,
                'marketplace_id' => $merchant?->marketplace_id,
                'marketplace_name' => $merchant?->marketplace?->name,
                'merchant' => $this->merchantBrief($merchant),
                'collected_by' => $record->collected_by,
                'collector_name' => $riderName,
                'collector_phone' => $riderPhone,
                'delivery_run_id' => $runInfo?->delivery_run_id,
                'delivery_run_number' => $runInfo?->run_number,
                'run_status' => $runInfo?->run_status,
                'pod_amount' => $record->pod_amount,
                'collected_amount' => $record->collected_amount,
                'status' => $record->status,
                'tracking_number' => $record->shipment?->tracking_number,
                'settlement_status' => $record->shipment?->settlement_status,
                'can_deposit' => true,
            ];
        })->values();

        foreach ($orphanShipments as $shipment) {
            $merchant = $shipment->merchant;
            $runInfo = $runItems->get($shipment->id);
            $riderName = $runInfo?->rider_name;
            $riderPhone = $runInfo?->rider_phone;

            $rows->push([
                'id' => 'shipment-'.$shipment->id,
                'source' => 'shipment_fallback',
                'pod_record_id' => null,
                'shipment_id' => $shipment->id,
                'merchant_id' => $shipment->merchant_id,
                'merchant_name' => $this->merchantName($merchant),
                'external_store_id' => $merchant?->external_store_id,
                'marketplace_id' => $shipment->marketplace_id ?: $merchant?->marketplace_id,
                'marketplace_name' => $merchant?->marketplace?->name,
                'merchant' => $this->merchantBrief($merchant),
                'collected_by' => null,
                'collector_name' => $riderName,
                'collector_phone' => $riderPhone,
                'delivery_run_id' => $runInfo?->delivery_run_id,
                'delivery_run_number' => $runInfo?->run_number,
                'run_status' => $runInfo?->run_status,
                'pod_amount' => $shipment->pod_amount,
                'collected_amount' => $shipment->pod_amount,
                'status' => 'pending_deposit_no_pod_row',
                'tracking_number' => $shipment->tracking_number,
                'settlement_status' => $shipment->settlement_status,
                'can_deposit' => false,
            ]);
        }

        // Group into delivery runs for 1-click run reconciliation.
        // Include all runs with pending cash, active road runs, and completed runs with returns/failed parcels.
        $runIdsFromRows = $rows->pluck('delivery_run_id')->filter()->unique()->all();

        $activeBranchRunsQuery = \Modules\Delivery\Models\DeliveryRun::query();
        FinanceBranchScope::scopeBranchColumn($activeBranchRunsQuery, $user, 'branch_id');
        $activeBranchRuns = $activeBranchRunsQuery
            ->with(['rider:id,name,phone'])
            ->where(function ($q) use ($runIdsFromRows) {
                if (!empty($runIdsFromRows)) {
                    $q->whereIn('id', $runIdsFromRows);
                }
                $q->orWhereIn('status', ['out_for_delivery', 'completed'])
                  ->orWhere(function ($sub) {
                      $sub->where('status', 'closed')
                          ->where('cash_deposited', false)
                          ->where('created_at', '>=', now()->subDays(14));
                  })
                  ->orWhere(function ($sub) {
                      $sub->where('failed_count', '>', 0)
                          ->where('created_at', '>=', now()->subDays(14));
                  });
            })
            ->latest('id')
            ->limit(100)
            ->get();

        $allRunIds = $activeBranchRuns->pluck('id')->merge($runIdsFromRows)->unique()->filter()->values()->all();
        $runItemsGrouped = collect();
        if (!empty($allRunIds)) {
            $runItemsGrouped = DB::table('delivery_run_items')
                ->join('shipments', 'shipments.id', '=', 'delivery_run_items.shipment_id')
                ->leftJoin('merchants', 'merchants.id', '=', 'shipments.merchant_id')
                ->leftJoin('pod_records', function ($join) {
                    $join->on('pod_records.shipment_id', '=', 'shipments.id')
                        ->where('pod_records.status', '=', 'collected');
                })
                ->whereIn('delivery_run_items.delivery_run_id', $allRunIds)
                ->select([
                    'delivery_run_items.id as item_id',
                    'delivery_run_items.delivery_run_id',
                    'delivery_run_items.shipment_id',
                    'delivery_run_items.status as item_status',
                    'delivery_run_items.outcome',
                    'delivery_run_items.reason as item_reason',
                    'delivery_run_items.collected_amount as item_collected_amount',
                    'delivery_run_items.cod_amount as item_cod_amount',
                    'shipments.tracking_number',
                    'shipments.merchant_id',
                    'shipments.status as shipment_status',
                    'shipments.pod_status',
                    'shipments.settlement_status',
                    'merchants.name as merchant_name',
                    'merchants.external_store_id',
                    'pod_records.id as pod_record_id',
                    'pod_records.status as pod_record_status',
                ])
                ->orderBy('delivery_run_items.sequence')
                ->orderBy('delivery_run_items.id')
                ->get()
                ->groupBy('delivery_run_id');
        }

        $runsMap = [];
        foreach ($activeBranchRuns as $run) {
            $runKey = (string) $run->id;
            $itemsForRun = $runItemsGrouped->get($run->id, collect());

            $shipmentsList = [];
            $podRecordIds = [];
            $totalCollected = 0.0;

            foreach ($itemsForRun as $item) {
                $isDelivered = in_array($item->item_status, ['delivered', 'collected'], true) || in_array($item->shipment_status, ['delivered'], true);
                $isFailed = in_array($item->item_status, ['failed', 'removed'], true) || in_array($item->shipment_status, ['failed', 'cancelled'], true);
                $canDepositItem = !empty($item->pod_record_id) && $item->pod_record_status === 'collected';
                if ($canDepositItem) {
                    $podRecordIds[] = $item->pod_record_id;
                }
                $colAmt = (float) ($item->item_collected_amount ?? ($canDepositItem ? $item->item_cod_amount : 0));
                $totalCollected += $colAmt;

                $shipmentsList[] = [
                    'id' => $item->item_id,
                    'item_id' => $item->item_id,
                    'pod_record_id' => $item->pod_record_id,
                    'shipment_id' => $item->shipment_id,
                    'tracking_number' => $item->tracking_number,
                    'merchant_name' => $item->merchant_name,
                    'collected_amount' => $colAmt,
                    'cod_amount' => (float) ($item->item_cod_amount ?? 0),
                    'status' => $item->item_status ?: $item->shipment_status,
                    'outcome' => $item->outcome,
                    'failure_reason' => $item->item_reason,
                    'can_deposit' => $canDepositItem,
                    'is_failed' => $isFailed,
                    'is_delivered' => $isDelivered,
                ];
            }

            // Also include any fallback row that might belong to this run
            $matchingRows = $rows->where('delivery_run_id', $run->id);
            foreach ($matchingRows as $mRow) {
                if (!empty($mRow['pod_record_id']) && !in_array($mRow['pod_record_id'], $podRecordIds, true)) {
                    $podRecordIds[] = $mRow['pod_record_id'];
                }
            }

            $runsMap[$runKey] = [
                'key' => $runKey,
                'is_direct' => false,
                'delivery_run_id' => $run->id,
                'run_number' => $run->run_number,
                'run_status' => $run->status,
                'rider_id' => $run->rider_user_id,
                'rider_name' => $run->rider?->name ?? ($run->rider_user_id ? "Rider #{$run->rider_user_id}" : '-'),
                'rider_phone' => $run->rider?->phone,
                'expected_count' => (int) ($run->expected_count ?? count($shipmentsList)),
                'delivered_count' => (int) ($run->delivered_count ?? count(array_filter($shipmentsList, fn ($s) => $s['is_delivered']))),
                'failed_count' => (int) ($run->failed_count ?? count(array_filter($shipmentsList, fn ($s) => $s['is_failed']))),
                'returned_count' => (int) ($run->returned_count ?? 0),
                'parcel_count' => count($shipmentsList),
                'total_collected_amount' => round($run->cod_collected ?: $totalCollected, 2),
                'pod_record_ids' => array_values(array_unique($podRecordIds)),
                'can_deposit_all' => count($podRecordIds) > 0,
                'cash_deposited' => (bool) $run->cash_deposited,
                'shipments' => $shipmentsList,
            ];
        }

        // Direct / Standalone Deliveries (parcels without delivery run)
        $directRows = $rows->filter(fn ($r) => empty($r['delivery_run_id']));
        if ($directRows->isNotEmpty()) {
            $directShipments = $directRows->map(fn ($r) => [
                'id' => $r['id'],
                'pod_record_id' => $r['pod_record_id'],
                'shipment_id' => $r['shipment_id'],
                'tracking_number' => $r['tracking_number'],
                'merchant_name' => $r['merchant_name'],
                'collected_amount' => $r['collected_amount'],
                'cod_amount' => $r['collected_amount'],
                'status' => $r['status'],
                'outcome' => null,
                'failure_reason' => null,
                'can_deposit' => $r['can_deposit'],
                'is_failed' => false,
                'is_delivered' => true,
            ])->values()->all();

            $runsMap['direct'] = [
                'key' => 'direct',
                'is_direct' => true,
                'delivery_run_id' => null,
                'run_number' => 'Direct / Standalone Deliveries',
                'run_status' => 'completed',
                'rider_id' => null,
                'rider_name' => 'Direct / Branch',
                'rider_phone' => null,
                'expected_count' => $directRows->count(),
                'delivered_count' => $directRows->count(),
                'failed_count' => 0,
                'returned_count' => 0,
                'parcel_count' => $directRows->count(),
                'total_collected_amount' => round($directRows->sum(fn ($r) => (float) ($r['collected_amount'] ?? 0)), 2),
                'pod_record_ids' => $directRows->pluck('pod_record_id')->filter()->values()->all(),
                'can_deposit_all' => true,
                'cash_deposited' => false,
                'shipments' => $directShipments,
            ];
        }

        $pendingRuns = array_values($runsMap);
        usort($pendingRuns, function ($a, $b) {
            if (!empty($a['is_direct'])) return 1;
            if (!empty($b['is_direct'])) return -1;
            return ($b['delivery_run_id'] ?? 0) <=> ($a['delivery_run_id'] ?? 0);
        });

        $readyQuery = Shipment::query();
        FinanceBranchScope::scopeShipments($readyQuery, $user);
        $readyCount = $readyQuery
            ->where('status', 'delivered')
            ->where('settlement_status', 'ready')
            ->count();

        $settlementCountQuery = MerchantSettlement::query();
        FinanceBranchScope::scopeSettlements($settlementCountQuery, $user);

        return ApiResponse::success([
            'pending_deposit' => $rows,
            'pending_runs' => $pendingRuns,
            'counts' => [
                'awaiting_branch_deposit' => $rows->count(),
                'pending_runs_count' => count(array_filter($pendingRuns, fn ($r) => !$r['is_direct'])),
                'ready_to_settle' => $readyCount,
                'settlements' => $settlementCountQuery->count(),
            ],
            'hint' => 'Reconcile and deposit cash per Delivery Run from riders. Deposited cash immediately enables store payout settlements in the Payouts tab.',
            'filters' => [
                'marketplace_id' => $marketplaceId,
                'merchant_id' => $merchantId,
                'merchant' => $merchantSearch !== '' ? $merchantSearch : null,
            ],
        ]);
    }

    /**
     * Preview what a settlement would include (accountable breakdown).
     */
    public function preview(Request $request)
    {
        $data = $request->validate([
            'merchant_id' => ['required', 'exists:merchants,id'],
            'period_from' => ['nullable', 'date'],
            'period_to' => ['nullable', 'date'],
            'cash_path' => ['nullable', 'string', 'in:after_deposit,on_collection'],
            'adjustments' => ['nullable', 'numeric'],
        ]);

        $cashPath = $data['cash_path'] ?? SettlementWorkflowService::PATH_AFTER_DEPOSIT;
        $shipments = $this->onlyBranchShipments($this->settlements->eligibleShipments(
            (int) $data['merchant_id'],
            $cashPath,
            $data['period_from'] ?? null,
            $data['period_to'] ?? null,
        ), $request->user());

        $lines = [];
        $totalPod = 0.0;
        $totalDelivery = 0.0;
        $totalPodCharges = 0.0;

        foreach ($shipments as $shipment) {
            $line = $this->settlements->lineNet($shipment, $cashPath);
            $totalPod += $line['pod_amount'];
            $totalDelivery += $line['delivery_charge'];
            $totalPodCharges += $line['pod_charge'];
            $lines[] = [
                'shipment_id' => $shipment->id,
                'tracking_number' => $shipment->tracking_number,
                'payment_type' => $shipment->payment_type,
                'pod_status' => $shipment->pod_status,
                'settlement_status' => $shipment->settlement_status,
                'delivery_charge_paid_by' => $shipment->delivery_charge_paid_by,
                'delivered_at' => optional($shipment->delivered_at)->toIso8601String(),
                ...$line,
            ];
        }

        $adjustments = (float) ($data['adjustments'] ?? 0);
        $final = $totalPod + $adjustments; // delivery fees billed separately via invoices
        $merchant = Merchant::query()
            ->with('marketplace:id,name,code')
            ->find($data['merchant_id']);

        return ApiResponse::success([
            'cash_path' => $cashPath,
            'merchant_id' => (int) $data['merchant_id'],
            'merchant_name' => $this->merchantName($merchant),
            'external_store_id' => $merchant?->external_store_id,
            'marketplace_id' => $merchant?->marketplace_id,
            'marketplace_name' => $merchant?->marketplace?->name,
            'shipment_count' => count($lines),
            'total_pod_collected' => round($totalPod, 2),
            'total_delivery_charges' => round($totalDelivery, 2),
            'total_pod_charges' => round($totalPodCharges, 2),
            'adjustments' => round($adjustments, 2),
            'final_payable_amount' => round($final, 2),
            'lines' => $lines,
        ]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'merchant_id' => ['required', 'exists:merchants,id'],
            'period_from' => ['nullable', 'date'],
            'period_to' => ['nullable', 'date'],
            'adjustments' => ['nullable', 'numeric'],
            'cash_path' => ['nullable', 'string', 'in:after_deposit,on_collection'],
        ]);

        $cashPath = $data['cash_path'] ?? SettlementWorkflowService::PATH_AFTER_DEPOSIT;

        $user = $request->user();
        $settlement = DB::transaction(function () use ($data, $cashPath, $user) {
            $shipments = $this->onlyBranchShipments($this->settlements->eligibleShipments(
                (int) $data['merchant_id'],
                $cashPath,
                $data['period_from'] ?? null,
                $data['period_to'] ?? null,
            ), $user);

            if ($shipments->isEmpty()) {
                throw ValidationException::withMessages([
                    'merchant_id' => [
                        'No accountable shipments to settle for this merchant (POD cash and/or merchant delivery charges).',
                    ],
                ]);
            }

            $totalPod = 0.0;
            $totalDelivery = 0.0;
            $totalPodCharges = 0.0;
            $built = [];

            foreach ($shipments as $shipment) {
                $line = $this->settlements->lineNet($shipment, $cashPath);
                if (! $line['include']) {
                    continue;
                }
                $totalPod += $line['pod_amount'];
                $totalDelivery += $line['delivery_charge'];
                $totalPodCharges += $line['pod_charge'];
                $built[] = [$shipment, $line];
            }

            if ($built === []) {
                throw ValidationException::withMessages([
                    'merchant_id' => ['Nothing to settle after applying delivery-charge and POD rules.'],
                ]);
            }

            $adjustments = (float) ($data['adjustments'] ?? 0);
            $final = $totalPod + $adjustments; // delivery fees billed separately via invoices

            $payload = [
                'merchant_id' => $data['merchant_id'],
                'settlement_number' => 'SET-'.now()->format('YmdHis').'-'.random_int(100, 999),
                'period_from' => $data['period_from'] ?? null,
                'period_to' => $data['period_to'] ?? null,
                'total_pod_collected' => round($totalPod, 2),
                'total_delivery_charges' => round($totalDelivery, 2),
                'total_pod_charges' => round($totalPodCharges, 2),
                'adjustments' => round($adjustments, 2),
                'final_payable_amount' => round($final, 2),
                'status' => 'pending',
            ];

            if (Schema::hasColumn('merchant_settlements', 'cash_path')) {
                $payload['cash_path'] = $cashPath;
            }

            $settlement = MerchantSettlement::create($payload);

            foreach ($built as [$shipment, $line]) {
                $itemPayload = [
                    'merchant_settlement_id' => $settlement->id,
                    'shipment_id' => $shipment->id,
                    'pod_amount' => $line['pod_amount'],
                    'delivery_charge' => $line['delivery_charge'],
                    'pod_charge' => $line['pod_charge'],
                    'net_amount' => $line['net_amount'],
                ];
                MerchantSettlementItem::create($itemPayload);
                $shipment->update(['settlement_status' => 'processing']);
            }

            return $settlement;
        });

        return ApiResponse::success(
            $this->presentSettlement($settlement->load([
                'items',
                'merchant:id,name,code,external_store_id,marketplace_id',
                'merchant.marketplace:id,name,code',
            ])),
            'Settlement generated (POD cash + delivery charges).',
            201,
        );
    }

    public function markPaid(Request $request, MerchantSettlement $settlement)
    {
        $this->authorizeSettlement($request, $settlement);

        $data = $request->validate([
            'payment_method' => ['nullable', 'string'],
            'bank_reference_number' => ['nullable', 'string'],
        ]);

        DB::transaction(function () use ($settlement, $data, $request) {
            $settlement->update([
                'status' => 'settled',
                'payment_method' => $data['payment_method'] ?? null,
                'bank_reference_number' => $data['bank_reference_number'] ?? null,
                'settled_by' => $request->user()->id,
                'settled_at' => now(),
            ]);

            $shipmentIds = $settlement->items()->pluck('shipment_id');
            Shipment::whereIn('id', $shipmentIds)->update(['settlement_status' => 'settled']);

            PodRecord::whereIn('shipment_id', $shipmentIds)
                ->whereIn('status', ['deposited', 'collected'])
                ->where(function ($q) {
                    $q->whereNull('payment_destination')
                        ->orWhere('payment_destination', '!=', 'merchant');
                })
                ->update(['status' => 'settled', 'settled_at' => now()]);
        });

        return ApiResponse::success(
            $this->presentSettlement($settlement->fresh([
                'items',
                'merchant:id,name,code,external_store_id,marketplace_id',
                'merchant.marketplace:id,name,code',
            ])),
            'Settlement marked paid.',
        );
    }

    public function show(Request $request, MerchantSettlement $settlement)
    {
        $this->authorizeSettlement($request, $settlement);

        return ApiResponse::success($this->presentSettlement($settlement->load([
            'items.shipment',
            'merchant:id,name,code,external_store_id,marketplace_id',
            'merchant.marketplace:id,name,code',
        ])));
    }

    public function payHamroPay(Request $request, MerchantSettlement $settlement)
    {
        $this->authorizeSettlement($request, $settlement);

        $session = $this->hamroPaySettlements->createPayoutSession($settlement);

        return ApiResponse::success($session, 'HamroPay checkout session created for POD settlement.');
    }

    public function confirmHamroPay(Request $request, MerchantSettlement $settlement)
    {
        $this->authorizeSettlement($request, $settlement);

        $data = $request->validate([
            'merchant_txn_id' => ['required', 'string'],
        ]);

        $check = $this->hamroPaySettlements->confirmFromProvider($settlement, $data['merchant_txn_id']);
        if (! ($check['paid'] ?? false)) {
            return ApiResponse::error('HamroPay has not confirmed this payment yet.', 422, $check);
        }

        $request->merge([
            'payment_method' => 'hamropay',
            'bank_reference_number' => $data['merchant_txn_id'],
        ]);

        return $this->markPaid($request, $settlement);
    }

    /**
     * Branch users get 404 for a settlement with no shipment of their branch.
     * Merchant users only see their own merchant settlements.
     */
    private function authorizeSettlement(Request $request, MerchantSettlement $settlement): void
    {
        abort_unless(
            FinanceBranchScope::canSeeSettlement($request->user(), $settlement),
            404,
            'Settlement not found.'
        );
    }

    /**
     * When a branch user previews or generates a settlement, only that branch's
     * shipments go into it. HQ keeps every eligible shipment.
     */
    private function onlyBranchShipments($shipments, $user)
    {
        if (! FinanceBranchScope::applies($user) || $shipments->isEmpty()) {
            return $shipments;
        }

        $query = Shipment::query()->whereIn('id', $shipments->pluck('id')->all());
        FinanceBranchScope::scopeShipments($query, $user);
        $allowed = array_flip($query->pluck('id')->map(fn ($id) => (int) $id)->all());

        return $shipments->filter(fn ($shipment) => isset($allowed[(int) $shipment->id]))->values();
    }

    private function applySettlementFilters($query, Request $request): void
    {
        if ($request->filled('merchant_id')) {
            $query->where('merchant_id', (int) $request->input('merchant_id'));
        }

        if ($request->filled('marketplace_id')) {
            $marketplaceId = (int) $request->input('marketplace_id');
            $query->whereHas('merchant', fn ($mq) => $mq->where('marketplace_id', $marketplaceId));
        }

        $merchantSearch = trim((string) $request->input('merchant', $request->input('q', '')));
        if ($merchantSearch !== '') {
            if (ctype_digit($merchantSearch)) {
                $query->where('merchant_id', (int) $merchantSearch);
            } else {
                $query->whereHas('merchant', function ($mq) use ($merchantSearch) {
                    $like = '%'.$merchantSearch.'%';
                    $mq->where('name', 'like', $like)
                        ->orWhere('external_store_id', 'like', $like)
                        ->orWhere('code', 'like', $like);
                });
            }
        }

        if ($request->filled('status')) {
            $query->whereIn('status', array_filter(explode(',', (string) $request->input('status'))));
        }

        if ($request->filled('from')) {
            $query->whereDate('created_at', '>=', $request->input('from'));
        }
        if ($request->filled('to')) {
            $query->whereDate('created_at', '<=', $request->input('to'));
        }

        // Settlement number, merchant name / STORE-id, or a tracking number on the batch.
        $search = trim((string) $request->input('search', ''));
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function ($w) use ($like) {
                $w->where('settlement_number', 'like', $like)
                    ->orWhereHas('merchant', function ($mq) use ($like) {
                        $mq->where('name', 'like', $like)
                            ->orWhere('external_store_id', 'like', $like)
                            ->orWhere('code', 'like', $like);
                    })
                    ->orWhereExists(function ($e) use ($like) {
                        $e->selectRaw('1')
                            ->from('merchant_settlement_items as smi')
                            ->join('shipments as sms', 'sms.id', '=', 'smi.shipment_id')
                            ->whereColumn('smi.merchant_settlement_id', 'merchant_settlements.id')
                            ->where('sms.tracking_number', 'like', $like);
                    });
            });
        }
    }

    private function presentSettlement(MerchantSettlement $settlement): MerchantSettlement
    {
        $merchant = $settlement->merchant;
        $settlement->setAttribute('merchant_name', $this->merchantName($merchant));
        $settlement->setAttribute('external_store_id', $merchant?->external_store_id);
        $settlement->setAttribute('marketplace_id', $merchant?->marketplace_id);
        $settlement->setAttribute('marketplace_name', $merchant?->marketplace?->name);
        $settlement->setAttribute('marketplace_code', $merchant?->marketplace?->code);
        $settlement->setAttribute('delivery_count', $settlement->relationLoaded('items') ? $settlement->items->count() : 0);

        return $settlement;
    }

    private function merchantName(?Merchant $merchant): ?string
    {
        if (! $merchant) {
            return null;
        }

        $name = trim((string) ($merchant->name ?: ''));

        return $name !== '' ? $name : ('Merchant #'.$merchant->id);
    }

    private function merchantBrief(?Merchant $merchant): ?array
    {
        if (! $merchant) {
            return null;
        }

        return [
            'id' => $merchant->id,
            'name' => $this->merchantName($merchant),
            'external_store_id' => $merchant->external_store_id,
            'code' => $merchant->code ?? null,
            'marketplace_id' => $merchant->marketplace_id,
            'marketplace' => $merchant->marketplace
                ? [
                    'id' => $merchant->marketplace->id,
                    'name' => $merchant->marketplace->name,
                    'code' => $merchant->marketplace->code,
                ]
                : null,
        ];
    }

    public function update(Request $request, MerchantSettlement $settlement)
    {
        $data = $request->validate([
            'notes' => ['nullable', 'string', 'max:1000'],
            'payment_reference' => ['nullable', 'string', 'max:150'],
        ]);

        $settlement->update(array_filter($data, fn ($v) => $v !== null));

        return ApiResponse::success($settlement->fresh(['merchant', 'items']), 'Settlement updated.');
    }

    public function deleteImpact(Request $request, MerchantSettlement $settlement)
    {
        $itemsCount = $settlement->items()->count();
        $blocking = [];
        $warnings = [];

        if (in_array((string) $settlement->status, ['paid', 'settled', 'completed'], true)) {
            $blocking[] = "Settlement " . ($settlement->settlement_number ?? "#{$settlement->id}") . " is already {$settlement->status}.";
        }
        if ($itemsCount > 0) {
            $warnings[] = "{$itemsCount} shipment settlement item(s) will be released back to pending cash.";
        }

        return ApiResponse::success([
            'can_delete' => empty($blocking),
            'requires_force' => ! empty($blocking),
            'blocking_reasons' => $blocking,
            'warnings' => $warnings,
            'impact' => ['items_count' => $itemsCount],
        ]);
    }

    public function destroy(Request $request, MerchantSettlement $settlement)
    {
        $user = $request->user();
        $force = $request->boolean('force', false);

        if (in_array((string) $settlement->status, ['paid', 'settled', 'completed'], true) && ! ($force && $user->isSuperAdmin())) {
            return ApiResponse::error("Cannot delete {$settlement->status} settlement without Super Admin force delete.", 422);
        }

        \Illuminate\Support\Facades\DB::transaction(function () use ($settlement): void {
            $settlement->items()->delete();
            $settlement->delete();
        });

        return ApiResponse::success(null, 'Merchant settlement deleted.');
    }
}
