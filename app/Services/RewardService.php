<?php

namespace App\Services;

use App\Models\LoyaltyProgram;
use App\Models\incorporation_details;
use App\Models\RewardWallet;
use App\Models\RewardWalletTemp;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class RewardService
{
    // Called inside the purchase transaction, before the new card is inserted.
    public function creditMembershipReferral(int $agency, int $operator, int $buyer, LoyaltyProgram $program): void
    {
        $coins = (int) $program->referral_coin;
        if ($coins <= 0) {
            return;
        }

        $accounts = DB::table('incorporation_details')
            ->where(incorporation_details::goerOneReferralScope($agency));
        $referrer = (int) (clone $accounts)->where('UserSysId', $buyer)
            ->lockForUpdate()->value('referral_user_id');
        if ($referrer <= 0 || $referrer === $buyer) {
            return;
        }

        // Serialize friends competing for the same referrer's last slot.
        if (! $accounts->where('UserSysId', $referrer)->lockForUpdate()->first(['UserSysId'])) {
            return;
        }
        // Include expired and inactive cards, including purchases before referral tracking.
        if (DB::table('user_card')->where('AgencyID', $agency)->where('user_id', $buyer)
            ->lockForUpdate()->first(['user_id'])) {
            return;
        }

        $prefix = "REF-{$program->program_id}-";
        $limit = (int) $program->max_referral_account;
        $credits = DB::table('reward_wallet')->where('AgencyID', $agency)
            ->where('PlanType', 11)->where('status', RewardWallet::STATUS_SUCCESS)
            ->where('payee_id', $referrer);
        if ((clone $credits)->where('ReferenceNo', "REF-{$program->program_id}-{$buyer}")
            ->lockForUpdate()->first(['ReferenceNo'])) {
            return;
        }
        if ($limit > 0 && $credits->where('ReferenceNo', 'like', $prefix.'%')
            ->lockForUpdate()->offset($limit - 1)->first(['ReferenceNo'])) {
            return;
        }

        $recipients = (int) $program->referral_earn_type === 2 ? [$referrer, $buyer] : [$referrer];
        foreach ($recipients as $recipient) {
            $this->addPoints([
                'ReferenceNo' => ($recipient === $referrer ? $prefix : "FRI-{$program->program_id}-").$buyer,
                'AgencyID' => $agency,
                'UserSysId' => $operator,
                'payer_id' => $agency,
                'payee_id' => $recipient,
                'points' => $coins,
                'RewardMode' => 'Earn',
                'PlanType' => 11,
                'description' => 'Referral Earning',
            ]);
        }
    }

    /**
     * Transfer points from payer to payee
     */
    public function transferPoints(array $data): array
    {
        return DB::transaction(function () use ($data) {

            $txnRef = $data['ReferenceNo'] ?? RewardWallet::generateTxnRef('PAY');
            // $txnRef = $data['ReferenceNo'] ?? Str::uuid()->toString();
            $points = $data['points'];
            $agencyId = $data['AgencyID'];
            $UserSysId = $data['UserSysId'] ?? 0;
            $redemption_id = $data['redemption_id'] ?? null;
            $payerId = $data['payer_id'];
            $payeeId = $data['payee_id'];
            $description = $data['description'] ?? 'Points transfer';
            if ($points > 0) {
                // Check if payer has sufficient balance
                $payerBalance = $this->getCustomerNetBalance($payerId, $agencyId);
                $payerBalance = number_format(($payerBalance), 2, '.', '');

                if ($payerBalance < $points) {
                    throw new \Exception('Insufficient reward balance');
                }

                // Get current balance for both parties
                $payerCurrentBalance = $this->getCustomerNetBalance($payerId, $agencyId);
                $payeeCurrentBalance = $this->getCustomerNetBalance($payeeId, $agencyId);
                // pr($payerCurrentBalance);
                // pr($payeeCurrentBalance);
                // die;
                // Create DR entry for payer
                $debitEntry = RewardWallet::create([
                    'ReferenceNo' => $txnRef,
                    'AgencyID' => $agencyId,
                    'UserSysId' => $UserSysId,
                    'payer_id' => $payerId,
                    'customer_id' => $payerId,
                    'payee_id' => $payeeId,
                    'type' => RewardWallet::TYPE_DEBIT,
                    'points' => $points,
                    'balance_points' => $payerCurrentBalance - $points,
                    'description' => $description,
                    'status' => RewardWallet::STATUS_SUCCESS,
                    'RewardMode' => $data['RewardMode'] ?? null,
                    'PlanType' => $data['PlanType'] ?? 0,
                    'redemption_id' => $redemption_id ?? null,
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                    'device_id' => $data['device_id'] ?? null,
                    'ip_address' => $data['ip_address'] ?? request()->ip(),
                ]);

                // Create CR entry for payee
                $creditEntry = RewardWallet::create([
                    'ReferenceNo' => $txnRef,
                    'AgencyID' => $agencyId,
                    'UserSysId' => $UserSysId,
                    'payer_id' => $payerId,
                    'payee_id' => $payeeId,
                    'customer_id' => $payeeId,
                    'type' => RewardWallet::TYPE_CREDIT,
                    'points' => $points,
                    'balance_points' => $payeeCurrentBalance + $points,
                    'description' => $description,
                    'status' => RewardWallet::STATUS_SUCCESS,
                    'RewardMode' => $data['RewardMode'] ?? null,
                    'redemption_id' => $redemption_id ?? null,
                    'PlanType' => $data['PlanType'] ?? 0,
                    'latitude' => $data['latitude'] ?? null,
                    'longitude' => $data['longitude'] ?? null,
                    'device_id' => $data['device_id'] ?? null,
                    'ip_address' => $data['ip_address'] ?? request()->ip(),
                ]);

                return [
                    'success' => true,
                    'ReferenceNo' => $txnRef,
                    'debit_entry' => $debitEntry,
                    'credit_entry' => $creditEntry,
                    'message' => 'SUCCESS',
                ];
            } else {
                return [
                    'success' => false,
                    'message' => 'Zero transaction not allowed',
                ];
            }
        });
    }

    /**
     * Add points to customer (Credit)
     */
    public function addPoints(array $data): RewardWallet
    {

        $currentBalance = $this->getCustomerNetBalance($data['payee_id'], $data['AgencyID']);
        // pr($currentBalance);
        // die;

        return RewardWallet::create([
            'ReferenceNo' => $data['ReferenceNo'] ?? RewardWallet::generateTxnRef('EAR'),
            'AgencyID' => $data['AgencyID'],
            'UserSysId' => $data['UserSysId'],
            'payer_id' => $data['payer_id'] ?? null,
            'payee_id' => $data['payee_id'],
            'customer_id' => $data['payee_id'],
            'type' => RewardWallet::TYPE_CREDIT,
            'points' => $data['points'],
            'balance_points' => $currentBalance + $data['points'],
            'description' => $data['description'] ?? 'Points credited',
            'status' => RewardWallet::STATUS_SUCCESS,
            'redemption_id' => $data['redemption_id'] ?? null,
            'RewardMode' => $data['RewardMode'] ?? null,
            'PlanType' => $data['PlanType'] ?? 0,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'device_id' => $data['device_id'] ?? null,
            'ip_address' => $data['ip_address'] ?? request()->ip(),
            'uploaded_bill' => $data['uploaded_bill'] ?? null,
        ]);
    }
    public function addPointsTemp(array $data): RewardWalletTemp
    {

        $currentBalance = $this->getCustomerNetBalanceTemp($data['payee_id'], $data['AgencyID']);
        // pr($currentBalance);
        // die;
        return RewardWalletTemp::create([
            'ReferenceNo' => $data['ReferenceNo'] ?? RewardWalletTemp::generateTxnRef('EAR'),
            'AgencyID' => $data['AgencyID'],
            'UserSysId' => $data['UserSysId'],
            'payer_id' => $data['payer_id'] ?? null,
            'payee_id' => $data['payee_id'],
            'customer_id' => $data['payee_id'],
            'type' => RewardWalletTemp::TYPE_CREDIT,
            'points' => $data['points'],
            'balance_points' => $currentBalance + $data['points'],
            'description' => $data['description'] ?? 'Points credited',
            'status' => RewardWalletTemp::STATUS_PENDING,
            'RewardMode' => $data['RewardMode'] ?? null,
            'PlanType' => $data['PlanType'] ?? 0,
            'latitude' => $data['latitude'] ?? null,
            'redemption_id' => $data['redemption_id'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'device_id' => $data['device_id'] ?? null,
            'ip_address' => $data['ip_address'] ?? request()->ip(),
        ]);
    }

    /**
     * Deduct points from customer (Debit)
     */
    public function deductPoints(array $data): RewardWallet
    {
        $currentBalance = $this->getCustomerBalance($data['payer_id'], $data['agency_id']);

        if ($currentBalance < $data['points']) {
            throw new \Exception('Insufficient balance');
        }

        return RewardWallet::create([
            'ReferenceNo' => $data['ReferenceNo'] ?? Str::uuid()->toString(),
            'AgencyID' => $data['agency_id'],
            'payer_id' => $data['payer_id'],
            'payee_id' => $data['payee_id'] ?? null,
            'type' => RewardWallet::TYPE_DEBIT,
            'points' => $data['points'],
            'balance_points' => $currentBalance - $data['points'],
            'description' => $data['description'] ?? 'Points debited',
            'status' => RewardWallet::STATUS_SUCCESS,
            'RewardMode' => $data['RewardMode'] ?? null,
            'latitude' => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'device_id' => $data['device_id'] ?? null,
            'ip_address' => $data['ip_address'] ?? request()->ip(),
        ]);
    }

    /**
     * Get customer reward balance
     */
    public function getCustomerBalance(int $customerId, ?int $agencyId = null): float
    {
        $query = RewardWallet::where('payee_id', $customerId)
            ->where('status', RewardWallet::STATUS_SUCCESS);

        if ($agencyId) {
            $query->where('AgencyID', $agencyId);
        }

        $latestEntry = $query->latest('id')->first();
        return $latestEntry ? $latestEntry->balance_points : 0;
    }

    public function getCustomerNetBalance(int $customerId, ?int $agencyId = null, ?string $referneceNo = null): float
    {
        $query = RewardWallet::where('status', RewardWallet::STATUS_SUCCESS);

        if ($agencyId) {
            $query->where('AgencyID', $agencyId);
        }
        if ($referneceNo) {
            $query->where('ReferenceNo', $referneceNo);
        }

        // Total credits received as payee
        $totalCredits = (clone $query)->where('payee_id', $customerId)
            ->where('type', RewardWallet::TYPE_CREDIT)
            ->sum('points');

        // Total debits made as payer
        $totalDebits = (clone $query)->where('payer_id', $customerId)
            ->where('type', RewardWallet::TYPE_DEBIT)
            ->sum('points');

        return $totalCredits - $totalDebits;
    }
    public function getCustomerNetBalanceTemp(int $customerId, ?int $agencyId = null, ?string $referneceNo = null): float
    {
        $query = RewardWalletTemp::where('status', RewardWalletTemp::STATUS_PENDING);

        if ($agencyId) {
            $query->where('AgencyID', $agencyId);
        }
        if ($referneceNo) {
            $query->where('ReferenceNo', $referneceNo);
        }

        // Total credits received as payee
        $totalCredits = (clone $query)->where('payee_id', $customerId)
            ->where('type', RewardWalletTemp::TYPE_CREDIT)
            ->sum('points');

        // Total debits made as payer
        $totalDebits = (clone $query)->where('payer_id', $customerId)
            ->where('type', RewardWalletTemp::TYPE_DEBIT)
            ->sum('points');

        return $totalCredits - $totalDebits;
    }


    public function getCustomerLedger(?int $customerId = null, ?int $agencyId = null, ?int $perPage = 15, $validated = null)
    {
        $query = RewardWallet::select(
            'reward_wallet.id',
            'reward_wallet.ReferenceNo',
            'reward_wallet.type',
            'reward_wallet.points',
            'reward_wallet.balance_points',
            'reward_wallet.description',
            'reward_wallet.status',
            'reward_wallet.RewardMode',
            'reward_wallet.PlanType',
            'reward_wallet.created_at',
            'reward_wallet.uploaded_bill',

            'payer.name as payer_name',
            'payer.email as payer_email',
            'payer.mobile as payer_mobile',

            'payee.name as payee_name',
            'payee.email as payee_email',
            'payee.mobile as payee_mobile',

            'cus.name',
            'cus.mobile',
            'cus.email',
            'cus.UserType',
            'cus.countrycode',
        )
            ->leftJoin('users as cus', 'cus.id', '=', 'reward_wallet.customer_id')
            ->leftJoin('users as payer', 'payer.id', '=', 'reward_wallet.payer_id')
            ->leftJoin('users as payee', 'payee.id', '=', 'reward_wallet.payee_id')
            ->where('reward_wallet.status', RewardWallet::STATUS_SUCCESS)
            ->orderBy('reward_wallet.id', 'desc')
            ->where(
                function ($query) use ($validated) {
                    if (!empty($validated['bookingID'])) {
                        return $query->where('reward_wallet.ReferenceNo', $validated['bookingID']);
                    }
                    if (!empty($validated['FromDate']) && !empty($validated['ToDate'])) {
                        return $query->whereBetween('reward_wallet.created_at', [date('Y-m-d', strtotime($validated['FromDate'])) . " 00:00:00", date('Y-m-d', strtotime($validated['ToDate'])) . " 23:59:59"]);
                    }
                }
            );

        // Filter by customer
        if ($customerId) {
            $query->where(function ($q) use ($customerId) {
                $q->where('reward_wallet.customer_id', $customerId);
            });
        }
        // Filter by AgencyID
        if ($agencyId) {
            $query->where('reward_wallet.AgencyID', $agencyId);
        }

        $query->orderBy('reward_wallet.created_at', 'desc')
            ->orderBy('reward_wallet.id', 'desc');

        // Pagination
        $paginator = $query->paginate($perPage);

        // Calculate running balance if customerId is provided
        $runningBalance = 0;
        if ($customerId) {
            $currentBalance = $this->getCustomerNetBalance($customerId, $agencyId);
            $runningBalance = $currentBalance;
        }

        // Transform items
        $transformedItems = $paginator->getCollection()->map(function ($transaction) use ($customerId, &$runningBalance) {

            // User details already available
            $transaction->payer_name  = $transaction->payer_name;
            $transaction->payer_email = $transaction->payer_email;
            $transaction->payer_mobile = $transaction->payer_mobile;

            $transaction->payee_name = $transaction->payee_name;
            $transaction->payee_email = $transaction->payee_email;
            $transaction->payee_mobile = $transaction->payee_mobile;

            // Perspective based transaction type and balance calculation
            if ($customerId) {
                // Determine if customer is sender or receiver
                $isCustomerPayer = ($transaction->payer_id == $customerId);
                $isCustomerPayee = ($transaction->payee_id == $customerId);

                if ($isCustomerPayee && $transaction->type == RewardWallet::TYPE_CREDIT) {
                    $transaction->customer_transaction_type = 'CREDIT_RECEIVED';
                    $transaction->amount = $transaction->points;
                    $transaction->is_credit = true;
                    $transaction->mode = 'Earn';

                    // Calculate running balance (working backwards from current balance)
                    $transaction->running_balance = $runningBalance;
                    $runningBalance -= $transaction->points; // Subtract credit when going backwards

                } elseif ($isCustomerPayer && $transaction->type == RewardWallet::TYPE_DEBIT) {
                    $transaction->customer_transaction_type = 'DEBIT_SENT';
                    $transaction->amount = -$transaction->points;
                    $transaction->is_credit = false;
                    $transaction->mode = 'Pay';

                    // Calculate running balance (working backwards from current balance)
                    $transaction->running_balance = $runningBalance;
                    $runningBalance += $transaction->points; // Add debit when going backwards

                } else {
                    $transaction->customer_transaction_type = 'OTHER';
                    $transaction->amount = 0;
                    $transaction->is_credit = null;
                    $transaction->mode = 'Other';
                    $transaction->running_balance = $runningBalance;
                }

                // Counterparty information - Show the other party's name
                if ($isCustomerPayer) {
                    $transaction->counterparty_id = $transaction->payee_id;
                    $transaction->counterparty_name = $transaction->payee_name;
                    $transaction->counterparty_email = $transaction->payee_email;
                    $transaction->counterparty_mobile = $transaction->payee_mobile;
                    $transaction->counterparty_type = 'RECEIVER';

                    // For display purposes
                    $transaction->from_name = $transaction->payer_name; // Customer is sender
                    $transaction->to_name = $transaction->payee_name;   // Receiver is counterparty
                } else {
                    $transaction->counterparty_id = $transaction->payer_id;
                    $transaction->counterparty_name = $transaction->payer_name;
                    $transaction->counterparty_email = $transaction->payer_email;
                    $transaction->counterparty_mobile = $transaction->payer_mobile;
                    $transaction->counterparty_type = 'SENDER';

                    // For display purposes  
                    $transaction->from_name = $transaction->payer_name; // Sender is counterparty
                    $transaction->to_name = $transaction->payee_name;   // Customer is receiver
                }
            } else {
                // General ledger view
                $transaction->customer_transaction_type = $transaction->type;
                $transaction->amount = $transaction->type == RewardWallet::TYPE_CREDIT
                    ? $transaction->points
                    : -$transaction->points;
                $transaction->is_credit = $transaction->type == RewardWallet::TYPE_CREDIT;
                $transaction->mode = $transaction->type == RewardWallet::TYPE_CREDIT ? 'Earn' : 'Pay';
                $transaction->counterparty_id = null;
                $transaction->counterparty_name = null;
                $transaction->counterparty_email = null;
                $transaction->counterparty_mobile = null;
                $transaction->counterparty_type = 'TRANSACTION';
                $transaction->from_name = $transaction->payer_name;
                $transaction->to_name = $transaction->payee_name;

                // For general ledger, use the original balance_points
                $transaction->running_balance = $transaction->balance_points;
            }

            return $transaction;
        });

        $paginator->setCollection($transformedItems);

        // Add balance summary to paginator if customer specific
        if ($customerId) {
            $paginator->balance_summary = [
                'current_balance' => $this->getCustomerNetBalance($customerId, $agencyId),
                'total_transactions' => $query->count(),
                'customer_id' => $customerId,
                'agency_id' => $agencyId
            ];
        }

        return $paginator;
    }
    public function getCustomerLedgerTemp(?int $customerId = null, ?int $agencyId = null, ?int $perPage = 15, $validated = null)
    {
        $query = RewardWalletTemp::select(
            'reward_wallet_temp.id',
            'reward_wallet_temp.ReferenceNo',
            'reward_wallet_temp.type',
            'reward_wallet_temp.points',
            'reward_wallet_temp.balance_points',
            'reward_wallet_temp.description',
            'reward_wallet_temp.status',
            'reward_wallet_temp.RewardMode',
            'reward_wallet_temp.PlanType',
            'reward_wallet_temp.created_at',
            'reward_wallet_temp.approved_at',
            'reward_wallet_temp.is_store_approved',
            'reward_wallet_temp.uploaded_bill',
            'redemption.order_amount',

            'payer.name as payer_name',
            'payer.email as payer_email',
            'payer.mobile as payer_mobile',

            'payee.name as payee_name',
            'payee.email as payee_email',
            'payee.mobile as payee_mobile',

            'cus.name',
            'cus.mobile',
            'cus.email',
            'cus.UserType',
            'cus.countrycode',
        )
            ->leftJoin('users as cus', 'cus.id', '=', 'reward_wallet_temp.customer_id')
            ->leftJoin('users as payer', 'payer.id', '=', 'reward_wallet_temp.payer_id')
            ->leftJoin('users as payee', 'payee.id', '=', 'reward_wallet_temp.payee_id')
            ->leftJoin('redemption', 'redemption.redemption_id', '=', 'reward_wallet_temp.redemption_id')
            // ->where('reward_wallet_temp.status', RewardWalletTemp::STATUS_SUCCESS)
            ->orderBy('reward_wallet_temp.id', 'desc')
            // ->where(
            //     function ($query) use ($validated) {
            //         if (isset($validated['store_id']) && $validated['store_id'] > 0) {
            //             return $query->where('redemption.stores_id', $validated['store_id']);
            //         }
            //         if (!empty($validated['bookingID'])) {
            //             return $query->where('reward_wallet_temp.ReferenceNo', $validated['bookingID']);
            //         }
            //         if (!empty($validated['FromDate']) && !empty($validated['ToDate'])) {
            //             return $query->whereBetween('reward_wallet_temp.created_at', [date('Y-m-d', strtotime($validated['FromDate'])) . " 00:00:00", date('Y-m-d', strtotime($validated['ToDate'])) . " 23:59:59"]);
            //         }
            //     }
            // );
            ->where(function ($q) use ($validated) {
            if (!empty($validated['store_id']) && $validated['store_id'] > 0) {
                $q->where('redemption.stores_id', $validated['store_id']);
            }
            if (!empty($validated['bookingID'])) {
                $q->where('reward_wallet_temp.ReferenceNo', $validated['bookingID']);
            }
            if (!empty($validated['FromDate']) && !empty($validated['ToDate'])) {
                $q->whereBetween('reward_wallet_temp.created_at', [
                    date('Y-m-d', strtotime($validated['FromDate'])) . ' 00:00:00',
                    date('Y-m-d', strtotime($validated['ToDate'])) . ' 23:59:59',
                ]);
            }
        });

        // Filter by customer
        if ($customerId) {
            $query->where(function ($q) use ($customerId) {
                $q->where('reward_wallet_temp.customer_id', $customerId);
            });
        }
        // Filter by AgencyID
        if ($agencyId) {
            $query->where('reward_wallet_temp.AgencyID', $agencyId);
        }

        $query->orderBy('reward_wallet_temp.created_at', 'desc')
            ->orderBy('reward_wallet_temp.id', 'desc');

        // Pagination
        $paginator = $query->paginate($perPage);

        // Calculate running balance if customerId is provided
        $runningBalance = 0;
        if ($customerId) {
            $currentBalance = $this->getCustomerNetBalanceTemp($customerId, $agencyId);
            $runningBalance = $currentBalance;
        }

        // Transform items
        $transformedItems = $paginator->getCollection()->map(function ($transaction) use ($customerId, &$runningBalance) {

            // User details already available
            $transaction->payer_name  = $transaction->payer_name;
            $transaction->payer_email = $transaction->payer_email;
            $transaction->payer_mobile = $transaction->payer_mobile;

            $transaction->payee_name = $transaction->payee_name;
            $transaction->payee_email = $transaction->payee_email;
            $transaction->payee_mobile = $transaction->payee_mobile;

            // Perspective based transaction type and balance calculation
            if ($customerId) {
                // Determine if customer is sender or receiver
                $isCustomerPayer = ($transaction->payer_id == $customerId);
                $isCustomerPayee = ($transaction->payee_id == $customerId);

                if ($isCustomerPayee && $transaction->type == RewardWalletTemp::TYPE_CREDIT) {
                    $transaction->customer_transaction_type = 'CREDIT_RECEIVED';
                    $transaction->amount = $transaction->points;
                    $transaction->is_credit = true;
                    $transaction->mode = 'Earn';

                    // Calculate running balance (working backwards from current balance)
                    $transaction->running_balance = $runningBalance;
                    $runningBalance -= $transaction->points; // Subtract credit when going backwards

                } elseif ($isCustomerPayer && $transaction->type == RewardWalletTemp::TYPE_DEBIT) {
                    $transaction->customer_transaction_type = 'DEBIT_SENT';
                    $transaction->amount = -$transaction->points;
                    $transaction->is_credit = false;
                    $transaction->mode = 'Pay';

                    // Calculate running balance (working backwards from current balance)
                    $transaction->running_balance = $runningBalance;
                    $runningBalance += $transaction->points; // Add debit when going backwards

                } else {
                    $transaction->customer_transaction_type = 'OTHER';
                    $transaction->amount = 0;
                    $transaction->is_credit = null;
                    $transaction->mode = 'Other';
                    $transaction->running_balance = $runningBalance;
                }

                // Counterparty information - Show the other party's name
                if ($isCustomerPayer) {
                    $transaction->counterparty_id = $transaction->payee_id;
                    $transaction->counterparty_name = $transaction->payee_name;
                    $transaction->counterparty_email = $transaction->payee_email;
                    $transaction->counterparty_mobile = $transaction->payee_mobile;
                    $transaction->counterparty_type = 'RECEIVER';

                    // For display purposes
                    $transaction->from_name = $transaction->payer_name; // Customer is sender
                    $transaction->to_name = $transaction->payee_name;   // Receiver is counterparty
                } else {
                    $transaction->counterparty_id = $transaction->payer_id;
                    $transaction->counterparty_name = $transaction->payer_name;
                    $transaction->counterparty_email = $transaction->payer_email;
                    $transaction->counterparty_mobile = $transaction->payer_mobile;
                    $transaction->counterparty_type = 'SENDER';

                    // For display purposes  
                    $transaction->from_name = $transaction->payer_name; // Sender is counterparty
                    $transaction->to_name = $transaction->payee_name;   // Customer is receiver
                }
            } else {
                // General ledger view
                $transaction->customer_transaction_type = $transaction->type;
                $transaction->amount = $transaction->type == RewardWalletTemp::TYPE_CREDIT
                    ? $transaction->points
                    : -$transaction->points;
                $transaction->is_credit = $transaction->type == RewardWalletTemp::TYPE_CREDIT;
                $transaction->mode = $transaction->type == RewardWalletTemp::TYPE_CREDIT ? 'Earn' : 'Pay';
                $transaction->counterparty_id = null;
                $transaction->counterparty_name = null;
                $transaction->counterparty_email = null;
                $transaction->counterparty_mobile = null;
                $transaction->counterparty_type = 'TRANSACTION';
                $transaction->from_name = $transaction->payer_name;
                $transaction->to_name = $transaction->payee_name;

                // For general ledger, use the original balance_points
                $transaction->running_balance = $transaction->balance_points;
            }

            return $transaction;
        });

        $paginator->setCollection($transformedItems);

        // Add balance summary to paginator if customer specific
        if ($customerId) {
            $paginator->balance_summary = [
                'current_balance' => $this->getCustomerNetBalanceTemp($customerId, $agencyId),
                'total_transactions' => $query->count(),
                'customer_id' => $customerId,
                'agency_id' => $agencyId
            ];
        }

        return $paginator;
    }

    // public function getCustomerLedger(?int $customerId = null, ?int $agencyId = null, ?int $perPage = 15)
    // {
    //     $query = RewardWallet::select(
    //         'reward_wallet.*',
    //         'payer.name as payer_name',
    //         'payer.email as payer_email',
    //         'payer.mobile as payer_mobile',
    //         'payee.name as payee_name',
    //         'payee.email as payee_email',
    //         'payee.mobile as payee_mobile'
    //     )
    //         ->leftJoin('users as payer', 'payer.id', '=', 'reward_wallet.payer_id')
    //         ->leftJoin('users as payee', 'payee.id', '=', 'reward_wallet.payee_id')
    //         ->where('reward_wallet.status', RewardWallet::STATUS_SUCCESS)
    //         ->orderBy('reward_wallet.created_at', 'desc')
    //         ->orderBy('reward_wallet.id', 'desc');

    //     // Filter by customer
    //     if ($customerId) {
    //         $query->where(function ($q) use ($customerId) {
    //             $q->where('reward_wallet.payer_id', $customerId)
    //                 ->orWhere('reward_wallet.payee_id', $customerId);
    //         });
    //     }

    //     // Filter by AgencyID
    //     if ($agencyId) {
    //         $query->where('reward_wallet.AgencyID', $agencyId);
    //     }
    //     $query->orderBy('reward_wallet.created_at', 'desc')
    //         ->orderBy('reward_wallet.id', 'desc');
    //     // Pagination
    //     $paginator = $query->paginate($perPage);

    //     // Transform items
    //     $transformedItems = $paginator->getCollection()->map(function ($transaction) use ($customerId) {

    //         // user details already available (no relationships needed)
    //         $transaction->payer_name  = $transaction->payer_name;
    //         $transaction->payer_email = $transaction->payer_email;
    //         $transaction->payer_mobile = $transaction->payer_mobile;

    //         $transaction->payee_name = $transaction->payee_name;
    //         $transaction->payee_email = $transaction->payee_email;
    //         $transaction->payee_mobile = $transaction->payee_mobile;

    //         // Perspective based transaction type
    //         if ($customerId) {

    //             if ($transaction->payee_id == $customerId && $transaction->type == RewardWallet::TYPE_CREDIT) {
    //                 $transaction->customer_transaction_type = 'CREDIT_RECEIVED';
    //                 $transaction->amount = $transaction->points;
    //                 $transaction->is_credit = true;
    //             } elseif ($transaction->payer_id == $customerId && $transaction->type == RewardWallet::TYPE_DEBIT) {
    //                 $transaction->customer_transaction_type = 'DEBIT_SENT';
    //                 $transaction->amount = -$transaction->points;
    //                 $transaction->is_credit = false;
    //             } else {
    //                 $transaction->customer_transaction_type = 'OTHER';
    //                 $transaction->amount = 0;
    //                 $transaction->is_credit = null;
    //             }

    //             // Counterparty information
    //             if ($transaction->payer_id == $customerId) {
    //                 $transaction->counterparty_id = $transaction->payee_id;
    //                 $transaction->counterparty_name = $transaction->payee_name;
    //                 $transaction->counterparty_email = $transaction->payee_email;
    //                 $transaction->counterparty_mobile = $transaction->payee_mobile;
    //                 $transaction->counterparty_type = 'RECEIVER';
    //             } else {
    //                 $transaction->counterparty_id = $transaction->payer_id;
    //                 $transaction->counterparty_name = $transaction->payer_name;
    //                 $transaction->counterparty_email = $transaction->payer_email;
    //                 $transaction->counterparty_mobile = $transaction->payer_mobile;
    //                 $transaction->counterparty_type = 'SENDER';
    //             }
    //         } else {
    //             // General ledger view
    //             $transaction->customer_transaction_type = $transaction->type;
    //             $transaction->amount = $transaction->type == RewardWallet::TYPE_CREDIT
    //                 ? $transaction->points
    //                 : -$transaction->points;
    //             $transaction->is_credit = $transaction->type == RewardWallet::TYPE_CREDIT;
    //             $transaction->counterparty_id = null;
    //             $transaction->counterparty_name = null;
    //             $transaction->counterparty_email = null;
    //             $transaction->counterparty_mobile = null;
    //             $transaction->counterparty_type = 'TRANSACTION';
    //         }

    //         return $transaction;
    //     });

    //     $paginator->setCollection($transformedItems);

    //     return $paginator;
    // }


    /**
     * Get agency-wise reward ledger
     */
    public function getAgencyLedger(int $agencyId, ?int $limit = null)
    {
        $query = RewardWallet::where('AgencyID', $agencyId)
            ->where('status', RewardWallet::STATUS_SUCCESS)
            ->with(['payer', 'payee'])
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        if ($limit) {
            $query->limit($limit);
        }

        return $query->get();
    }

    /**
     * Get agency reward summary
     */
    public function getRewardSummary(int $customer_id, int $agencyId): array
    {
        $totalCredits = RewardWallet::where('AgencyID', $agencyId)->where('customer_id', $customer_id)
            ->where('type', RewardWallet::TYPE_CREDIT)
            ->where('status', RewardWallet::STATUS_SUCCESS)
            ->sum('points');

        $totalDebits = RewardWallet::where('AgencyID', $agencyId)->where('customer_id', $customer_id)
            ->where('type', RewardWallet::TYPE_DEBIT)
            ->where('status', RewardWallet::STATUS_SUCCESS)
            ->sum('points');

        $netBalance = $totalCredits - $totalDebits;

        return [
            'total_credits' => $totalCredits,
            'total_debits' => $totalDebits,
            'total_rewardearn' => number_format(($netBalance), 2, '.', ''),
            'id' => $customer_id,
            'total_transactions' => RewardWallet::where('AgencyID', $agencyId)->where('customer_id', $customer_id)
                ->where('status', RewardWallet::STATUS_SUCCESS)
                ->count()
        ];
    }

    /**
     * Get transaction by reference
     */
    public function getTransactionByReference(string $txnRef)
    {
        return RewardWallet::where('ReferenceNo', $txnRef)
            ->with(['payer', 'payee'])
            ->get();
    }
    public function getPaymentReference(string $txnRef, int $AgencyID)
    {
        return RewardWallet::where('ReferenceNo', $txnRef)->where('type', 'DR')
            ->where(function ($q) use ($AgencyID) {
                if ($AgencyID > 0) {
                    $q->where('AgencyID', $AgencyID);
                }
            })
            ->first();
    }
    public function getDRTranByReference(string $txnRef, int $AgencyID)
    {
        $latestEntry = RewardWallet::where('AgencyID', $AgencyID)->where('ReferenceNo', $txnRef)
            ->where('PlanType', 1)->where('type', 'DR')
            ->where('status', 'SUCCESS')->first();
        return $latestEntry ? $latestEntry->points : 0;
    }
    public function getCRTranByReference($user, string $txnRef, int $AgencyID)
    {
        $latestEntry = RewardWallet::where('AgencyID', $AgencyID)->where('customer_id', $user->id)->where('ReferenceNo', $txnRef)->where('type', 'CR')
            ->where('status', 'SUCCESS')->first();
        return $latestEntry ? $latestEntry->points : 0;
    }

    public function getTempRewardDetails(?int $customerId = null, ?int $agencyId = null, $validated = null)
    {
        $query = RewardWalletTemp::select(
            'reward_wallet_temp.id',
            'reward_wallet_temp.AgencyID',
            'reward_wallet_temp.UserSysId',
            'reward_wallet_temp.payer_id',
            'reward_wallet_temp.payee_id',
            'reward_wallet_temp.redemption_id',
            'reward_wallet_temp.ReferenceNo',
            'reward_wallet_temp.type',
            'reward_wallet_temp.points',
            'reward_wallet_temp.balance_points',
            'reward_wallet_temp.description',
            'reward_wallet_temp.status',
            'reward_wallet_temp.RewardMode',
            'reward_wallet_temp.PlanType',
            'reward_wallet_temp.created_at',
            'redemption.order_amount',

            'payer.name as payer_name',
            'payer.email as payer_email',
            'payer.mobile as payer_mobile',

            'payee.name as payee_name',
            'payee.email as payee_email',
            'payee.mobile as payee_mobile',

            'cus.name',
            'cus.mobile',
            'cus.email',
            'cus.UserType',
            'cus.countrycode',
        )
            ->leftJoin('users as cus', 'cus.id', '=', 'reward_wallet_temp.customer_id')
            ->leftJoin('users as payer', 'payer.id', '=', 'reward_wallet_temp.payer_id')
            ->leftJoin('users as payee', 'payee.id', '=', 'reward_wallet_temp.payee_id')
            ->leftJoin('redemption', 'redemption.redemption_id', '=', 'reward_wallet_temp.redemption_id')
            // ->where('reward_wallet_temp.status', RewardWalletTemp::STATUS_SUCCESS)
            ->orderBy('reward_wallet_temp.id', 'desc')
            ->where(function ($query) use ($validated) {
            // Highest priority: Fetch exact ledger
            if (!empty($validated['ledger_id'])) {
                $query->where('reward_wallet_temp.id', $validated['ledger_id']);
            }
            // Store filter
            elseif (!empty($validated['store_id'])) {
                $query->where('redemption.stores_id', $validated['store_id']);
            }
            // Booking filter
            elseif (!empty($validated['bookingID'])) {
                $query->where('reward_wallet_temp.ReferenceNo', $validated['bookingID']);
            }
            // Date filter
            elseif (!empty($validated['FromDate']) && !empty($validated['ToDate'])) {
                $query->whereBetween('reward_wallet_temp.created_at', [
                    date('Y-m-d', strtotime($validated['FromDate'])) . ' 00:00:00',
                    date('Y-m-d', strtotime($validated['ToDate'])) . ' 23:59:59'
                ]);
            }
            // Status filter
            elseif (!empty($validated['status'])) {
                $query->where('reward_wallet_temp.status', $validated['status']);
            }
        });

        // Filter by customer
        if ($customerId) {
            $query->where(function ($q) use ($customerId) {
                $q->where('reward_wallet_temp.customer_id', $customerId);
            });
        }
        // Filter by AgencyID
        if ($agencyId) {
            $query->where('reward_wallet_temp.AgencyID', $agencyId);
        }

        $query->orderBy('reward_wallet_temp.created_at', 'desc')
            ->orderBy('reward_wallet_temp.id', 'desc');

        // Pagination
        $paginator = $query->first();


        return $paginator;
    }
}
