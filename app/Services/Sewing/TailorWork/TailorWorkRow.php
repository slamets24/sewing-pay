<?php

namespace App\Services\Sewing\TailorWork;

use App\Enums\TailorWorkRowType;
use App\Enums\TailorWorkStatus;

/** One setoran / revisi / uang makan line. Carries no money fields by design. */
final class TailorWorkRow
{
    public function __construct(
        public readonly TailorWorkRowType $type,
        public readonly int $sourceId,
        public readonly string $occurredAt,
        public readonly ?string $workOrderNumber,
        public readonly ?int $articleId,
        public readonly ?string $articleName,
        public readonly ?string $color,
        public readonly ?string $size,
        public readonly int $qty,
        public readonly ?string $detail,
        public readonly TailorWorkStatus $status,
        public readonly ?string $invoiceNumber,
        public readonly ?int $payoutId,
        public readonly ?string $payoutCode,
        public readonly ?string $periodStart,
        public readonly ?string $periodEnd,
        public readonly ?string $paidAt,
    ) {}

    public static function fromRecord(TailorWorkRowType $type, object $record): self
    {
        $status = TailorWorkStatus::fromSlip($record->slip_status, $record->hr_status);
        $grouped = $status !== TailorWorkStatus::NotOnSlip;

        return new self(
            type: $type,
            sourceId: (int) $record->id,
            occurredAt: (string) $record->occurred_at,
            workOrderNumber: $record->wo_number,
            articleId: $record->article_id === null ? null : (int) $record->article_id,
            articleName: $record->article_name,
            color: $record->color,
            size: $record->size,
            qty: (int) $record->qty,
            detail: $record->detail,
            status: $status,
            invoiceNumber: $grouped ? $record->invoice_number : null,
            payoutId: $grouped ? (int) $record->payout_id : null,
            payoutCode: $grouped ? $record->payout_code : null,
            periodStart: $grouped ? self::day($record->period_start) : null,
            periodEnd: $grouped ? self::day($record->cutoff_date) : null,
            paidAt: $grouped ? self::day($record->paid_at) : null,
        );
    }

    public function date(): string
    {
        return self::day($this->occurredAt);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => $this->type->value.':'.$this->sourceId,
            'date' => $this->date(),
            'type' => $this->type->value,
            'wo_number' => $this->workOrderNumber,
            'article_id' => $this->articleId,
            'article' => $this->articleName,
            'color' => $this->color,
            'size' => $this->size,
            'qty' => $this->qty,
            'unit' => $this->type->unit(),
            'detail' => $this->detail,
            'status' => $this->status->value,
            'invoice_number' => $this->invoiceNumber,
        ];
    }

    private static function day(?string $value): ?string
    {
        return $value === null ? null : substr($value, 0, 10);
    }
}
