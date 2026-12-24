<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ServiceMaster;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ServiceMasterController extends Controller
{
    private function scope(Request $request): array
    {
        $user = $request->user();
        if ($user instanceof Store) {
            abort_unless($user->is_active && $user->registration_status === Store::STATUS_APPROVED && $user->id, 403);
            return [(int) $user->AgencyID, (int) $user->id];
        }
        abort_unless($user instanceof User && (int) $user->UserType === 1, 403);
        return [(int) $user->id, null];
    }

    private function stores(Request $request, int $agency, ?int $store): array
    {
        if ($store) {
            $request->validate(['store_ids' => 'prohibited']);
            return [$store];
        }
        $data = $request->validate([
            'store_ids' => ['required','array','max:200', Rule::exists('stores', 'id')->where('AgencyID', $agency)],
            'store_ids.*' => 'required|integer|min:1|distinct',
        ]);
        return array_map('intval', $data['store_ids']);
    }

    private function mappings(int $agency)
    {
        return DB::table('store_service_mapping')->where('AgencyID', $agency);
    }

    private function present(ServiceMaster $item, ?int $store, $ids)
    {
        $item->can_edit = !$store || (int) $item->created_by_store === $store;
        $fields = ['id','service_name','service_code','item_type','status','can_edit'];
        if (!$store) {
            $item->store_ids = $ids;
            $fields = array_merge($fields, ['store_ids','created_by_store']);
        }
        return $item->setVisible($fields);
    }

    public function index(Request $request)
    {
        [$agency, $store] = $this->scope($request);
        $query = $store ? ServiceMaster::assigned($agency, [$store]) : ServiceMaster::where('AgencyID', $agency);
        $links = $store ? collect() : $this->mappings($agency)->get()->groupBy('service_id');
        $items = $query->orderBy('service_name')->get()->map(fn ($row) =>
            $this->present($row, $store, $links->get($row->id)?->pluck('store_id') ?? []));
        if (!$request->boolean('include_stores')) {
            return $items;
        }
        return ['items' => $items, 'stores' => $store ? [] : Store::where('AgencyID', $agency)
            ->orderBy('store_name')->get(['id','store_name'])->map->only(['id','store_name'])];
    }

    public function active(Request $request)
    {
        [$agency, $store] = $this->scope($request);
        $ids = $this->stores($request, $agency, $store);
        $billing = $store && $request->boolean('billing');
        $query = $billing ? ServiceMaster::billOptions($request->user())
            : ServiceMaster::assigned($agency, $ids)->where('status', true);
        $items = $query->orderBy('service_name')->get(['id','service_name','item_type','status']);
        if ($billing && config('category.enabled') && $request->user()->vendortype != 1) {
            $eligible = \App\Services\CategoryCashback::available($request->user())->pluck('s.id')->flip();
            foreach ($items as $item) {
                $item->category_cashback = $eligible->has($item->id);
            }
        }
        return $items;
    }

    private function editable(int $agency, ?int $store, int $id): ServiceMaster
    {
        $query = $store ? ServiceMaster::assigned($agency, [$store])->where('created_by_store', $store)
            : ServiceMaster::where('AgencyID', $agency);
        return $query->lockForUpdate()->findOrFail($id);
    }

    private function inUse(int $agency, int $id): bool
    {
        return DB::table('vouchers')->where('AgencyID', $agency)->where('service_id', $id)->exists()
            || DB::table('reward')->where('AgencyID', $agency)->where('category_service_id', $id)->exists();
    }

    private function auditStaff(Request $request, ServiceMaster $item): void
    {
        if ($staff = $request->attributes->get('store_staff')) {
            \App\Models\StoreStaffActivityLog::record($staff, 'catalog_updated', 'Updated store catalog',
                $item->only(['id', 'service_name', 'item_type', 'status']), $request);
        }
    }

    public function save(Request $request)
    {
        [$agency, $store] = $this->scope($request);
        $request->validate(['id' => 'nullable|integer|min:1', 'item_type' => 'required|in:product,service']);
        $ids = $this->stores($request, $agency, $store);
        return DB::transaction(function () use ($agency, $store, $ids, $request) {
            $actor = $store ?? $agency;
            $item = $request->id ? $this->editable($agency, $store, $request->id)
                : new ServiceMaster(['AgencyID' => $agency, 'created_by' => $actor]);
            if (!$item->exists) {
                $item->created_by_store = $store;
                $item->status = true;
            }
            abort_if($item->created_by_store && $ids !== [(int) $item->created_by_store], 422, 'Store items are private.');
            $request->validate(['service_name' => ['required','string','max:100',
                Rule::unique('service_masters')->where('AgencyID', $agency)
                    ->where('created_by_store', $item->created_by_store)->where('item_type', $request->item_type)->ignore($item->id)]]);
            $old = $this->mappings($agency)->where('service_id', $item->id)->pluck('store_id')->all();
            $changed = $item->service_name !== $request->service_name || $item->item_type !== $request->item_type;
            abort_if($item->exists && ($changed || array_diff($old, $ids)) && $this->inUse($agency, $item->id),
                422, 'Linked vouchers or rewards require the original item and stores. You can add stores.');
            Store::where('AgencyID', $agency)->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get(['id']);
            $duplicate = ServiceMaster::where('AgencyID', $agency)->where('item_type', $request->item_type)
                ->where('service_name', $request->service_name)->where('id', '!=', $item->id ?? 0)
                ->whereIn('id', $this->mappings($agency)->whereIn('store_id', $ids)->select('service_id'))->exists();
            abort_if($duplicate, 422, 'That item already exists at a selected store.');
            if (!$item->exists) {
                $item->service_code = ServiceMaster::generateCode($agency, $request->service_name);
            }
            $item->item_type = $request->item_type;
            $item->service_name = $request->service_name;
            $item->updated_by = $actor;
            $item->save();
            $this->mappings($agency)->where('service_id', $item->id)->whereNotIn('store_id', $ids)->delete();
            foreach (array_diff($ids, $old) as $id) {
                $this->mappings($agency)->insert(['AgencyID' => $agency, 'service_id' => $item->id, 'store_id' => $id]);
            }
            $this->auditStaff($request, $item);
            return $this->present($item, $store, $ids);
        });
    }

    public function status(Request $request)
    {
        [$agency, $store] = $this->scope($request);
        $request->validate(['id' => 'required|integer|min:1', 'status' => 'required|boolean']);
        return DB::transaction(function () use ($agency, $store, $request) {
            $item = $this->editable($agency, $store, $request->id);
            if (!$request->boolean('status')) {
                // Enabled future offers also need their item when they start.
                $today = today()->toDateString();
                $voucher = DB::table('vouchers')->where('AgencyID', $agency)->where('service_id', $item->id)
                    ->where('is_active', 1)
                    ->where(fn ($q) => $q->whereNull('valid_to')->orWhereDate('valid_to', '>=', $today))->exists();
                $reward = DB::table('reward')->where('AgencyID', $agency)->where('category_service_id', $item->id)
                    ->where('is_active', 1)
                    ->where(fn ($q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $today))->exists();

                if ($voucher || $reward) {
                    $type = $item->item_type === 'product' ? 'product' : 'service';
                    $message = $voucher && $reward ? 'A voucher and a reward are'
                        : ($voucher ? 'A voucher is' : 'A reward is');
                    return response()->json(['message' => "$message active for this $type."], 422);
                }
            }
            $item->update(['status' => $request->boolean('status'), 'updated_by' => $store ?? $agency]);
            $this->auditStaff($request, $item);
            return $this->present($item, $store, $this->mappings($agency)->where('service_id', $item->id)->pluck('store_id'));
        });
    }
}
