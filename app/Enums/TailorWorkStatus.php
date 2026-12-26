<?php

namespace App\Enums;

use App\Models\Payout;

/** Where a piece of tailor work stands against payroll, as shown to the tailor (no money involved). */
enum TailorWorkStatus: string
{
    case NotOnSlip = 'belum_masuk_slip';
    case WaitingHrApproval = 'menunggu_acc_hr';
    case Paid = 'dibayar';

    /** Slip `paid` wins; a draft slip only counts once it was sent to HR (submitted/approved). */
    public static function fromSlip(?string $slipStatus, ?string $hrStatus): self
    {
        if ($slipStatus === null) {
            return self::NotOnSlip;
        }

        if ($slipStatus === PayoutStatus::Paid->value) {
            return self::Paid;
        }

        return in_array($hrStatus, [Payout::HR_SUBMITTED, Payout::HR_APPROVED], true)
            ? self::WaitingHrApproval
            : self::NotOnSlip;
    }
}
