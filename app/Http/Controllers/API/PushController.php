<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\PushDeviceToken;
use App\Models\Store;
use App\Services\NotifyMasterBellIcon;
use App\Services\Push\FcmClient;
use App\Services\Push\PushNotifier;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Push notifications.
 *   POST push/register     { token, platform, app }  - customer app / partner app, after login + on token refresh
 *   POST push/unregister   { token }                 - on logout
 *   POST push/test                                   - send a test push to my own phones
 *   POST push/admin/broadcast { title, message, audience: all|selected, store_ids[] }  - admin panel -> stores
 */
class PushController extends Controller
{
    private function ok(string $message, $data = null)
    {
        return response()->json(['status' => ['success' => true, 'httpStatus' => 200], 'message' => $message, 'data' => $data]);
    }

    private function fail(string $message, int $http = 200)
    {
        return response()->json(['status' => ['success' => false, 'httpStatus' => $http], 'message' => $message], $http);
    }

    /** [owner_type, owner_id, AgencyID] for the caller, or null for admin / staff. */
    private function owner(Request $request): ?array
    {
        [$type, $id, $agency] = NotifyMasterBellIcon::recipientFor($request->user());
        return isset(PushDeviceToken::APP_FOR[$type]) ? [$type, $id, $agency] : null;
    }

    public function register(Request $request)
    {
        $v = Validator::make($request->all(), [
            'token'    => ['required', 'string', 'max:255'],
            'platform' => ['nullable', Rule::in(['android', 'ios'])],
            'app'      => ['nullable', Rule::in(['customer', 'partner'])],
        ]);
        if ($v->fails()) return $this->fail(implode(', ', $v->errors()->all()));

        $owner = $this->owner($request);
        if (!$owner) return $this->fail('Push is only for the GoerOne apps.', 403);
        [$type, $id, $agency] = $owner;

        try {
            // The token belongs to the device: whoever logs in last owns it.
            PushDeviceToken::updateOrCreate(['token' => $request->input('token')], [
                'AgencyID'     => $agency ?: null,
                'owner_type'   => $type,
                'owner_id'     => $id,
                'app'          => PushDeviceToken::APP_FOR[$type],
                'platform'     => $request->input('platform'),
                'last_used_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('[Push] register: ' . $e->getMessage());
            return $this->fail('Could not register this device.', 500);
        }

        return $this->ok('Device registered.');
    }

    public function unregister(Request $request)
    {
        $token = (string) $request->input('token');
        $owner = $this->owner($request);
        if ($token !== '' && $owner) {
            PushDeviceToken::where('token', $token)->where('owner_type', $owner[0])->where('owner_id', $owner[1])->delete();
        }
        return $this->ok('Device removed.');
    }

    /** Sends "Test notification" to the caller's own registered phones. */
    public function test(Request $request)
    {
        $owner = $this->owner($request);
        if (!$owner) return $this->fail('Push is only for the GoerOne apps.', 403);
        if (!app(FcmClient::class)->enabled()) return $this->fail('Push is not configured on the server (FIREBASE_CREDENTIALS).');

        $payment = $request->boolean('payment');   // partner app: preview the payment sound
        $sent = PushNotifier::toOwners($owner[0], [$owner[1]],
            $payment ? 'Payment received' : 'Test notification',
            $payment ? '₹1.00 received from Test Customer (Ref TEST).' : 'Push notifications are working on this phone.',
            ['type' => $payment ? 'payment_received' : 'test'], $payment);

        return $sent > 0
            ? $this->ok("Sent to {$sent} device(s).", ['devices' => $sent])
            : $this->fail('No registered device received it. Open the app once after login and try again.');
    }

    /** Admin panel: message to all approved stores, or to selected ones. Also lands in each store's bell. */
    public function adminBroadcast(Request $request)
    {
        $user = $request->user();
        if ($user instanceof Store || (int) ($user->UserType ?? 0) !== 1) {
            return $this->fail('Only an admin can send this.', 403);
        }

        $v = Validator::make($request->all(), [
            'title'       => ['required', 'string', 'max:80'],
            'message'     => ['required', 'string', 'max:500'],
            'audience'    => ['required', Rule::in(['all', 'selected'])],
            'store_ids'   => ['required_if:audience,selected', 'array', 'max:5000'],
            'store_ids.*' => ['integer'],
        ]);
        if ($v->fails()) return $this->fail(implode(', ', $v->errors()->all()));

        $agency = (int) $user->id;   // admin: AgencyID == own id
        $q = Store::query()->live()->where('stores.AgencyID', $agency);
        if ($request->input('audience') === 'selected') {
            $q->whereIn('stores.id', array_map('intval', (array) $request->input('store_ids')));
        }
        $storeIds = $q->pluck('stores.id')->map(fn ($x) => (int) $x)->all();
        if (!$storeIds) return $this->fail('No approved, active store matches.');

        $title = trim($request->input('title'));
        $message = trim($request->input('message'));
        $bell = app(NotifyMasterBellIcon::class);
        foreach ($storeIds as $sid) {
            // bell row only; the push for all stores goes out below in one batch
            $bell->send('admin_announcement', 'store', $sid, $agency, ['title' => $title, 'message' => $message], null, false);
        }

        $devices = PushDeviceToken::where('owner_type', 'store')->whereIn('owner_id', $storeIds)->count();
        PushNotifier::later(fn () => PushNotifier::toOwners('store', $storeIds, $title, $message, ['type' => 'admin_announcement']));

        return $this->ok("Sent to {$this->plural(count($storeIds), 'store')} ({$this->plural($devices, 'phone')}).",
            ['stores' => count($storeIds), 'devices' => $devices]);
    }

    private function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }
}
