<?php

namespace App\Presenters;

use App\Models\MakloonPayment;
use App\Models\MakloonPaymentLine;
use App\Models\MakloonPayout;

class MakloonPayoutPresenter
{
    /**
     * Bentuknya sama dengan ringkasan gaji internal (PayoutSummary), supaya kartu & form bisa dipakai bersama.
     *
     * @return array<string, mixed>
     */
    public function summary(MakloonPayout $payout): array
    {
        return [
            'id' => $payout->id,
            'code' => $payout->code,
            'period_start' => $payout->period_start?->toDateString(),
            'cutoff_date' => $payout->cutoff_date->toDateString(),
            'period_label' => $payout->periodLabel(),
            'status' => $payout->status->value,
            'status_label' => $payout->status->label(),
            'is_draft' => $payout->isDraft(),
            'total_tailors' => $payout->total_tailors,
            'total_qty' => $payout->total_qty,
            'total_amount' => $payout->total_amount,
            'generated_at' => $payout->generated_at?->format('Y-m-d H:i'),
            'paid_at' => $payout->paid_at?->format('Y-m-d H:i'),
            'notes' => $payout->notes,
            'slips_count' => (int) ($payout->slips_count ?? $payout->slips->count()),
            'paid_slips_count' => (int) ($payout->paid_slips_count ?? $payout->slips->where('status', MakloonPayment::PAID)->count()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function slip(MakloonPayment $slip): array
    {
        $summary = $slip->summary ?? [];

        return [
            'id' => $slip->id,
            'code' => $slip->code,
            'status' => $slip->status,
            'is_paid' => $slip->isPaid(),
            'paid_at' => $slip->paid_at?->format('Y-m-d H:i'),
            'tailor' => [
                'id' => $slip->tailor->id,
                'name' => $slip->tailor->name,
                'code' => $slip->tailor->code,
                'whatsapp_number' => $slip->tailor->whatsapp_number,
            ],
            'delivered_qty' => $slip->total_qty,
            'picked_qty' => $slip->picked_qty,
            'holding_qty' => $slip->holding_qty,
            'gross_amount' => $slip->gross_amount,
            'adjustment_amount' => $slip->adjustment_amount,
            'net_amount' => $slip->net_amount,
            'payment_method' => $slip->payment_method,
            'notes' => $slip->notes,
            'lines' => $slip->lines
                ->sortBy('delivered_at')
                ->values()
                ->map(fn (MakloonPaymentLine $line) => [
                    'id' => $line->id,
                    'wo_number' => $line->wo_number,
                    'article' => $line->description,
                    'color' => $line->color,
                    'size' => $line->size,
                    'qty' => $line->qty,
                    'rate' => $line->rate,
                    'subtotal' => $line->subtotal,
                    'delivered_at' => $line->delivered_at->format('Y-m-d H:i'),
                ]),
            'picked' => array_values($summary['picked'] ?? []),
            'holding' => array_values($summary['holding'] ?? []),
        ];
    }
}
