<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ServiceMaster;
use App\Models\Store;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ServiceMasterController extends Controller
{
    private function admin(Request $request): int
    {
        $user = $request->user();
        abort_unless($user instanceof User && (int) $user->UserType === 1, 403);

        return $user->id;
    }

    public function index(Request $request)
    {
        return ServiceMaster::where('AgencyID', $this->admin($request))->orderBy('service_name')->get();
    }

    public function active(Request $request)
    {
        $user = $request->user();
        $agency = $user instanceof Store ? $user->AgencyID : $this->admin($request);
        $query = $user instanceof Store && $request->boolean('billing')
            ? ServiceMaster::billOptions($user)
            : ServiceMaster::where('AgencyID', $agency)->where('status', true);

        return $query->orderBy('service_name')->get(['id', 'service_name', 'status']);
    }

    public function save(Request $request)
    {
        $agency = $this->admin($request);
        $request->validate(['id' => 'nullable|integer']);
        $item = $request->id
            ? ServiceMaster::where('AgencyID', $agency)->findOrFail($request->id)
            : new ServiceMaster(['AgencyID' => $agency, 'created_by' => $agency]);
        $data = $request->validate([
            'service_name' => [
                'required', 'string', 'max:100',
                Rule::unique('service_masters')->where('AgencyID', $agency)->ignore($item->id),
            ],
        ]);
        if (! $item->exists) {
            $item->service_code = ServiceMaster::generateCode($agency, $data['service_name']);
        }
        $item->fill($data + ['updated_by' => $agency])->save();

        return $item->refresh();
    }

    public function status(Request $request)
    {
        $agency = $this->admin($request);
        $request->validate(['id' => 'required|integer', 'status' => 'required|boolean']);
        $item = ServiceMaster::where('AgencyID', $agency)->findOrFail($request->id);
        $item->update(['status' => $request->boolean('status'), 'updated_by' => $agency]);

        return $item;
    }
}
