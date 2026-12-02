import { ConfirmButton } from "@/components/confirm-button";
import { EmptyState } from "@/components/empty-state";
import { MakloonSlipCard } from "@/components/sewing/makloon/makloon-slip-card";
import { PageIntro } from "@/components/sewing/section";
import { StatTile } from "@/components/sewing/stat-tile";
import { Alert, AlertTitle } from "@/components/ui/alert";
import { Button } from "@/components/ui/button";
import AppLayout from "@/layouts/app-layout";
import { formatDateTime, formatIdr } from "@/lib/format";
import { floorActions } from "@/services/floor-actions";
import type { MakloonSlipRecord, PayoutSummary } from "@/types/sewing";
import { Link } from "@inertiajs/react";
import {
    ArrowLeft,
    CircleCheck,
    Clock,
    ListChecks,
    RefreshCw,
    Shirt,
    Trash2,
    Users,
    Wallet,
} from "lucide-react";

type MakloonPayoutShowProps = {
    payout: PayoutSummary;
    slips: MakloonSlipRecord[];
};

export default function MakloonPayoutShow({
    payout,
    slips,
}: MakloonPayoutShowProps) {
    const periodLabel = payout.period_label ?? payout.cutoff_date;
    const unpaid = slips.filter((slip) => !slip.is_paid);
    const unpaidAmount = unpaid.reduce((sum, slip) => sum + slip.net_amount, 0);
    const holdingQty = slips.reduce((sum, slip) => sum + slip.holding_qty, 0);
    const anyPaid = unpaid.length < slips.length;

    return (
        <AppLayout
            title={`Pencairan makloon ${payout.code}`}
            shortTitle={payout.code}
        >
            <PageIntro
                actions={
                    <Button asChild variant="outline">
                        <Link href={route("makloon-payouts.index")}>
                            <ArrowLeft />
                            Semua pencairan makloon
                        </Link>
                    </Button>
                }
            >
                Periode{" "}
                <span className="font-semibold text-foreground">
                    {periodLabel}
                </span>
                {payout.generated_at && (
                    <> · dihitung {formatDateTime(payout.generated_at)}</>
                )}
            </PageIntro>

            <div className="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4">
                <StatTile
                    label="Total dibayar"
                    value={formatIdr(payout.total_amount)}
                    hint={
                        unpaid.length > 0
                            ? `Belum dibayar ${formatIdr(unpaidAmount)}`
                            : undefined
                    }
                    icon={Wallet}
                    tone="primary"
                />
                <StatTile
                    label="Makloon"
                    value={payout.total_tailors}
                    hint={`${payout.paid_slips_count}/${payout.slips_count} slip dibayar`}
                    icon={Users}
                    tone="ready"
                />
                <StatTile
                    label="Disetor"
                    value={`${payout.total_qty} pcs`}
                    icon={ListChecks}
                    tone="sewing"
                />
                <StatTile
                    label="Masih di tangan"
                    value={`${holdingQty} pcs`}
                    hint="Saat slip dihitung"
                    icon={Shirt}
                    tone={payout.is_draft ? "neutral" : "done"}
                />
            </div>

            <div className="flex flex-col gap-5">
                {payout.notes && (
                    <p className="rounded-lg border bg-card px-4 py-3 text-base">
                        <span className="font-semibold">Catatan:</span>{" "}
                        {payout.notes}
                    </p>
                )}

                {payout.is_draft ? (
                    <div className="flex flex-wrap gap-2">
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() =>
                                floorActions.send(
                                    "post",
                                    route(
                                        "makloon-payouts.regenerate",
                                        payout.id,
                                    ),
                                )
                            }
                        >
                            <RefreshCw />
                            Hitung ulang
                        </Button>
                        {unpaid.length > 0 && (
                            <ConfirmButton
                                variant="default"
                                confirmLabel={`Ya, ${formatIdr(unpaidAmount)} sudah dibayar semua`}
                                onConfirm={() =>
                                    floorActions.send(
                                        "post",
                                        route(
                                            "makloon-payouts.paid",
                                            payout.id,
                                        ),
                                    )
                                }
                            >
                                <CircleCheck />
                                Tandai semua dibayar
                            </ConfirmButton>
                        )}
                        {!anyPaid && (
                            <ConfirmButton
                                confirmLabel="Ya, hapus draft"
                                idleClassName="text-muted-foreground"
                                onConfirm={() =>
                                    floorActions.send(
                                        "delete",
                                        route(
                                            "makloon-payouts.destroy",
                                            payout.id,
                                        ),
                                    )
                                }
                            >
                                <Trash2 />
                                Hapus draft
                            </ConfirmButton>
                        )}
                        <p className="flex w-full items-center gap-1.5 text-sm text-muted-foreground">
                            <Clock className="size-4" aria-hidden />
                            Ada setoran baru? Tekan Hitung ulang. Potongan dan
                            catatan yang sudah diisi tetap tersimpan.
                        </p>
                    </div>
                ) : (
                    <Alert className="border-stage-done/40 bg-stage-done/10 text-base">
                        <CircleCheck />
                        <AlertTitle className="line-clamp-none text-base font-bold">
                            Pencairan makloon ini sudah dibayar semua
                            {payout.paid_at
                                ? ` (${formatDateTime(payout.paid_at)})`
                                : ""}
                            .
                        </AlertTitle>
                    </Alert>
                )}

                {slips.length === 0 ? (
                    <EmptyState>
                        <Wallet className="size-8" aria-hidden />
                        <p className="text-base">
                            Tidak ada setoran, ambilan, atau barang di tangan
                            makloon untuk periode ini.
                        </p>
                    </EmptyState>
                ) : (
                    <div className="grid gap-4 md:grid-cols-2 2xl:grid-cols-3">
                        {slips.map((slip) => (
                            <MakloonSlipCard
                                key={slip.id}
                                slip={slip}
                                periodLabel={periodLabel}
                                editable={payout.is_draft}
                            />
                        ))}
                    </div>
                )}
            </div>
        </AppLayout>
    );
}
