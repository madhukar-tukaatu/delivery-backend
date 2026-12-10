<?php
namespace Modules\Shipment\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Shipment\Jobs\SendShipmentCallback;
use Modules\Shipment\Models\{Shipment, ShipmentReturn, ReturnRun};

/** Separate reverse custody ledger: never rewrites a delivered shipment or its POD. */
class ReverseReturnService
{
    public function book(Shipment $shipment, array $data, string $kind = 'customer_return'): ShipmentReturn
    {
        return DB::transaction(function () use ($shipment, $data, $kind) {
            $shipment = Shipment::whereKey($shipment->id)->lockForUpdate()->firstOrFail();
            $existing = ShipmentReturn::where('merchant_id', $shipment->merchant_id)->where('store_return_id', $data['store_return_id'])->first();
            if ($existing) {
                $this->require((int) $existing->shipment_id === (int) $shipment->id, 'Return reference is already used for another shipment.');
                return $existing;
            }
            $this->require($kind !== 'customer_return' || $shipment->status === 'delivered', 'Customer return requires a delivered shipment.');
            $at = (int) ($kind === 'customer_return' ? $shipment->destination_branch_id : ($shipment->current_branch_id ?: $shipment->destination_branch_id));
            $origin = (int) $shipment->origin_branch_id;
            $this->require($at > 0 && $origin > 0, 'Both operational branches are required.');
            $path = $this->reversePath($shipment, $at, $origin);
            $fee = round((float) ($data['reverse_shipping_fee'] ?? 0), 2);
            $return = ShipmentReturn::create([
                'shipment_id'=>$shipment->id, 'merchant_id'=>$shipment->merchant_id,
                'store_return_id'=>$data['store_return_id'], 'tracking_number'=>'RET-'.Str::upper((string) Str::uuid()),
                'kind'=>$kind, 'status'=>$kind === 'customer_return' ? 'requested' : 'awaiting_branch',
                'reason'=>$data['reason'], 'items'=>$data['items'], 'evidence'=>$data['evidence'] ?? null,
                'route_branch_ids'=>$path, 'current_branch_id'=>$at,
                'reverse_shipping_fee'=>$fee, 'store_charge'=>round($fee / 2, 2), 'express_charge'=>$fee - round($fee / 2, 2), 'customer_charge'=>0,
            ]);
            $this->emit($return, 'return.requested');
            return $return->fresh();
        });
    }

    private function reversePath(Shipment $shipment, int $at, int $origin): array
    {
        if ($at === $origin) { return [$origin]; }
        // Actual received transfers survive later edits to the route catalogue.
        if (Schema::hasTable('dispatch_manifest_items')) {
            $legs = \Modules\Dispatch\Models\DispatchManifestItem::with('manifest')
                ->where('shipment_id', $shipment->id)->whereNotNull('received_at')->orderBy('received_at')->orderBy('id')->get();
            $visited = [$origin];
            foreach ($legs as $leg) {
                if ((int) $leg->manifest?->from_branch_id !== end($visited)) { continue; }
                $visited[] = (int) $leg->manifest->to_branch_id;
            }
            if (end($visited) === $at) { return array_reverse($visited); }
        }
        $progress = app(TransferRouteProgressService::class)->resolveForShipment($shipment, $origin);
        $path = array_map('intval', $progress['path_branch_ids'] ?? []);
        $index = array_search($at, $path, true);
        $this->require($index !== false && ($path[0] ?? null) === $origin, 'Original transfer route is unavailable; configure it before booking the return.');
        return array_reverse(array_slice($path, 0, $index + 1));
    }

    public function createRun(array $ids, int $riderId, ?int $branch): ReturnRun
    {
        return DB::transaction(function () use ($ids, $riderId, $branch) {
            $returns = ShipmentReturn::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
            $this->require($returns->count() === count($ids), 'Return request missing.');
            $branch ??= (int) $returns->first()->current_branch_id;
            $this->rider($riderId, $branch);
            foreach ($returns as $return) {
                $this->require((int) $return->current_branch_id === $branch && ($return->status === 'requested' || ($return->status === 'at_branch' && $return->route_index === count($return->route_branch_ids) - 1)) && ! $return->return_run_id, 'All returns must be unassigned and ready at this branch.');
            }
            $run = ReturnRun::create(['run_number'=>'RR-'.Str::upper(Str::random(12)), 'branch_id'=>$branch, 'rider_user_id'=>$riderId, 'status'=>ReturnRun::STATUS_ASSIGNED]);
            foreach ($returns as $return) {
                $pickup = $return->status === 'requested';
                $return->update(['return_run_id'=>$run->id, 'rider_id'=>$riderId, 'status'=>$pickup ? 'assigned' : 'store_assigned']);
                $this->emit($return, $pickup ? 'return.pickup.assign_rider' : 'return.store.assign_rider');
            }
            return $run->fresh(['shipmentReturns.shipment']);
        });
    }

    public function transition(ShipmentReturn $return, string $action, ?User $actor = null, array $data = [], bool $merchant = false): ShipmentReturn
    {
        return DB::transaction(function () use ($return, $action, $actor, $data, $merchant) {
            $r = ShipmentReturn::whereKey($return->id)->lockForUpdate()->firstOrFail();
            $riderActions = ['accept', 'start', 'arrive', 'collect', 'on-way-to-branch', 'handover-store'];
            if (in_array($action, $riderActions, true)) {
                abort_unless($actor && (int) $r->rider_id === (int) $actor->id, 403, 'Only the assigned rider may perform this action.');
            } elseif (in_array($action, ['customer-confirm', 'store-confirm'], true)) {
                abort_unless($merchant, 403);
            } else {
                abort_unless($actor && ! $merchant, 403);
                $targetBranch = $action === 'receive-transfer' ? $r->next_branch_id : $r->current_branch_id;
                abort_unless($actor->isSuperAdmin() || ((int) $actor->branch_id === (int) $targetBranch && $targetBranch), 403, 'Wrong branch.');
            }
            $changes = []; $event = '';
            $steps = [
                'accept'=>['assigned','accepted','return.pickup.accept_rider'],
                'start'=>['accepted','started','return.pickup.started'],
                'arrive'=>['started','arrived','return.pickup.arrived'],
                'collect'=>['arrived','collected','return.pickup.collected'],
                'on-way-to-branch'=>['collected','pickup_to_branch','return.pickup.on_way_to_branch'],
                'handover-store'=>['store_assigned','awaiting_store_confirm','return.store_handover'],
            ];
            if (isset($steps[$action])) {
                [$before, $after, $event] = $steps[$action];
                if ($r->status === $after) { return $r; }
                $this->require($r->status === $before, "Cannot {$action} from {$r->status}.");
                if ($action === 'on-way-to-branch') { $this->require((bool) $r->customer_confirmed_at, 'Customer confirmation is required.'); }
                $changes['status'] = $after;
                if ($action === 'collect') { $changes['collected_at'] = now(); }
            } elseif ($action === 'customer-confirm') {
                if ($r->customer_confirmed_at) { return $r; }
                $this->require($r->kind === 'customer_return' && in_array($r->status, ['arrived','collected'], true), 'Rider must arrive before customer confirmation.');
                $changes['customer_confirmed_at'] = now(); $event = 'return.customer_confirm';
            } elseif ($action === 'receive') {
                if ($r->status === 'at_branch') { return $r; }
                $this->require(in_array($r->status, ['pickup_to_branch','awaiting_branch'], true), 'Return has not reached the branch.');
                if ($r->kind === 'customer_return') { $this->require($r->collected_at && $r->customer_confirmed_at, 'Both collection confirmations are required.'); }
                $changes['status'] = 'at_branch'; $event = 'return.branch_received';
            } elseif ($action === 'dispatch') {
                $this->require($r->status === 'at_branch', 'Receive at branch before dispatch.');
                $next = $r->route_branch_ids[$r->route_index + 1] ?? null;
                $this->require((bool) $next, 'Already at origin; assign a store handover rider.');
                $changes = ['status'=>'in_transit','next_branch_id'=>$next]; $event = 'return.transfer.dispatched';
            } elseif ($action === 'receive-transfer') {
                $this->require($r->status === 'in_transit' && $r->next_branch_id, 'No dispatched return transfer.');
                $changes = ['status'=>'at_branch','current_branch_id'=>$r->next_branch_id,'next_branch_id'=>null,'route_index'=>$r->route_index + 1];
                $event = 'return.transfer.received';
            } elseif ($action === 'assign-store-rider') {
                $this->require($r->status === 'at_branch' && $r->route_index === count($r->route_branch_ids) - 1, 'Return must reach the origin branch first.');
                $this->rider((int) ($data['rider_id'] ?? 0), (int) $r->current_branch_id);
                $changes = ['status'=>'store_assigned', 'rider_id'=>(int) $data['rider_id']]; $event = 'return.store.assign_rider';
            } elseif ($action === 'store-confirm') {
                if ($r->status === 'returned_to_store') { return $r; }
                $this->require($r->status === 'awaiting_store_confirm', 'Rider must hand over at the store first.');
                $changes = ['status'=>'returned_to_store', 'returned_at'=>now()]; $event = 'return.returned_to_store';
                if ($r->kind !== 'customer_return') {
                    $shipment = $r->shipment;
                    $shipment->update(['current_branch_id'=>$shipment->origin_branch_id, 'status'=>'returned_to_origin']);
                    app(ShipmentReturnService::class)->markReturnedToMerchant($shipment, storeConfirmed: true);
                }
            } else { throw ValidationException::withMessages(['action'=>['Unknown return action.']]); }
            $r->update($changes);
            if ($r->kind === 'return_to_origin' && $r->status === 'at_branch' && $r->route_index === count($r->route_branch_ids) - 1) {
                app(ShipmentReturnService::class)->markReturnedToOrigin($r->shipment, $actor);
            }
            $this->emit($r, $event);
            return $r->fresh();
        });
    }

    private function rider(int $id, int $branch): void
    {
        $user = User::find($id);
        $this->require($user && (int) $user->branch_id === $branch && (in_array($user->role, ['rider','pickup_rider','delivery_rider'], true) || $user->hasRole('rider')) && $user->is_active, 'Choose an active rider from the current branch.');
    }

    private function emit(ShipmentReturn $return, string $event): void
    {
        if ($return->return_run_id) {
            $open = ShipmentReturn::where('return_run_id', $return->return_run_id)->where('status', '!=', 'returned_to_store')->exists();
            ReturnRun::whereKey($return->return_run_id)->update(['status'=>$open ? 'in_progress' : 'completed']);
        }
        $return->increment('event_version');
        $payload = [
            'event_id'=>'return_'.$return->id.'_'.$return->event_version,
            'event'=>$event, 'occurred_at'=>now()->toIso8601String(), 'merchant_id'=>$return->merchant_id,
            'shipment'=>['id'=>$return->shipment_id,'tracking_number'=>$return->kind === 'customer_return' ? $return->tracking_number : $return->shipment->tracking_number,
                'origin_branch_id'=>(int) $return->shipment->origin_branch_id, 'destination_branch_id'=>(int) $return->shipment->destination_branch_id,
                'current_branch_id'=>(int) $return->current_branch_id],
            'data'=>['return_id'=>$return->id,'kind'=>$return->kind,'store_return_id'=>$return->store_return_id,'status'=>$return->status,'version'=>$return->event_version,
                'collected_at'=>$return->collected_at?->toIso8601String(), 'customer_confirmed_at'=>$return->customer_confirmed_at?->toIso8601String(),
                'current_branch_id'=>$return->current_branch_id,'next_branch_id'=>$return->next_branch_id],
        ];
        $return->events()->create(['event'=>$event,'payload'=>$payload]);
        SendShipmentCallback::dispatch((int) $return->merchant_id, $payload)->afterCommit()->onQueue('webhooks');
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) { throw ValidationException::withMessages(['return'=>[$message]]); }
    }
}
