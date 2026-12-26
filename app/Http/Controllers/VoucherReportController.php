<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\MemberReportSupport;
use App\Services\ReferralService;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class VoucherReportController extends Controller
{
    use MemberReportSupport;

    public function report(Request $request)
    {
        $agency = ReferralService::adminAgency($request->user());
        $f = $request->validate([
            'view' => 'required|in:overview,details,sales,orders,stores,welcome,services,redemptions,finance,expiry,customers',
            'group' => 'nullable|in:daily,voucher,store,customer',
            'from' => 'nullable|required_with:to|date_format:Y-m-d',
            'to' => 'nullable|required_with:from|date_format:Y-m-d|after_or_equal:from',
            'search' => 'nullable|string|max:80',
            'store' => 'nullable|string|max:80',
            'source' => 'nullable|in:Welcome,Purchased',
            'funding' => 'nullable|in:GoerOne,Store',
            'status' => 'nullable|in:Available,Redeemed,Expired,Cancelled,Scheduled,posted,settled,reversed,failed,cancelled,paid,pending,refund_pending,expired,refunded',
            'page' => 'sometimes|integer|min:1|max:100000',
            'export' => 'sometimes|boolean',
        ]);
        $view = $f['view'];
        $orders = $view === 'orders';
        $money = in_array($view, ['sales', 'finance'], true);
        $base = match (true) {
            $orders => $this->orders($agency),
            $money => $this->sales($agency),
            default => $this->issued($agency),
        };
        $q = DB::query()->fromSub($base, 'report');
        $date = match ($view) {
            'orders' => 'ordered_at',
            'sales', 'finance' => 'paid_at',
            'redemptions' => 'used_at',
            'expiry' => 'valid_to',
            default => 'issued_at',
        };
        if (! empty($f['from'])) {
            $q->where($date, '>=', $f['from'])->where($date, '<', Carbon::parse($f['to'])->addDay()->toDateString());
        }
        foreach (['status', 'source', 'funding'] as $field) {
            if (! empty($f[$field]) && (! $orders || $field === 'status')) {
                $q->where($field, $f[$field]);
            }
        }
        if (! $orders && filled($f['store'] ?? null)) {
            $q->where('store', 'like', '%'.$f['store'].'%');
        }
        if (filled($f['search'] ?? null)) {
            $columns = ['customer', 'customer_id', 'reference'];
            if (! $orders) {
                $columns[] = 'voucher';
            }
            if (! $money && ! $orders) {
                array_push($columns, 'service', 'bill', 'voucher_number');
            }
            $q->where(function ($sub) use ($columns, $f) {
                foreach ($columns as $col) {
                    $sub->orWhere($col, 'like', '%'.$f['search'].'%');
                }
            });
        }

        if ($orders) {
            $metrics = "COUNT(*) AS orders, SUM(CASE WHEN status = 'paid' THEN order_total ELSE 0 END) AS paid,
                SUM(CASE WHEN status = 'refund_pending' THEN 1 ELSE 0 END) AS refund_pending,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN status = 'paid' AND missing_lines > 0 THEN 1 ELSE 0 END) AS ledger_gaps,
                SUM(CASE WHEN status = 'paid' AND quantity <> issued THEN 1 ELSE 0 END) AS issue_gaps";
            $rows = (clone $q)->orderByDesc('ordered_at')->orderByDesc('order_id');
        } elseif ($money) {
            // One ledger row per order line. Reversals remain visible but never inflate sales.
            $sums = ["COUNT(DISTINCT CASE WHEN status <> 'reversed' THEN reference END) AS orders"];
            foreach (['quantity', 'face', 'paid', 'saving', 'commission', 'fee', 'payable', 'platform_cost', 'store_cost'] as $key) {
                $sums[] = "SUM(CASE WHEN status <> 'reversed' THEN $key ELSE 0 END) AS $key";
            }
            $sums[] = "SUM(CASE WHEN status = 'settled' THEN payable ELSE 0 END) AS settled";
            $sums[] = "SUM(CASE WHEN status = 'posted' THEN payable ELSE 0 END) AS unclosed";
            $sums[] = "SUM(CASE WHEN status = 'reversed' THEN paid ELSE 0 END) AS reversed";
            $metrics = implode(', ', $sums);
            $rows = (clone $q)->orderByDesc($date)->orderByDesc('line_id');
            $groups = match ($view === 'finance' ? 'store' : ($f['group'] ?? null)) {
                'store' => ['store_id', 'store'],
                'daily' => ['sale_date'],
                'voucher' => ['voucher_id', 'voucher'],
                'customer' => ['customer_id', 'customer'],
                default => [],
            };
            if ($groups) {
                $rows = (clone $q)->select($groups)->selectRaw($metrics)->groupBy(...$groups);
                if ($groups[0] !== 'sale_date') {
                    $rows->orderByDesc('paid');
                }
                foreach ($groups as $key) {
                    $rows->orderByDesc($key);
                }
            }
        } else {
            match ($view) {
                'welcome' => $q->where('source', 'Welcome'),
                'services' => $q->whereNotNull('service_id'),
                'redemptions' => $q->where('status', 'Redeemed'),
                'expiry' => $q->whereIn('status', ['Available', 'Scheduled', 'Expired'])->whereNotNull('valid_to'),
                default => null,
            };
            $metrics = "COUNT(*) AS issued, COUNT(DISTINCT customer_id) AS customers,
                SUM(CASE WHEN status = 'Available' THEN 1 ELSE 0 END) AS available,
                SUM(CASE WHEN status = 'Scheduled' THEN 1 ELSE 0 END) AS scheduled,
                SUM(CASE WHEN status = 'Redeemed' THEN 1 ELSE 0 END) AS redeemed,
                SUM(CASE WHEN status = 'Expired' THEN 1 ELSE 0 END) AS expired,
                SUM(CASE WHEN status = 'Cancelled' THEN 1 ELSE 0 END) AS cancelled,
                SUM(face) AS face, SUM(benefit) AS benefit, SUM(reimbursement) AS reimbursement,
                SUM(CASE WHEN status = 'Available' THEN face ELSE 0 END) AS outstanding,
                ROUND(100.0 * SUM(CASE WHEN status = 'Redeemed' THEN 1 ELSE 0 END) / NULLIF(COUNT(*),0), 1) AS utilisation";
            $groups = match ($view) {
                'overview' => ['voucher_id', 'voucher', 'source'],
                'stores' => ['store_id', 'store'],
                'services' => ['service_id', 'service', 'store_id', 'store'],
                'customers' => ['customer_id', 'customer'],
                default => [],
            };
            $rows = clone $q;
            if ($groups) {
                $rows->select($groups)->selectRaw($metrics)->groupBy(...$groups)->orderByDesc('issued');
                foreach ($groups as $key) {
                    $rows->orderBy($key);
                }
            } else {
                $rows->orderBy($date, $view === 'expiry' ? 'asc' : 'desc')->orderByDesc('voucher_number');
            }
        }

        if ($request->boolean('export')) {
            $first = (clone $rows)->first();

            return $this->streamCsv('vouchers-'.$view, array_keys((array) $first), $rows,
                fn ($row) => array_map(fn ($v) => preg_match('/^\s*[=+@-]/u', (string) $v) ? "'".$v : $v, (array) $row));
        }
        $totals = $q->selectRaw($metrics)->first();
        $page = $rows->paginate(25, ['*'], 'page', $f['page'] ?? 1);

        return $this->ok(['totals' => $totals, 'rows' => $page->items(), 'total' => $page->total(),
            'pages' => $page->lastPage()])->header('Cache-Control', 'private, no-store');
    }

    private function orders(int $agency): Builder
    {
        // Orders have no AgencyID. Require the customer and every order item to belong to this agency.
        $items = DB::table('voucher_order_items as i')->where('i.AgencyID', $agency)
            ->groupBy('i.voucher_order_id')
            ->selectRaw('i.voucher_order_id, SUM(i.quantity) AS quantity,
                SUM(CASE WHEN NOT EXISTS (SELECT 1 FROM voucher_purchase_ledger l
                    WHERE l.AgencyID = i.AgencyID AND l.voucher_order_item_id = i.id)
                    THEN 1 ELSE 0 END) AS missing_lines');
        $issued = DB::table('customer_vouchers')->where('AgencyID', $agency)
            ->groupBy('voucher_order_id', 'customer_id')->selectRaw('voucher_order_id, customer_id, COUNT(*) AS issued');

        return DB::table('voucher_orders as o')
            ->join('users as u', 'u.id', '=', 'o.customer_id')->where('u.AgencyID', $agency)
            ->joinSub($items, 'items', 'items.voucher_order_id', '=', 'o.id')
            ->leftJoinSub($issued, 'codes', fn ($j) => $j->on('codes.voucher_order_id', '=', 'o.id')->on('codes.customer_id', '=', 'o.customer_id'))
            ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('voucher_order_items as other')
                ->whereColumn('other.voucher_order_id', 'o.id')
                ->where(fn ($x) => $x->whereNull('other.AgencyID')->orWhere('other.AgencyID', '<>', $agency)))
            ->selectRaw("o.order_no AS reference, o.created_at AS ordered_at, u.name AS customer, o.customer_id,
                o.total_amount AS order_total, o.status, o.paid_at, items.quantity, COALESCE(codes.issued,0) AS issued,
                CASE WHEN o.status = 'paid' THEN items.missing_lines END AS missing_lines, o.id AS order_id,
                (SELECT vp.status FROM voucher_payments vp WHERE vp.voucher_order_id = o.id ORDER BY vp.id DESC LIMIT 1) AS payment_status");
    }

    private function sales(int $agency): Builder
    {
        return DB::table('voucher_purchase_ledger as l')->where('l.AgencyID', $agency)
            ->leftJoin('stores as s', fn ($j) => $j->on('s.id', '=', 'l.store_id')->where('s.AgencyID', $agency))
            ->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'l.customer_id')->where('u.AgencyID', $agency))
            ->leftJoin('store_settlement as ss', fn ($j) => $j->on('ss.id', '=', 'l.settlement_id')
                ->on('ss.store_id', '=', 'l.store_id')->where('ss.AgencyID', $agency))
            ->selectRaw("l.order_no AS reference, l.paid_at, l.voucher_name AS voucher, s.store_name AS store,
                u.name AS customer, l.quantity, l.customer_paid AS paid, l.face_value AS face,
                l.customer_discount AS saving, l.admin_discount AS platform_cost, l.store_discount AS store_cost,
                l.commission_amount AS commission, l.pg_fee AS fee, l.store_payable AS payable, l.status,
                ss.settlement_no AS settlement, ss.status AS settlement_status, l.settled_at,
                CASE l.discount_source WHEN 0 THEN 'GoerOne' WHEN 1 THEN 'Store' END AS funding,
                'Purchased' AS source, l.customer_id, l.store_id, l.id AS line_id, l.voucher_id, DATE(l.paid_at) AS sale_date");
    }

    private function issued(int $agency): Builder
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';
        // Group and join with the same comparison so ambiguous references cannot duplicate vouchers.
        $text = static fn (string $column) => $sqlite ? "$column COLLATE NOCASE"
            : "CONVERT($column USING utf8mb4) COLLATE utf8mb4_unicode_ci";
        $billRef = $text('referneceNo');
        $usedRef = $text('c.used_ref');
        $voucherName = $text('i.voucher_name');
        $orderRef = $text('l.order_no');
        $bills = DB::table('redemption')->where('AgencyID', $agency)->where('status', 'completed')
            ->whereNotNull('referneceNo')->where('referneceNo', '<>', '')
            ->groupBy('user_id')->groupByRaw($billRef)->havingRaw('COUNT(*) = 1')
            ->selectRaw("user_id, $billRef AS bill_ref, MAX(stores_id) AS outlet, MAX(order_amount) AS bill_amount");
        $hasSnapshot = $sqlite ? "json_type(i.voucher_snapshot, '$.service_id') IS NOT NULL"
            : "JSON_CONTAINS_PATH(i.voucher_snapshot, 'one', '$.service_id')";
        $value = fn ($key) => $sqlite ? "json_extract(i.voucher_snapshot, '$.$key')"
            : "NULLIF(JSON_UNQUOTE(JSON_EXTRACT(i.voucher_snapshot, '$.$key')), 'null')";
        $service = "CASE WHEN $hasSnapshot THEN ".$value('service_id').' ELSE v.service_id END';
        $face = 'COALESCE(c.face_value,i.unit_price)';
        $store = 'CASE WHEN c.funded_by IS NOT NULL THEN b.outlet ELSE COALESCE(l.store_id,v.store_id) END';
        $today = today()->toDateString();

        return DB::table('customer_vouchers as c')->where('c.AgencyID', $agency)
            ->leftJoin('users as u', fn ($j) => $j->on('u.id', '=', 'c.customer_id')->where('u.AgencyID', $agency))
            ->leftJoin('vouchers as v', fn ($j) => $j->on('v.id', '=', 'c.voucher_id')->where('v.AgencyID', $agency))
            ->leftJoin('voucher_order_items as i', fn ($j) => $j->on('i.id', '=', 'c.voucher_order_item_id')
                ->on('i.voucher_id', '=', 'c.voucher_id')->on('i.voucher_order_id', '=', 'c.voucher_order_id')->where('i.AgencyID', $agency))
            ->leftJoin('voucher_purchase_ledger as l', fn ($j) => $j->on('l.voucher_order_item_id', '=', 'i.id')
                ->on('l.customer_id', '=', 'c.customer_id')->where('l.AgencyID', $agency))
            ->leftJoinSub($bills, 'b', fn ($j) => $j->on('b.user_id', '=', 'c.customer_id')
                ->on('b.bill_ref', '=', DB::raw($usedRef))->where('c.status', 'used'))
            ->leftJoin('service_masters as sm', fn ($j) => $j->on('sm.id', '=', DB::raw($service))->where('sm.AgencyID', $agency))
            ->leftJoin('stores as s', fn ($j) => $j->on('s.id', '=', DB::raw($store))->where('s.AgencyID',$agency))
            ->leftJoin('stores as outlet', fn ($j) => $j->on('outlet.id','=','b.outlet')->where('outlet.AgencyID',$agency))
            ->selectRaw("c.id AS voucher_number, COALESCE($voucherName,v.voucher_name) AS voucher,
                CASE WHEN c.funded_by IS NULL THEN 'Purchased' ELSE 'Welcome' END AS source,
                CASE WHEN c.status = 'used' THEN 'Redeemed' WHEN c.status = 'cancelled' THEN 'Cancelled'
                    WHEN c.status = 'expired' OR (c.status = 'active' AND DATE(c.valid_to) < ?) THEN 'Expired'
                    WHEN c.status = 'active' AND DATE(c.valid_from) > ? THEN 'Scheduled'
                    WHEN c.status = 'active' THEN 'Available' ELSE c.status END AS status,
                u.name AS customer, s.store_name AS store, $face AS face,
                CASE WHEN c.status = 'used' THEN $face ELSE 0 END AS benefit,
                CASE WHEN c.status = 'used' AND c.funded_by = 0 AND b.outlet IS NOT NULL THEN $face ELSE 0 END AS reimbursement,
                c.created_at AS issued_at, c.valid_from, c.valid_to, c.used_at, outlet.store_name AS redeemed_at_store,
                c.used_ref AS bill, b.bill_amount, COALESCE($orderRef,c.issue_ref) AS reference,
                CASE COALESCE(c.funded_by,i.discount_source) WHEN 0 THEN 'GoerOne' WHEN 1 THEN 'Store' END AS funding,
                CASE WHEN $hasSnapshot THEN ".$value('service_name')." ELSE sm.service_name END AS service,
                c.customer_id, c.voucher_id, s.id AS store_id, $service AS service_id", [$today, $today]);
    }
}
