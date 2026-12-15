<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\NotificationMaster;
use App\Models\PushDeviceToken;
use App\Models\Store;
use App\Models\User;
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
 *   POST push/admin/broadcast { target: stores|customers, audience: all|selected, ids[], title, message, image? }  - admin panel only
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
            'sound'    => ['nullable', Rule::in(array_keys(PushDeviceToken::SOUNDS))],   // partner app: payment sound of this phone
        ]);
        if ($v->fails()) return $this->fail(implode(', ', $v->errors()->all()));

        $owner = $this->owner($request);
        if (!$owner) return $this->fail('Push is only for the GoerOne apps.', 403);
        [$type, $id, $agency] = $owner;

        try {
            // The token belongs to the device: whoever logs in last owns it.
            $row = [
                'AgencyID'     => $agency ?: null,
                'owner_type'   => $type,
                'owner_id'     => $id,
                'app'          => PushDeviceToken::APP_FOR[$type],
                'platform'     => $request->input('platform'),
                'last_used_at' => now(),
            ];
            if ($request->filled('sound') && PushDeviceToken::hasSound()) $row['sound'] = $request->input('sound');
            PushDeviceToken::updateOrCreate(['token' => $request->input('token')], $row);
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
            $payment ? ['type' => 'payment_received', 'amount' => '1'] : ['type' => 'test'], $payment);

        return $sent > 0
            ? $this->ok("Sent to {$sent} device(s).", ['devices' => $sent])
            : $this->fail('No registered device received it. Open the app once after login and try again.');
    }

    /**
     * Admin panel -> stores (partner app) or customers (customer app). Stores can never call this.
     * multipart: target stores|customers, audience all|selected, ids[] (store_ids[] still accepted),
     *            title, message, image? (jpg/png/webp, max 1 MB)
     */
    public function adminBroadcast(Request $request)
    {
        $user = $request->user();
        if ($user instanceof Store || (int) ($user->UserType ?? 0) !== 1) {
            return $this->fail('Only an admin can send this.', 403);
        }
        if (!$request->has('ids') && $request->has('store_ids')) {
            $request->merge(['ids' => $request->input('store_ids')]);   // older admin panel build
        }

        $v = Validator::make($request->all(), [
            'target'   => ['nullable', Rule::in(['stores', 'customers'])],
            'title'    => ['required', 'string', 'max:80'],
            'message'  => ['required', 'string', 'max:500'],
            'audience' => ['required', Rule::in(['all', 'selected'])],
            'ids'      => ['required_if:audience,selected', 'array', 'max:5000'],
            'ids.*'    => ['integer'],
            'image'    => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp', 'max:1024'],
        ], [
            'image.max' => 'The image must be 1 MB or smaller.',
            'image.mimes' => 'The image must be JPG, PNG or WEBP.',
            'ids.required_if' => 'Pick at least one recipient.',
        ]);
        if ($v->fails()) return $this->fail(implode(', ', $v->errors()->all()));

        $target = $request->input('target', 'stores');
        $agency = (int) $user->id;   // admin: AgencyID == own id
        $picked = $request->input('audience') === 'selected' ? array_map('intval', (array) $request->input('ids')) : null;

        if ($target === 'stores') {
            $q = Store::query()->live()->where('stores.AgencyID', $agency);
            if ($picked !== null) $q->whereIn('stores.id', $picked);
            $ids = $q->pluck('stores.id');
            $owner = 'store';
        } else {
            // same rule as the admin "Customers" list: GoerOne customers of this agency
            $q = User::query()->where('AgencyID', $agency)->where('GoerOne', 1)
                ->where(fn ($w) => $w->where('UserType', 0)->orWhere('UserType', 2));
            if ($picked !== null) $q->whereIn('id', $picked);
            $ids = $q->pluck('id');
            $owner = 'customer';
        }
        $ids = $ids->map(fn ($x) => (int) $x)->unique()->values()->all();
        if (!$ids) return $this->fail($target === 'stores' ? 'No approved, active store matches.' : 'No customer matches.');

        $image = null;
        if ($request->hasFile('image')) {
            $image = $this->storeImage($request);
            if (!$image) return $this->fail('Could not save the image. Try another one.');
        }

        $title = trim($request->input('title'));
        $message = trim($request->input('message'));
        $data = array_filter(['title' => $title, 'message' => $message, 'image' => $image]);

        // bell rows in bulk (thousands of customers = a few inserts, not thousands)
        $now = now();
        foreach (array_chunk($ids, 500) as $chunk) {
            NotificationMaster::insert(array_map(fn ($id) => [
                'AgencyID' => $agency, 'recipient_type' => $owner, 'recipient_id' => $id,
                'type' => 'admin_announcement', 'title' => $title, 'message' => $message,
                'data' => json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'action_url' => null, 'dedupe_key' => null, 'created_at' => $now, 'updated_at' => $now,
            ], $chunk));
        }

        $devices = 0;
        foreach (array_chunk($ids, 1000) as $chunk) {
            $devices += PushDeviceToken::where('owner_type', $owner)->where('app', PushDeviceToken::APP_FOR[$owner])->whereIn('owner_id', $chunk)->count();
        }
        $push = array_filter(['type' => 'admin_announcement', 'image' => $image]);
        PushNotifier::later(fn () => PushNotifier::toOwners($owner, $ids, $title, $message, $push, image: $image));

        $who = $this->plural(count($ids), $owner === 'store' ? 'store' : 'customer');
        return $this->ok("Sent to {$who} ({$this->plural($devices, 'phone')}).",
            ['target' => $target, 'recipients' => count($ids), 'stores' => $owner === 'store' ? count($ids) : 0, 'devices' => $devices, 'image' => $image]);
    }

    /** public/uploads/notifications/... -> absolute https URL (FCM only shows https images). */
    private function storeImage(Request $request): ?string
    {
        try {
            $f = $request->file('image');
            $dir = 'uploads/notifications';
            $name = date('Ymd_His') . '_' . bin2hex(random_bytes(6)) . '.' . strtolower($f->getClientOriginalExtension() ?: $f->extension());
            $f->move(public_path($dir), $name);
            $base = rtrim((string) config('app.url'), '/');
            if (!str_starts_with($base, 'https://')) $base = $request->getSchemeAndHttpHost();   // APP_URL missing / http
            return $base . '/' . $dir . '/' . $name;
        } catch (\Throwable $e) {
            Log::warning('[Push] notification image upload failed: ' . $e->getMessage());
            return null;
        }
    }

    private function plural(int $n, string $word): string
    {
        return $n . ' ' . $word . ($n === 1 ? '' : 's');
    }
}
