<?php

namespace App\Services\Sewing;

use App\Models\PayoutSlip;

/** Builds a wa.me link that sends the tailor their slip summary and public slip link. */
class PayoutSlipWhatsappService
{
    public function url(PayoutSlip $slip): ?string
    {
        $slip->loadMissing(['tailor', 'payout']);
        $phone = $this->normalizePhone((string) $slip->tailor->whatsapp_number);

        if (! $phone) {
            return null;
        }

        // Isi pesan dari template di Pengaturan › Pesan WA slip gaji.
        $message = app(OpsewSettings::class)->renderSlipMessage([
            'nama' => $slip->tailor->name,
            'kode' => $slip->payout->code,
            'tanggal' => $slip->payout->cutoff_date->format('d/m/Y'),
            'periode' => $slip->payout->periodLabel(),
            'qty' => $slip->qty,
            'total' => number_format($slip->net_amount, 0, ',', '.'),
            'link' => $this->publicUrl($slip),
        ]);

        return 'https://wa.me/'.$phone.'?text='.rawurlencode($message);
    }

    public function publicUrl(PayoutSlip $slip): string
    {
        return route('payout-slips.public', [$slip->invoice_number, $slip->public_token]);
    }

    private function normalizePhone(string $phone): ?string
    {
        $digits = (string) preg_replace('/\D+/', '', $phone);

        return match (true) {
            $digits === '' => null,
            str_starts_with($digits, '0') => '62'.substr($digits, 1),
            default => $digits,
        };
    }
}
