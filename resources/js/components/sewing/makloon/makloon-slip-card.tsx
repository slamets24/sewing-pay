import { ConfirmButton } from "@/components/confirm-button";
import { PayoutStatusBadge } from "@/components/sewing/payout/payout-status-badge";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import {
    groupedLines,
    itemName,
    makloonSlipText,
    makloonWhatsappUrl,
} from "@/domain/payout/makloon-slip-text";
import { daysUntil, formatDate, formatDateTime, formatIdr } from "@/lib/format";
import { cn } from "@/lib/utils";
import { floorActions } from "@/services/floor-actions";
import type { MakloonPieceRow, MakloonSlipRecord } from "@/types/sewing";
import {
    CircleCheck,
    Hand,
    MessageCircle,
    PackageCheck,
    Save,
    Shirt,
} from "lucide-react";
import { useState, type ReactNode } from "react";

type MakloonSlipCardProps = {
    slip: MakloonSlipRecord;
    periodLabel: string;
    /** Draft pencairan: penyesuaian boleh diubah dan slip boleh ditandai dibayar. */
    editable: boolean;
};

/** Slip satu makloon: bayaran dari setoran periode itu, plus rekap ambilan dan sisa di tangan. */
export function MakloonSlipCard({
    slip,
    periodLabel,
    editable,
}: MakloonSlipCardProps) {
    const waText = makloonSlipText(slip, periodLabel);
    const lines = groupedLines(slip);

    return (
        <Card asChild>
            <article
                className={cn(
                    "flex flex-col gap-4 border border-t-4 bg-card p-4",
                    slip.is_paid
                        ? "border-t-stage-done"
                        : "border-t-stage-ready",
                )}
            >
                <header className="flex flex-wrap items-start justify-between gap-2">
                    <div className="min-w-0">
                        <h3 className="text-xl font-bold">
                            {slip.tailor.name}
                        </h3>
                        <p className="text-sm text-muted-foreground">
                            {[slip.tailor.code, slip.code]
                                .filter(Boolean)
                                .join(" · ")}
                            {slip.paid_at && (
                                <> · dibayar {formatDateTime(slip.paid_at)}</>
                            )}
                        </p>
                    </div>
                    <PayoutStatusBadge
                        status={slip.is_paid ? "paid" : "draft"}
                        label={slip.is_paid ? "Dibayar" : "Belum dibayar"}
                    />
                </header>

                <div className="flex flex-wrap items-end justify-between gap-2">
                    <div>
                        <p className="text-xs font-medium text-muted-foreground">
                            Dibayar
                        </p>
                        <p className="font-display text-3xl leading-none font-bold tabular">
                            {formatIdr(slip.net_amount)}
                        </p>
                    </div>
                    {slip.adjustment_amount !== 0 && (
                        <p className="text-sm text-muted-foreground">
                            Setoran {formatIdr(slip.gross_amount)} ·{" "}
                            {slip.adjustment_amount < 0
                                ? "potongan"
                                : "tambahan"}{" "}
                            {formatIdr(Math.abs(slip.adjustment_amount))}
                        </p>
                    )}
                </div>

                <div className="grid grid-cols-3 gap-2 text-center">
                    <Figure
                        icon={PackageCheck}
                        label="Disetor"
                        qty={slip.delivered_qty}
                    />
                    <Figure icon={Hand} label="Diambil" qty={slip.picked_qty} />
                    <Figure
                        icon={Shirt}
                        label="Di tangan"
                        qty={slip.holding_qty}
                        highlight={slip.holding_qty > 0}
                    />
                </div>

                <Details
                    title={`Rincian setoran (${slip.delivered_qty} pcs)`}
                    empty="Belum ada setoran di periode ini."
                    count={lines.length}
                >
                    {lines.map((group) => (
                        <li
                            key={group.name + group.rate}
                            className="flex justify-between gap-3"
                        >
                            <span className="min-w-0">
                                {group.name}
                                <span className="text-muted-foreground">
                                    {" "}
                                    · {group.qty} × {formatIdr(group.rate)}
                                </span>
                            </span>
                            <span className="shrink-0 font-semibold tabular">
                                {formatIdr(group.subtotal)}
                            </span>
                        </li>
                    ))}
                </Details>
                <Details
                    title={`Diambil periode ini (${slip.picked_qty} pcs)`}
                    empty="Tidak ada ambilan di periode ini."
                    count={slip.picked.length}
                >
                    <PieceRows rows={slip.picked} sinceLabel="diambil" />
                </Details>
                <Details
                    title={`Masih di tangan (${slip.holding_qty} pcs)`}
                    empty="Tidak ada barang di tangan."
                    count={slip.holding.length}
                >
                    <PieceRows rows={slip.holding} sinceLabel="sejak" showAge />
                </Details>

                {editable && !slip.is_paid && <AdjustmentForm slip={slip} />}
                {!editable && slip.notes && (
                    <p className="text-sm text-muted-foreground">
                        Catatan: {slip.notes}
                    </p>
                )}

                <div className="mt-auto flex flex-wrap gap-2">
                    <Button asChild variant="outline">
                        <a
                            href={makloonWhatsappUrl(
                                slip.tailor.whatsapp_number,
                                waText,
                            )}
                            target="_blank"
                            rel="noreferrer"
                        >
                            <MessageCircle />
                            Kirim rekap WA
                        </a>
                    </Button>
                    {editable && !slip.is_paid && (
                        <ConfirmButton
                            variant="default"
                            confirmLabel={`Ya, ${formatIdr(slip.net_amount)} sudah dibayar`}
                            onConfirm={() =>
                                floorActions.send(
                                    "post",
                                    route("makloon-slips.paid", slip.id),
                                )
                            }
                        >
                            <CircleCheck />
                            Tandai dibayar
                        </ConfirmButton>
                    )}
                </div>
            </article>
        </Card>
    );
}

function Figure({
    icon: Icon,
    label,
    qty,
    highlight = false,
}: {
    icon: typeof Shirt;
    label: string;
    qty: number;
    highlight?: boolean;
}) {
    return (
        <div
            className={cn(
                "rounded-lg bg-muted/60 px-2 py-2",
                highlight && "bg-stage-sewing/12 text-stage-sewing",
            )}
        >
            <Icon className="mx-auto size-4" aria-hidden />
            <p className="text-lg leading-tight font-bold tabular">{qty}</p>
            <p className="text-xs">{label}</p>
        </div>
    );
}

function Details({
    title,
    empty,
    count,
    children,
}: {
    title: string;
    empty: string;
    count: number;
    children: ReactNode;
}) {
    return (
        <details
            open={count > 0 && count <= 4}
            className="rounded-lg border px-3 py-2"
        >
            <summary className="cursor-pointer text-sm font-semibold select-none">
                {title}
            </summary>
            {count > 0 ? (
                <ul className="mt-2 flex flex-col gap-1.5 text-sm">
                    {children}
                </ul>
            ) : (
                <p className="mt-2 text-sm text-muted-foreground">{empty}</p>
            )}
        </details>
    );
}

function PieceRows({
    rows,
    sinceLabel,
    showAge = false,
}: {
    rows: MakloonPieceRow[];
    sinceLabel: string;
    showAge?: boolean;
}) {
    return (
        <>
            {rows.map((row, index) => {
                const age = row.since ? -daysUntil(row.since) : null;

                return (
                    <li key={index} className="flex justify-between gap-3">
                        <span className="min-w-0">
                            {itemName(
                                row.wo_number,
                                row.article,
                                row.color,
                                row.size,
                            )}
                            {row.since && (
                                <span
                                    className={cn(
                                        "text-muted-foreground",
                                        showAge &&
                                            age !== null &&
                                            age > 14 &&
                                            "font-semibold text-stage-revision",
                                    )}
                                >
                                    {" "}
                                    · {sinceLabel} {formatDate(row.since)}
                                    {showAge &&
                                        age !== null &&
                                        age > 0 &&
                                        ` (${age} hari)`}
                                </span>
                            )}
                        </span>
                        <span className="shrink-0 font-semibold tabular">
                            {row.qty} pcs
                        </span>
                    </li>
                );
            })}
        </>
    );
}

/** Potongan (mis. kancing hilang) atau tambahan untuk slip ini; ikut tersimpan saat draft dihitung ulang. */
function AdjustmentForm({ slip }: { slip: MakloonSlipRecord }) {
    const [kind, setKind] = useState<"cut" | "add">(
        slip.adjustment_amount > 0 ? "add" : "cut",
    );
    const [amount, setAmount] = useState(Math.abs(slip.adjustment_amount));
    const [notes, setNotes] = useState(slip.notes ?? "");
    const [busy, setBusy] = useState(false);
    const value = kind === "cut" ? -amount : amount;
    const changed =
        value !== slip.adjustment_amount || notes !== (slip.notes ?? "");

    const save = () =>
        floorActions.send(
            "patch",
            route("makloon-slips.update", slip.id),
            { adjustment_amount: value, notes: notes || null },
            { onStart: () => setBusy(true), onFinish: () => setBusy(false) },
        );

    return (
        <div className="flex flex-wrap items-end gap-2 rounded-lg bg-muted/40 p-3">
            <div
                className="flex rounded-md bg-muted p-0.5 text-xs font-semibold"
                role="group"
                aria-label="Jenis penyesuaian"
            >
                {(["cut", "add"] as const).map((option) => (
                    <button
                        key={option}
                        type="button"
                        aria-pressed={kind === option}
                        onClick={() => setKind(option)}
                        className={cn(
                            "h-8 rounded px-2.5",
                            kind === option
                                ? "bg-card shadow-xs"
                                : "text-muted-foreground",
                        )}
                    >
                        {option === "cut" ? "Potongan" : "Tambahan"}
                    </button>
                ))}
            </div>
            <Input
                type="number"
                min={0}
                step={500}
                value={amount || ""}
                placeholder="Rp"
                aria-label="Jumlah penyesuaian"
                onChange={(event) =>
                    setAmount(Math.max(0, Number(event.target.value) || 0))
                }
                className="h-9 w-28 tabular"
            />
            <Input
                value={notes}
                maxLength={500}
                placeholder="Keterangan"
                aria-label="Keterangan penyesuaian"
                onChange={(event) => setNotes(event.target.value)}
                className="h-9 min-w-32 flex-1"
            />
            <Button
                type="button"
                size="sm"
                className="h-9"
                onClick={save}
                disabled={busy || !changed}
            >
                <Save />
                Simpan
            </Button>
        </div>
    );
}
