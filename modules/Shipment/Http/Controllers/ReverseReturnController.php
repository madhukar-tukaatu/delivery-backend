<?php
namespace Modules\Shipment\Http\Controllers;
use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Modules\Shipment\Models\{Shipment, ShipmentReturn, ReturnRun};
use Modules\Shipment\Services\ReverseReturnService;

class ReverseReturnController extends Controller
{
    public function __construct(private ReverseReturnService $returns) {}

    public function book(Request $request, string $trackingNumber) {
        $data = $request->validate([
            'store_return_id'=>'required|string|max:100', 'reason'=>'required|string|max:1000',
            'items'=>'required|array|min:1', 'items.*.order_item_id'=>'required|integer|distinct',
            'items.*.quantity'=>'required|integer|min:1', 'items.*.type'=>'required|in:refund,exchange,replacement,store_credit',
            'evidence'=>'nullable|array|max:10', 'evidence.*'=>'string|max:2048', 'reverse_shipping_fee'=>'required|numeric|min:0',
        ]);
        $shipment = Shipment::where('merchant_id', $request->attributes->get('merchant_id'))->where('tracking_number', $trackingNumber)->firstOrFail();
        return ApiResponse::success($this->returns->book($shipment, $data));
    }
    public function shipmentReturns(Request $request, string $trackingNumber) {
        $shipment = Shipment::where('merchant_id', $request->attributes->get('merchant_id'))->where('tracking_number', $trackingNumber)->firstOrFail();
        return ApiResponse::success(ShipmentReturn::where('shipment_id', $shipment->id)->latest('id')->get());
    }
    public function merchantShow(Request $request, int $id) {
        return ApiResponse::success($this->merchantReturn($request, $id)->load('events', 'shipment'));
    }
    public function merchantAction(Request $request, int $id, string $action) {
        abort_unless(in_array($action, ['customer-confirm','store-confirm'], true), 404);
        return ApiResponse::success($this->returns->transition($this->merchantReturn($request, $id), $action, merchant: true));
    }
    private function merchantReturn(Request $request, int $id): ShipmentReturn {
        return ShipmentReturn::where('merchant_id', $request->attributes->get('merchant_id'))->findOrFail($id);
    }
    private function scope(Request $request, $query) {
        $user = $request->user();
        abort_unless($user && ! $user->merchant_id && ($user->isSuperAdmin() || $user->branch_id), 403);
        if (! $user->isSuperAdmin()) {
            $query->where(fn ($q) => $q->where('current_branch_id', $user->branch_id)->orWhere('next_branch_id', $user->branch_id));
        } elseif ($request->filled('branch_id')) {
            $query->where(fn ($q) => $q->where('current_branch_id', $request->integer('branch_id'))->orWhere('next_branch_id', $request->integer('branch_id')));
        }
        return $query;
    }
    public function index(Request $request) {
        $q = $this->scope($request, ShipmentReturn::with('shipment'));
        if ($request->filled('status')) { $q->where('status', $request->input('status')); }
        return ApiResponse::success($q->latest('id')->paginate(max(1, min(100, $request->integer('per_page',20)))));
    }
    public function runs(Request $request) {
        $returns = $this->scope($request, ShipmentReturn::query());
        $runs = ReturnRun::with('shipmentReturns.shipment')->whereHas('shipmentReturns', fn ($q) => $this->scope($request, $q))->latest('id');
        return ApiResponse::success(['runs'=>$runs->paginate(max(1,min(100,$request->integer('per_page',20)))), 'stats'=>[
            'ready'=>(clone $returns)->where('status','requested')->count(),
            'by_status'=>(clone $returns)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total','status'),
            'today_returned'=>(clone $returns)->whereDate('returned_at',today())->count(),
        ]]);
    }
    public function createRun(Request $request) {
        $data = $request->validate(['return_ids'=>'required|array|min:1|max:100', 'return_ids.*'=>'required|integer|distinct', 'rider_id'=>'required|integer']);
        $this->scope($request, ShipmentReturn::query());
        $branch = $request->user()->isSuperAdmin() ? ($request->integer('branch_id') ?: null) : (int) $request->user()->branch_id;
        return ApiResponse::success($this->returns->createRun($data['return_ids'], $data['rider_id'], $branch));
    }
    public function showRun(Request $request, int $id) {
        $run = ReturnRun::whereHas('shipmentReturns', fn ($q) => $this->scope($request, $q))->with('shipmentReturns.events', 'shipmentReturns.shipment')->findOrFail($id);
        return ApiResponse::success($run);
    }
    public function staffIndex(Request $request) {
        return ApiResponse::success(ShipmentReturn::with('shipment')->where('rider_id',$request->user()->id)->where('status','!=','returned_to_store')->get());
    }
    public function staffAction(Request $request, int $id, string $action) {
        abort_unless(in_array($action,['accept','start','arrive','collect','on-way-to-branch','handover-store'],true),404);
        return ApiResponse::success($this->returns->transition(ShipmentReturn::findOrFail($id),$action,$request->user()));
    }
    public function branchAction(Request $request, int $id, string $action) {
        abort_unless(in_array($action,['receive','dispatch','receive-transfer','assign-store-rider'],true),404);
        $data = $request->validate(['rider_id'=>($action === 'assign-store-rider' ? 'required' : 'nullable').'|integer']);
        $return = $this->scope($request, ShipmentReturn::query())->findOrFail($id);
        return ApiResponse::success($this->returns->transition($return,$action,$request->user(),$data));
    }
}
