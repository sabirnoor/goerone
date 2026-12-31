<?php

namespace App\Services\Utility;

use App\Models\User;
use App\Services\NotifyMasterBellIcon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpException;

final class UtilityOrders
{
    public function __construct(public ScrizaPay $provider) {}

    public static function services(): array
    {
        return UtilityEnvironment::live() ? ['mobile_prepaid'] : ['mobile_prepaid', 'dth', 'mobile_postpaid', 'electricity'];
    }

    public function scope(User $u)
    {
        return DB::table('utility_transactions')->where(['AgencyID' => $u->AgencyID, 'customer_id' => $u->id])->whereIn('service', self::services());
    }

    public function program(User $u): int
    {
        $id = DB::table('user_card as uc')->join('loyalty_card as c', 'uc.card_id', '=', 'c.card_id')
            ->where(['uc.AgencyID' => $u->AgencyID, 'c.AgencyID' => $u->AgencyID, 'uc.user_id' => $u->id, 'uc.status' => 'active'])
            ->where('uc.activation_date', '<=', now())->whereDate('uc.deactivation_date', '>=', today())
            ->orderByDesc('uc.activation_date')->orderByDesc('c.program_id')->lockForUpdate()->value('c.program_id');
        abort_unless($id, 403, 'Active membership required.');

        return (int) $id;
    }

    public function submit(User $u, string $ref, int $index, int $wallet = 0, int $reward = 0): array
    {
        $gateway = app(UtilityGateway::class);
        [$order, $settings] = DB::transaction(function () use ($u, $ref, $index, $wallet, $reward, $gateway) {
            if ($reward) {
                DB::table('users')->where('id', $u->AgencyID)->lockForUpdate()->firstOrFail();
            }
            DB::table('users')->where(['id' => $u->id, 'AgencyID' => $u->AgencyID])->lockForUpdate()->firstOrFail();
            $program = $this->program($u);
            abort_if($this->scope($u)->where('client_id', $ref)->exists(), 409, 'Checkout already started.');
            $quote = cache()->get(UtilityEnvironment::quoteKey($ref));
            abort_unless($quote && $quote['owner'] === [$u->AgencyID, $u->id, $program] && isset($quote['plans'][$index]), 409, 'Choose a fresh plan.');
            $service = $quote['service'] ?? 'mobile_prepaid';
            abort_unless(in_array($service, self::services(), true), 422);
            $rule = UtilityCashback::forMember($u, $program, $service);
            abort_unless(($rule['id'] ?? null) === ($quote['cashback']['id'] ?? null), 409, 'Cashback changed. Refresh plans.');
            $estimate = UtilityCashback::estimate(UtilityCashback::preview($u->AgencyID, $u->id, $program, $rule), $quote['plans'][$index]['amount']);
            abort_if(isset($quote['plans'][$index]['cashback_paise']) && $estimate !== $quote['plans'][$index]['cashback_paise'], 409, 'Refresh your cashback estimate.');
            $amount = $quote['plans'][$index]['amount'];
            $online = $amount - $wallet - $reward;
            abort_if(min($wallet, $reward, $online) < 0 || ($online > 0 && $online < 100), 422, 'Invalid payment split.');
            $settings = $online ? $gateway->settings($u->AgencyID) : null;
            $row = [
                'AgencyID' => $u->AgencyID, 'customer_id' => $u->id, 'program_id' => $program, 'service' => $service,
                'client_id' => $ref, 'subscriber' => $quote['subscriber'], 'operator' => $quote['operator'], 'provider_id' => $quote['provider_id'],
                'gateway_txnid' => $online ? 'MR'.strtoupper(Str::random(20)) : null, 'gateway' => $settings?->ActivePG,
                'wallet_paise' => $wallet, 'reward_paise' => $reward, 'funded_at' => $online ? null : now(),
                'amount_paise' => $amount, 'status' => $online ? 'awaiting_payment' : 'pending',
                'benefit' => $rule ? json_encode($rule, JSON_THROW_ON_ERROR) : null, 'created_at' => now(), 'updated_at' => now()];
            if (in_array($service, ['mobile_postpaid', 'electricity'], true)) {
                abort_unless(config('utility.uat_bbps') === true && isset($quote['bill_key'], $quote['bill_details'], $quote['bill_expires_at']) && now()->lt($quote['bill_expires_at']), 409);
                abort_if(DB::table('utility_transactions')->where('bill_key', $quote['bill_key'])->exists(), 409, 'Bill already submitted.');
                $row += ['bill_key' => $quote['bill_key'], 'bill_details' => $quote['bill_details'], 'bill_expires_at' => $quote['bill_expires_at']];
            }
            abort_unless(UtilityFunding::canFund((object) $row), 409, 'Refresh payment balances.');
            if (!$online) {
                $row += UtilityFunding::debit((object) $row);
            }
            $row['id'] = DB::table('utility_transactions')->insertGetId($row);

            return [(object) $row, $settings];
        });

        RechargeLog::event($order, 'checkout');
        if (!$settings) {
            $this->send($order);

            return ['gateway' => null, 'reference' => $ref, 'status' => $this->scope($u)->where('id', $order->id)->value('status')];
        }

        return $gateway->open($order, $u, $settings);
    }

    public function verifyPayment(object $o): void
    {
        if ($o->status !== 'awaiting_payment' || !in_array($o->service, self::services(), true) || ! UtilityEnvironment::allows($o->AgencyID)) {
            return;
        }
        try {
            $payment = app(UtilityGateway::class)->verified($o);
        } catch (HttpException $e) {
            if ($e->getStatusCode() !== 503) {
                throw $e;
            }
            // A missing gateway configuration must not halt other agencies' checks.
            $payment = null;
        }
        $query = DB::table('utility_transactions')->where(['id' => $o->id, 'AgencyID' => $o->AgencyID, 'customer_id' => $o->customer_id, 'status' => 'awaiting_payment']);
        if (! $payment) {
            RechargeLog::event($o, 'gateway.unconfirmed');
            $query->update(['updated_at' => now()]);

            return;
        }
        $send = DB::transaction(function () use ($query, $o, $payment) {
            if ($o->reward_paise) {
                DB::table('users')->where('id', $o->AgencyID)->lockForUpdate()->firstOrFail();
            }
            $user = User::query()->withoutEagerLoads()->where(['id' => $o->customer_id, 'AgencyID' => $o->AgencyID])->lockForUpdate()->first();
            $current = $query->lockForUpdate()->first();
            if (!$current || $current->funded_at || $current->wallet_topup_id || $current->payment_transaction_id
                || $current->gateway_txnid !== $o->gateway_txnid || $current->gateway !== $o->gateway
                || UtilityFunding::online($current) !== UtilityFunding::online($o)) {
                return false;
            }
            $eligible = false;
            $canCredit = $user && in_array((string) $user->UserType, ['0', '2'], true)
                && $current->customer_id != $current->AgencyID && UtilityEnvironment::allows($o->AgencyID);
            if ($canCredit) {
                try {
                    $eligible = $this->program($user) === (int) $o->program_id
                        && (empty($current->bill_key) || (config('utility.uat_bbps') === true && now()->lt($current->bill_expires_at)));
                } catch (HttpException $e) {
                    if ($e->getStatusCode() !== 403) {
                        throw $e;
                    }
                }
            }
            $link = $o->gateway.':'.$payment;
            if (DB::table('utility_transactions')->where('gateway_payment_id', $link)->exists() ||
            DB::table('payment_transactions')->where('txnid', $o->gateway_txnid)->exists()) {
                $query->update(['status' => 'review', 'updated_at' => now()]);

                return false;
            }
            $id = DB::table('payment_transactions')->insertGetId([
                'agency_id' => $o->AgencyID, 'customer_id' => $o->customer_id, 'txnid' => $o->gateway_txnid,
                'easepayid' => $payment, 'amount' => UtilityFunding::decimal(UtilityFunding::online($current)), 'status' => 'success',
                'productinfo' => UtilityGateway::PRODUCT, 'payment_source' => (int) $o->gateway === 2 ? 'Cashfree' : 'Easebuzz',
                'udf1' => $o->client_id, 'udf2' => 6, 'udf3' => 'GoerOne', 'udf6' => 'INR',
                'firstname' => $user?->fname ?? '', 'email' => $user?->email ?? '', 'phone' => $user?->mobile ?? '',
                'addedon' => now(), 'created_at' => now(), 'updated_at' => now()]);
            // Validate the selected wallet share before the online credit changes the balance.
            $eligible = $eligible && UtilityFunding::canFund($current);
            $entries = $canCredit ? ['wallet_topup_id' => UtilityFunding::topUp($current)] : [];
            if ($eligible) {
                $entries += UtilityFunding::debit($current);
            }
            $query->update($entries + ['payment_transaction_id' => $id, 'gateway_payment_id' => $link,
                'funded_at' => $eligible ? now() : null, 'status' => $eligible ? 'pending' : 'review', 'updated_at' => now()]);
            DB::afterCommit(fn () => RechargeLog::event($current, 'gateway.ledger', $entries));

            return $eligible;
        });
        RechargeLog::event($o, 'gateway.verified', ['submit' => $send]);
        if ($send) {
            $this->send($o);
        }
    }

    private function send(object $o): void
    {
        RechargeLog::event($o, 'funded');
        try {
            $number = Crypt::decryptString($o->subscriber);
            $response = $this->provider->submit($o, $number);
        } catch (HttpException) { // Poll by client ID. Never resubmit a potentially accepted recharge.
            return;
        }
        $pending = DB::table('utility_transactions')->where([
            'id' => $o->id, 'AgencyID' => $o->AgencyID, 'customer_id' => $o->customer_id,
            'client_id' => $o->client_id, 'status' => 'pending',
        ]);
        $fields = $this->provider->submissionResult($o, $number, $response);
        // BBPS finality requires a separate matched status query.
        if (!empty($o->bill_key) && $fields) {
            $fields['status'] = 'pending';
        }
        if (!$fields) {
            RechargeLog::event($o, 'scriza.unconfirmed');
        } elseif ($fields['status'] === 'pending') {
            $pending->whereNull('payid')->update(['payid' => $fields['payid']]);
        } else {
            $this->settle($o, $pending, $fields);
        }
    }

    public function reconcile(object $o, bool $interactive = false, ?string $callbackPayid = null): bool
    {
        if ($o->status !== 'pending' || (!$o->funded_at && !$o->payment_transaction_id) || !in_array($o->service, self::services(), true) || ! UtilityEnvironment::allows($o->AgencyID)) {
            return false;
        }
        try {
            $fields = $this->provider->verify($o, Crypt::decryptString($o->subscriber));
        } catch (HttpException) {
            $fields = null;
        }
        $query = DB::table('utility_transactions')->where(['id' => $o->id, 'AgencyID' => $o->AgencyID, 'customer_id' => $o->customer_id, 'status' => 'pending']);
        if (! $fields || ($callbackPayid !== null && $fields['payid'] !== $callbackPayid)) {
            RechargeLog::event($o, 'scriza.unconfirmed');
            // Customer checks and callbacks must never postpone scheduled checks.
            if (! $interactive) {
                $query->update(['updated_at' => now()]);
            }

            return false;
        }
        $this->settle($o, $query, $fields);

        return true;
    }

    private function settle(object $o, \Illuminate\Database\Query\Builder $query, array $fields): void
    {
        DB::transaction(function () use ($query, $fields, $o) {
            if ($o->reward_paise && $fields['status'] === 'failed') {
                DB::table('users')->where('id', $o->AgencyID)->lockForUpdate()->firstOrFail();
            }
            DB::table('users')->where(['id' => $o->customer_id, 'AgencyID' => $o->AgencyID])->lockForUpdate()->firstOrFail();
            $current = $query->lockForUpdate()->first();
            if (! $current || (!$current->funded_at && !$current->payment_transaction_id) ||
                ($current->payid && $fields['payid'] !== $current->payid)) {
                return;
            }
            if ($fields['status'] === 'success') {
                $fields['cashback_paise'] = UtilityCashback::settle($current);
            } elseif ($fields['status'] === 'failed') {
                if (UtilityFunding::reverse($current)) {
                    $fields['refunded_at'] = now();
                } else {
                    $fields['status'] = 'review';
                }
            }
            $query->update($fields + ['confirmed_at' => now(), 'updated_at' => now()]);
            DB::afterCommit(fn () => RechargeLog::event($o, 'recharge.'.$fields['status'], [
                'cashback_paise' => $fields['cashback_paise'] ?? 0,
                'refunded' => isset($fields['refunded_at']),
            ]));
            if ($fields['status'] === 'success' && $current->service === 'mobile_prepaid') {
                $paise = (int) $current->amount_paise;
                app(NotifyMasterBellIcon::class)->send(
                    'mobile_recharge_success',
                    NotifyMasterBellIcon::CUSTOMER,
                    (int) $current->customer_id,
                    (int) $current->AgencyID,
                    ['amount' => sprintf('%d.%02d', intdiv($paise, 100), $paise % 100), 'ref' => $current->client_id],
                    'mobile-recharge:'.$current->client_id,
                    push: false,
                );
            }
        });
    }
}
