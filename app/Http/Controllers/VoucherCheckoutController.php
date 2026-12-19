<?php

namespace App\Http\Controllers;

use App\Http\Resources\Voucher\VoucherOrderResource;
use App\Models\User;
use App\Models\VoucherPayment;
use App\Models\WalletModel;
use App\Services\ReferralService;
use App\Services\RewardService;
use App\Services\Voucher\Gateways\VoucherPaymentGateway;
use App\Services\Voucher\VoucherPurchaseService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class VoucherCheckoutController extends Controller
{
    public function __construct(private VoucherPaymentGateway $gateway, private VoucherPurchaseService $purchase, private RewardService $rewardService) {}

    public function checkout(Request $request)
    {
        $result = $this->purchase->checkout($request->user());

        return response()->json([
            'status' => true,
            'payment_required' => $result['payment_required'],
            'order' => new VoucherOrderResource($result['order']),
            'payment' => $result['payment'], // gateway data for the frontend to open the payment page
        ]);
    }

    public function purchase(Request $request)
    {
        $input = $request->validate([
            'merchant_txn_id' => 'required|string|max:150',
            'usereward' => 'sometimes|boolean',
            'statusCode' => 'sometimes|in:OTS0000',
        ]);
        $user = $request->user();
        abort_unless($user instanceof User && in_array((int) $user->UserType, [0, 2], true), 403);
        $agency = (int) $user->AgencyID;
        $order = DB::transaction(function () use ($input, $request, $user, $agency) {
            $payment = VoucherPayment::where('merchant_txn_id', $input['merchant_txn_id'])
                ->whereHas('order', fn ($q) => $q->where('customer_id', $user->id))->lockForUpdate()->firstOrFail();
            $order = $payment->order()->where('customer_id', $user->id)->lockForUpdate()->firstOrFail();
            if ($order->status === 'paid') {
                return $order;
            }
            abort_unless($order->status === 'pending' && $payment->status === 'initiated'
                && $order->expires_at->isFuture(), 409, 'Order is no longer available.');
            $total = ReferralService::paise((string) $order->total_amount);
            abort_unless($total > 0 && $total === ReferralService::paise((string) $payment->amount), 409);
            $user->newQueryWithoutRelationships()->where('AgencyID', $agency)->lockForUpdate()->findOrFail($user->id);
            $ref = $payment->merchant_txn_id;
            $pointsPaise = 0;
            if ($request->boolean('usereward')) {
                $summary = $this->rewardService->getRewardSummary($user->id, $agency);
                $balance = (string) $summary['total_rewardearn'];
                if (! str_starts_with($balance, '-')) {
                    $pointsPaise = min($total, ReferralService::paise($balance));
                }
            }
            if ($pointsPaise) {
                $points = sprintf('%d.%02d', intdiv($pointsPaise, 100), $pointsPaise % 100);
                $result = $this->rewardService->transferPoints([
                    'points' => $points, 'description' => 'Used on Voucher Purchase', 'AgencyID' => $agency,
                    'UserSysId' => $user->id, 'payer_id' => $user->id, 'payee_id' => $agency, 'RewardMode' => 'Pay',
                    'ReferenceNo' => $ref, 'PlanType' => 12,
                ]);
                abort_unless(! empty($result['success']), 409, 'Unable to debit GoerCoins.');
            }
            $due = $total - $pointsPaise;
            if ($due > 0) {
                $debit = WalletModel::bookingUsingWalletBalance($user, [
                    'customer_id' => $user->id, 'amount' => sprintf('%d.%02d', intdiv($due, 100), $due % 100),
                    'RefrenceNo' => $ref, 'PlanType' => 12, 'Remark' => 'Used on Voucher Purchase', 'PaymentMode' => 'Voucher Purchase',
                ]);
                abort_unless(! empty($debit['status']['success']), 422, 'Unable to debit wallet. Check your balance.');
            }
            // Only a completed server-side wallet debit funds this order.
            $paid = $this->purchase->handleGatewayResult([
                'merchant_txn_id' => $ref, 'gateway_txn_id' => 'WALLET-'.$order->id,
                'amount' => $order->total_amount, 'status' => 'success', 'raw' => ['source' => 'wallet'],
            ], $request->boolean('pg_fee'));
            abort_unless($paid->status === 'paid', 409, 'Unable to complete order.');
            app(ReferralService::class)->qualify($agency, $user->id, $user->id,
                'voucher_purchase', $order->order_no, (string) $order->total_amount);

            return $paid;
        });

        return response()->json(['status' => ['success' => true, 'httpStatus' => 200], 'order' => $order]);
    }
}
