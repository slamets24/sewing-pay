import { EmptyState } from "@/components/empty-state";
import {
    CreatePayoutForm,
    type NextPayoutPeriod,
} from "@/components/sewing/payout/create-payout-form";
import { PayoutCard } from "@/components/sewing/payout/payout-card";
import { PageIntro, Section } from "@/components/sewing/section";
import { StatTile } from "@/components/sewing/stat-tile";
import { Button } from "@/components/ui/button";
import { PayoutRecord } from "@/domain/payout/payout-record";
import AppLayout from "@/layouts/app-layout";
import { formatIdr } from "@/lib/format";
import type { PayoutSummary } from "@/types/sewing";
import { Link } from "@inertiajs/react";
import {
    BarChart3,
    CalendarPlus,
    History,
    Receipt,
    Shirt,
    Wallet,
} from "lucide-react";

type MakloonPayoutIndexProps = {
    payouts: PayoutSummary[];
    hasDraft: boolean;
    nextPeriod: NextPayoutPeriod;
    oldestUnpaidDate: string | null;
    unpaid: { amount: number; qty: number; holding_qty: number };
    legacyPaymentsCount: number;
};

/** Pencairan makloon per periode, seperti Gaji Penjahit internal (tanpa HR). */
export default function MakloonPayoutIndex({
    payouts,
    hasDraft,
    nextPeriod,
    oldestUnpaidDate,
    unpaid,
    legacyPaymentsCount,
}: MakloonPayoutIndexProps) {
    const draft = hasDraft ? PayoutRecord.draftOf(payouts) : null;

    return (
        <AppLayout title="Pembayaran makloon" shortTitle="Makloon">
            <PageIntro
                hideTextOnPhone
                actions={
                    <>
                        <Button asChild variant="outline">
                            <Link href={route("makloon-stats.index")}>
                                <BarChart3 />
                                Statistik makloon
                            </Link>
                        </Button>
                        <Button asChild variant="ghost">
                            <Link href={route("makloon-payments.index")}>
                                <Receipt />
                                Bayar per setoran
                                {legacyPaymentsCount > 0
                                    ? ` (${legacyPaymentsCount})`
                                    : ""}
                            </Link>
                        </Button>
                    </>
                }
            >
                Pilih periode, sistem menghitung slip tiap makloon: setoran
                periode itu (yang dibayar), apa saja yang diambil, dan sisa di
                tangan. Tidak dikirim ke HR.
            </PageIntro>

            <div className="mb-5 grid grid-cols-2 gap-3 xl:grid-cols-3">
                <StatTile
                    label="Belum dibayar"
                    value={formatIdr(unpaid.amount)}
                    hint={`${unpaid.qty} pcs sudah disetor`}
                    icon={Wallet}
                    tone="primary"
                />
                <StatTile
                    label="Masih di tangan makloon"
                    value={`${unpaid.holding_qty} pcs`}
                    hint="Sudah diambil, belum disetor"
                    icon={Shirt}
                    tone="sewing"
                />
            </div>

            <div className="flex flex-col gap-5">
                <Section title="Buat pencairan makloon" icon={CalendarPlus}>
                    <CreatePayoutForm
                        hasDraft={hasDraft}
                        draft={draft}
                        nextPeriod={nextPeriod}
                        oldestUnpaidDate={oldestUnpaidDate}
                        storeRoute="makloon-payouts.store"
                        showRoute="makloon-payouts.show"
                        notesPlaceholder="Misal: bayar Sabtu minggu pertama"
                    />
                </Section>

                <Section
                    title="Riwayat pencairan makloon"
                    icon={History}
                    description={
                        payouts.length > 0
                            ? `${payouts.length} pencairan terakhir`
                            : undefined
                    }
                >
                    {payouts.length === 0 ? (
                        <EmptyState>
                            <Wallet className="size-8" aria-hidden />
                            <p className="text-base">
                                Belum ada pencairan makloon. Buat yang pertama
                                di atas.
                            </p>
                        </EmptyState>
                    ) : (
                        <div className="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                            {payouts.map((payout) => (
                                <PayoutCard
                                    key={payout.id}
                                    payout={payout}
                                    href={route(
                                        "makloon-payouts.show",
                                        payout.id,
                                    )}
                                    peopleLabel="makloon"
                                />
                            ))}
                        </div>
                    )}
                </Section>
            </div>
        </AppLayout>
    );
}
