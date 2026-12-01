import { Card } from '@/components/ui/card';
import { QtyBar } from '@/components/sewing/qty-bar';
import { ToneBadge } from '@/components/sewing/tone-badge';
import { dueLabel, formatDate } from '@/lib/format';
import { cn } from '@/lib/utils';
import type { WorkOrderSummary } from '@/types/sewing';
import { Link } from '@inertiajs/react';
import { CalendarClock, ChevronRight } from 'lucide-react';

/** One WO in a list: number, deadline, articles and where its pieces are. */
export function WorkOrderCard({ workOrder, compact = false }: { workOrder: WorkOrderSummary; compact?: boolean }) {
    const due = dueLabel(workOrder.due_at);

    return (
        <Card asChild>
            <Link
                href={route('work-orders.show', workOrder.id)}
                className={cn(
                    'group flex min-w-0 flex-col gap-3.5 border border-border bg-card p-4.5 transition-colors hover:border-foreground/30 hover:bg-muted/20 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none',
                    workOrder.is_overdue && 'border-stage-revision/60 ring-1 ring-stage-revision/20 bg-stage-revision/[0.02]',
                )}
            >
                <div className="flex flex-wrap items-start gap-2">
                    <div className="min-w-0 flex-1">
                        <p className="font-display text-2xl leading-tight font-bold">{workOrder.number}</p>
                        <p className="truncate text-sm text-muted-foreground">{[workOrder.channel, workOrder.category, formatDate(workOrder.ordered_at)].filter(Boolean).join(' · ')}</p>
                    </div>
                    <ChevronRight className="mt-1 size-6 text-muted-foreground transition-transform group-hover:translate-x-0.5" />
                </div>

                <div className="flex flex-wrap gap-2">
                    {workOrder.is_done ? (
                        <ToneBadge tone="done">Selesai jahit</ToneBadge>
                    ) : (
                        due && (
                            <ToneBadge tone={workOrder.is_overdue ? 'revision' : 'neutral'}>
                                <CalendarClock className="size-4" />
                                {due}
                            </ToneBadge>
                        )
                    )}
                    {workOrder.is_opening_stock && <ToneBadge tone="ready">Stok awal</ToneBadge>}
                    {workOrder.packing_hidden && <ToneBadge tone="revision">Nonaktif di packing</ToneBadge>}
                    {!workOrder.packing_hidden && workOrder.packing_done && !workOrder.is_done && <ToneBadge tone="qc">Selesai di packing</ToneBadge>}
                    {workOrder.from_packing && <ToneBadge tone="shipped">Dari Packing</ToneBadge>}
                </div>

                {!compact && workOrder.article_names.length > 0 && <p className="line-clamp-2 text-base font-medium">{workOrder.article_names.join(', ')}</p>}

                <QtyBar breakdown={workOrder} />
                <p className="text-sm text-muted-foreground tabular">
                    <span className="font-bold text-foreground">{workOrder.delivered_qty}</span> / {workOrder.planned_qty} pcs selesai
                    {workOrder.available_qty > 0 && ` · ${workOrder.available_qty} di gudang`}
                    {workOrder.sewing_internal_qty > 0 && ` · ${workOrder.sewing_internal_qty} di penjahit`}
                    {workOrder.sewing_makloon_qty > 0 && ` · ${workOrder.sewing_makloon_qty} di makloon`}
                </p>
            </Link>
        </Card>
    );
}
