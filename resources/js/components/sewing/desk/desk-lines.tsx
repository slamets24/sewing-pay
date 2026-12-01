import { Card } from '@/components/ui/card';
import { ConfirmButton } from '@/components/confirm-button';
import { ReportDefectSheet } from '@/components/sewing/desk/defect-sheets';
import { QtyStepper } from '@/components/sewing/qty-stepper';
import { Button } from '@/components/ui/button';
import { daysUntil, dueLabel, variantLabel } from '@/lib/format';
import { cn } from '@/lib/utils';
import { floorActions } from '@/services/floor-actions';
import type { PickupItemRecord, RevisionPartRecord, WorkOrderItemRecord } from '@/types/sewing';
import { PackageCheck, Shirt, TriangleAlert, Undo2 } from 'lucide-react';
import { useState } from 'react';

export function DeskHoldingLine({ item, revisionParts }: { item: PickupItemRecord; revisionParts: RevisionPartRecord[] }) {
    const [custom, setCustom] = useState<number | null>(null);
    const [busy, setBusy] = useState(false);

    const deliverableQty = item.deliverable_qty ?? item.remaining_qty;
    const blockedRevisionQty = item.blocked_revision_qty ?? 0;
    const inProgressRevisionQty = item.in_progress_revision_qty ?? 0;
    const hasBlockedRevisions = blockedRevisionQty > 0;
    const hasInProgressRevisions = inProgressRevisionQty > 0;

    const deliver = (qty: number) =>
        floorActions.send(
            'post',
            route('deliveries.store', item.id),
            { qty },
            {
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onSuccess: () => setCustom(null),
            },
        );

    return (
        <Card asChild>
            <div className="group flex flex-col gap-2.5 border border-border/60 bg-card p-4 transition-all duration-200 hover:border-primary/40 hover:shadow-xs">
                <div className="flex items-start justify-between gap-3">
                    <div className="min-w-0 flex-1">
                        <p className="font-bold text-sm text-foreground truncate">{item.article_name}</p>
                        <p className="text-xs text-muted-foreground font-semibold mt-0.5">{variantLabel(item.color, item.size)}</p>
                        <p className="text-[11px] text-muted-foreground mt-1">
                            WO: {item.work_order_number} · Diambil {item.age_days === 0 ? 'hari ini' : `${item.age_days} hari lalu`}
                        </p>
                        {hasBlockedRevisions && (
                            <p className="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-rose-600 bg-rose-500/10 px-2 py-0.5 rounded-md">
                                <TriangleAlert className="size-3" />
                                {blockedRevisionQty} pcs menunggu bahan
                            </p>
                        )}
                        {hasInProgressRevisions && (
                            <p className="mt-1.5 inline-flex items-center gap-1 text-[11px] font-semibold text-amber-600 bg-amber-500/10 px-2 py-0.5 rounded-md">
                                <Shirt className="size-3" />
                                {inProgressRevisionQty} pcs perbaikan revisi (siap setor)
                            </p>
                        )}
                    </div>
                    <div className="text-right shrink-0">
                        <p className="font-display text-2xl leading-none font-black tabular text-emerald-600 dark:text-emerald-400">{deliverableQty}</p>
                        <p className="text-[11px] text-muted-foreground font-medium mt-0.5">
                            siap setor {hasBlockedRevisions ? `(total ${item.remaining_qty} pcs)` : `dari ${item.qty} pcs`}
                        </p>
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-1.5 pt-1">
                    {custom === null ? (
                        <>
                            <Button
                                size="sm"
                                onClick={() => deliver(deliverableQty)}
                                disabled={busy || deliverableQty <= 0}
                                className="h-8.5 gap-1.5 text-xs font-bold bg-emerald-600 hover:bg-emerald-700 text-white transition-all "
                            >
                                <PackageCheck className="size-3.5" />
                                Setor Semua ({deliverableQty})
                            </Button>
                            {deliverableQty > 1 && (
                                <Button
                                    size="sm"
                                    variant="outline"
                                    onClick={() => setCustom(1)}
                                    disabled={busy}
                                    className="h-8.5 text-xs font-semibold hover:border-primary transition-all "
                                >
                                    Sebagian
                                </Button>
                            )}
                            <ReportDefectSheet
                                item={{
                                    ...item,
                                    remaining_qty: deliverableQty,
                                }}
                                revisionParts={revisionParts}
                                trigger={
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        disabled={busy || deliverableQty <= 0}
                                        className="h-8.5 text-xs text-rose-600 hover:text-rose-700 hover:bg-rose-50 dark:hover:bg-rose-950/30 transition-all "
                                    >
                                        <TriangleAlert className="size-3.5 mr-1" />
                                        Cacat
                                    </Button>
                                }
                            />
                            {item.can_cancel && (
                                <ConfirmButton
                                    confirmLabel="Batal Ambil"
                                    idleClassName="text-muted-foreground hover:text-destructive h-8.5 px-2.5 text-xs rounded-xl"
                                    disabled={busy}
                                    onConfirm={() => floorActions.send('post', route('pickup-items.cancel', item.id))}
                                >
                                    <Undo2 className="size-3" />
                                    Salah ambil
                                </ConfirmButton>
                            )}
                        </>
                    ) : (
                        <div className="flex items-center gap-2">
                            <QtyStepper value={custom} min={1} max={deliverableQty} onChange={setCustom} label="Jumlah setor" />
                            <Button
                                size="sm"
                                onClick={() => deliver(custom)}
                                disabled={busy}
                                className="h-8.5 text-xs font-bold bg-emerald-600 hover:bg-emerald-700 text-white"
                            >
                                Setor {custom}
                            </Button>
                            <Button size="sm" variant="ghost" onClick={() => setCustom(null)} className="h-8.5 text-xs">
                                Batal
                            </Button>
                        </div>
                    )}
                </div>
            </div>
        </Card>
    );
}

type DeskVariantRowProps = {
    /** Same article · colour · size, most urgent WO first. */
    items: WorkOrderItemRecord[];
    /** Pieces of this variant in the basket (all WOs together). */
    qty: number;
    onQty: (qty: number) => void;
    /** Hide the article name when the row sits under its article's header. */
    showArticle?: boolean;
};

/** "AZP - 341" from "WO AZP - 341". */
const shortWo = (number: string | null) => (number ?? '-').replace(/^WO\s*/i, '');

/**
 * One colour/size on the quick desk, one compact row. Per artikel the row covers every WO that has this variant
 * and lists them ("AZP - 341: 3 · LOKA - 387: 4"); pieces come from the most urgent WO first.
 * Tap the row (or +1) to add a piece, "Semua" takes all; once picked, a stepper replaces the buttons.
 */
export function DeskVariantRow({ items, qty, onQty, showArticle = false }: DeskVariantRowProps) {
    const first = items[0];
    const stock = items.reduce((sum, item) => sum + item.available_qty, 0);
    const selected = qty > 0;
    const due = dueLabel(first.due_at);
    const overdue = first.due_at ? daysUntil(first.due_at) < 0 : false;
    const variant = variantLabel(first.color, first.size) || 'Tanpa varian';

    // Where the pieces come from (or would come from): most urgent WO first.
    let remaining = qty;
    const sources = items.map((item) => {
        const take = Math.min(item.available_qty, remaining);
        remaining -= take;
        return { item, take };
    });

    return (
        <div
            className={cn(
                'flex items-center gap-2 rounded-lg border px-2.5 py-1.5 transition-colors',
                selected ? 'border-primary bg-primary/10 ring-1 ring-primary/20' : 'border-border/60 bg-card hover:border-primary/40',
            )}
        >
            <button
                type="button"
                onClick={() => onQty(Math.min(stock, qty + 1))}
                disabled={qty >= stock}
                className="min-w-0 flex-1 py-0.5 text-left disabled:cursor-default"
                aria-label={`Tambah 1 ${first.article_name} ${variant}`}
            >
                <p className="truncate text-sm font-bold text-foreground">
                    {showArticle && <span>{first.article_name} · </span>}
                    <span>{variant}</span>
                    <span className="font-semibold text-muted-foreground"> · stok </span>
                    <span className="font-extrabold text-stage-ready">{stock}</span>
                </p>
                {/* Wraps instead of cutting off, so every WO of this variant stays readable. */}
                <p className="text-xs text-muted-foreground wrap-anywhere">
                    {due && <span className={cn(overdue && 'font-semibold text-destructive')}>{due} · </span>}
                    {selected
                        ? `ambil dari ${sources.filter((source) => source.take > 0).map((source) => `${shortWo(source.item.work_order_number)} (${source.take})`).join(', ')}`
                        : items.map((item) => (items.length > 1 ? `${shortWo(item.work_order_number)}: ${item.available_qty}` : shortWo(item.work_order_number))).join(' · ')}
                </p>
            </button>

            {selected ? (
                <div className="flex shrink-0 items-center gap-1.5">
                    <QtyStepper value={qty} min={0} max={stock} onChange={onQty} label={`Jumlah ${first.article_name} ${variant}`} className="gap-1 [&_button]:size-8 [&_input]:h-8 [&_input]:w-12" />
                    {qty < stock && (
                        <Button size="sm" variant="outline" className="h-8 px-2 text-xs font-semibold" onClick={() => onQty(stock)}>
                            Semua
                        </Button>
                    )}
                </div>
            ) : (
                <div className="flex shrink-0 items-center gap-1.5">
                    <Button size="sm" variant="outline" className="h-8 px-2.5 text-xs font-semibold hover:border-primary hover:text-primary" onClick={() => onQty(1)}>
                        +1
                    </Button>
                    {stock > 1 && (
                        <Button size="sm" variant="secondary" className="h-8 px-2.5 text-xs font-bold" onClick={() => onQty(stock)}>
                            Semua {stock}
                        </Button>
                    )}
                </div>
            )}
        </div>
    );
}
