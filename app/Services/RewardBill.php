<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\DB;
use Mpdf\Mpdf;
use RuntimeException;

final class RewardBill
{
    public function save(object $sale, ?UploadedFile $upload): string
    {
        $base = rtrim(config('app.url'), '/');
        if (!preg_match('~^https?://~i', $base) || !filter_var($base, FILTER_VALIDATE_URL)) {
            throw new RuntimeException('Invalid application URL');
        }
        $directory = 'uploads/store_bill/'.(int) $sale->id;
        $extension = $upload ? match ($upload->getMimeType()) {
            'application/pdf' => 'pdf',
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            default => throw new RuntimeException('Unsupported bill format'),
        } : 'pdf';
        $name = bin2hex(random_bytes(24)).'.'.$extension;
        File::ensureDirectoryExists(public_path($directory));
        $path = public_path("$directory/$name");
        try {
            if ($upload) {
                $upload->move(public_path($directory), $name);
            } else {
                $pdf = $this->render($sale);
                if (File::put($path, $pdf) !== strlen($pdf)) {
                    throw new RuntimeException('Incomplete bill write');
                }
            }
        } catch (\Throwable $error) {
            File::delete($path);
            throw $error;
        }

        return "$base/$directory/$name";
    }

    public static function saleReference(string $sale)
    {
        if (!in_array($sale, ['r', 'redemption'], true)) {
            throw new RuntimeException('Invalid sale alias');
        }
        // References are identifiers. Compare their exact bytes across mixed MySQL collations.
        $reference = "$sale.referneceNo";
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $reference = DB::raw("CAST($reference AS BINARY)");
        }

        return $reference;
    }

    public static function paymentColumns(string $sale): array
    {
        $reference = self::saleReference($sale);
        $coins = DB::table('reward_wallet as c')
            ->whereColumn('c.AgencyID', "$sale.AgencyID")
            ->whereColumn('c.customer_id', "$sale.user_id")
            ->whereColumn('c.payer_id', "$sale.user_id")
            ->whereColumn('c.payee_id', "$sale.AgencyID")
            ->whereColumn('c.ReferenceNo', $reference)
            ->where('c.PlanType', 10)->where('c.type', 'DR')
            ->where('c.status', 'SUCCESS')->where('c.points', '>', 0)
            ->selectRaw('COALESCE(SUM(c.points), 0)');
        $voucher = DB::table('customer_vouchers as v')
            ->whereColumn('v.AgencyID', "$sale.AgencyID")
            ->whereColumn('v.customer_id', "$sale.user_id")
            ->whereColumn('v.used_ref', $reference)
            ->where('v.status', 'used')
            ->leftJoin('voucher_order_items as oi', 'oi.id', '=', 'v.voucher_order_item_id')
            ->selectRaw('COALESCE(SUM(COALESCE(v.face_value, oi.unit_price)), 0)');

        $wallet = DB::table('wallet as w')
            ->whereColumn('w.AgencyID', "$sale.AgencyID")
            ->whereColumn('w.customer_id', "$sale.user_id")
            ->whereColumn('w.RefrenceNo', $reference)
            ->where("$sale.is_cash", 0)
            ->where('w.PlanType', 10)->where('w.PType', 'DR')
            ->selectRaw('CASE WHEN COUNT(*) = 0 THEN 0
                WHEN COUNT(*) = 1 AND MAX(w.approved) = 1 THEN MAX(w.amount) END');

        return ['wallet_debit' => $wallet, 'coin_debit' => $coins, 'voucher_value' => $voucher];
    }

    public static function paidAmount(object $sale): ?string
    {
        if (strtolower((string) $sale->sale_status) !== 'completed' || $sale->order_amount === null) {
            return null;
        }

        $paid = ReferralService::paise((string) $sale->order_amount)
            - ReferralService::paise((string) ($sale->discountCust ?? 0));
        if ((int) $sale->is_cash !== 1 && $paid !== 0) {
            if (!$sale->sale_ref || $sale->wallet_debit === null) {
                return null;
            }
            $debit = ReferralService::paise((string) $sale->wallet_debit);
            $debit += ReferralService::paise((string) $sale->coin_debit);
            // Coins count toward payment. A redeemed voucher reduces the amount due.
            if ($debit + ReferralService::paise((string) $sale->voucher_value) !== $paid) {
                return null;
            }
            $paid = $debit;
        }

        return $paid < 0 ? null : sprintf('%d.%02d', intdiv($paid, 100), $paid % 100);
    }

    public function render(object $sale): string
    {
        $amount = self::paidAmount($sale);
        if ($amount === null) {
            throw new RuntimeException('Unable to confirm payment total');
        }
        $amount = preg_replace('/(\d)(?=(?:\d{2})*\d{3}\.)/', '$1,', $amount);
        $pdf = new Mpdf(['format' => 'A5', 'tempDir' => storage_path('app/mpdf'),
            'margin_left' => 0, 'margin_right' => 0, 'margin_top' => 0, 'margin_bottom' => 0]);
        $pdf->SetTitle('Payment receipt');
        $pdf->SetAutoPageBreak(false);
        $pdf->AddPage();
        $pdf->Image(resource_path('views/reward-bill-frame.svg'), 0, 0, 148, 210, 'svg');
        $pdf->WriteHTML(view('reward-bill', compact('sale', 'amount'))->render());

        return $pdf->Output('', 'S');
    }
}
