import { Card } from '@/components/ui/card';
import { EmptyState } from '@/components/empty-state';
import { QtyBar } from '@/components/sewing/qty-bar';
import { PageIntro } from '@/components/sewing/section';
import { WaReportButton } from '@/components/sewing/work-order/wa-report-button';
import { WorkOrderCard } from '@/components/sewing/work-order/work-order-card';
import { reportBrands, workOrdersWaText } from '@/domain/work-order/wa-report';
import { DUE_FILTERS, WorkOrderBoard, type DueFilter, type WorkOrderTab } from '@/domain/work-order/work-order-tabs';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import { useCan } from '@/lib/abilities';
import { cn } from '@/lib/utils';
import type { WorkOrderSummary } from '@/types/sewing';
import { Link, router, usePoll } from '@inertiajs/react';
import { PlugZap, Plus, RefreshCw, Search } from 'lucide-react';
import { useMemo, useState, type FormEvent } from 'react';

type IndexProps = {
    filters: { status: 'open' | 'done'; search: string };
    workOrders: WorkOrderSummary[];
    packingConfigured: boolean;
};

export default function WorkOrderIndex({ filters, workOrders: allWorkOrders, packingConfigured }: IndexProps) {
    const [search, setSearch] = useState(filters.search);
    const [pulling, setPulling] = useState(false);
    const canManage = useCan()('work-orders.manage');

    // Tabs: Semua (berjalan) · per brand · Selesai. Filter: tenggat. Nearest deadline on top, newest WO at the bottom.
    const board = useMemo(() => new WorkOrderBoard(allWorkOrders), [allWorkOrders]);
    const tabs = board.tabs();
    const [chosenTab, setTab] = useState<WorkOrderTab>(filters.status === 'done' ? 'done' : 'open');
    const tab = tabs.some((option) => option.value === chosenTab) ? chosenTab : 'open';
    const [due, setDue] = useState<DueFilter>('all');
    const dueCounts = board.dueCounts(tab);
    const workOrders = useMemo(() => board.visible(tab, due), [board, tab, due]);
    const brand = WorkOrderBoard.brandOfTab(tab);

    // WO dari Packing (baru / diubah / dinonaktifkan) ikut muncul sendiri tiap 30 detik tanpa reload halaman.
    usePoll(30000, { only: ['workOrders'] });

    const pullFromPacking = () =>
        router.post(
            route('work-orders.pull-packing'),
            {},
            { preserveScroll: true, onStart: () => setPulling(true), onFinish: () => setPulling(false) },
        );

    const visit = (params: Partial<IndexProps['filters']>) =>
        router.get(route('work-orders.index'), { ...filters, ...params }, { preserveState: true, preserveScroll: true, replace: true });

    const submitSearch = (event: FormEvent) => {
        event.preventDefault();
        visit({ search });
    };

    const totals = workOrders.reduce(
        (sum, workOrder) => ({
            printing_qty: sum.printing_qty + workOrder.printing_qty,
            cutting_qty: sum.cutting_qty + workOrder.cutting_qty,
            available_qty: sum.available_qty + workOrder.available_qty,
            sewing_internal_qty: sum.sewing_internal_qty + workOrder.sewing_internal_qty,
            sewing_makloon_qty: sum.sewing_makloon_qty + workOrder.sewing_makloon_qty,
            sewing_qty: sum.sewing_qty + workOrder.sewing_qty,
            hold_qty: sum.hold_qty + workOrder.hold_qty,
            delivered_qty: sum.delivered_qty + workOrder.delivered_qty,
            qc_qty: sum.qc_qty + workOrder.qc_qty,
        }),
        { printing_qty: 0, cutting_qty: 0, available_qty: 0, sewing_internal_qty: 0, sewing_makloon_qty: 0, sewing_qty: 0, hold_qty: 0, delivered_qty: 0, qc_qty: 0 },
    );

    const dueLabelText = due === 'all' ? '' : ` (${DUE_FILTERS.find((option) => option.value === due)?.label.toLowerCase()})`;
    const reportTitle = (tab === 'done' ? 'Laporan WO selesai jahit' : tab === 'hidden' ? 'Laporan WO nonaktif di packing' : tab === 'packing-done' ? 'Laporan WO selesai di packing' : 'Laporan WO berjalan') + dueLabelText;

    return (
        <AppLayout title="Work order">
            <PageIntro
                actions={
                    <div className="flex flex-wrap gap-2">
                        <WaReportButton
                            size="lg"
                            label={`Laporan WA (${workOrders.length})`}
                            disabled={workOrders.length === 0}
                            text={workOrdersWaText(workOrders, reportTitle, brand ?? undefined)}
                            brands={brand ? [] : reportBrands(workOrders).map((name) => ({ brand: name, text: workOrdersWaText(workOrders, reportTitle, name) }))}
                        />
                        {canManage && packingConfigured && (
                            <Button size="lg" variant="outline" onClick={pullFromPacking} disabled={pulling}>
                                <RefreshCw className={cn(pulling && 'animate-spin')} />
                                {pulling ? 'Menarik WO…' : 'Tarik dari Packing'}
                            </Button>
                        )}
                        {canManage && (
                            <Button size="lg" variant="ghost" onClick={() => router.post(route('connections.test-packing'), {}, { preserveScroll: true })}>
                                <PlugZap />
                                Tes koneksi Packing
                            </Button>
                        )}
                        {canManage && (
                            <Button asChild size="lg">
                                <Link href={route('work-orders.create')}>
                                    <Plus />
                                    WO baru
                                </Link>
                            </Button>
                        )}
                    </div>
                }
            />

            <Card asChild>
                <div className="mb-6 flex flex-col gap-4 border border-border bg-card p-4 sm:p-5 ">
                    {/* Tab: Semua (berjalan) · per brand · Selesai. Di HP diusap ke samping; di layar lebar turun ke baris berikutnya. */}
                    <div role="tablist" aria-label="Kelompok WO" className="-mx-1 flex gap-1 overflow-x-auto rounded-lg bg-muted p-1 [scrollbar-width:none] sm:flex-wrap sm:overflow-visible">
                        {tabs.map((option) => {
                            const active = option.value === tab;

                            return (
                                <button
                                    key={option.value}
                                    type="button"
                                    role="tab"
                                    aria-selected={active}
                                    onClick={(event) => {
                                        setTab(option.value);
                                        // HP: tab yang dipilih digeser supaya kelihatan penuh.
                                        event.currentTarget.scrollIntoView({ behavior: 'smooth', block: 'nearest', inline: 'nearest' });
                                    }}
                                    className={cn(
                                        'inline-flex h-9 shrink-0 items-center gap-2 rounded-md px-3 text-sm font-semibold whitespace-nowrap transition-colors',
                                        active ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
                                    )}
                                >
                                    {option.label}
                                    <span className={cn('rounded-full px-1.5 text-xs tabular', active ? 'bg-primary/10 text-primary' : 'bg-background/70')}>{option.count}</span>
                                </button>
                            );
                        })}
                    </div>

                    {/* Filter tenggat waktu (deadline). */}
                    <div role="group" aria-label="Saring tenggat" className="-mx-1 flex gap-1.5 overflow-x-auto px-1 [scrollbar-width:none] sm:flex-wrap sm:overflow-visible">
                        {DUE_FILTERS.filter((option) => option.value === 'all' || dueCounts[option.value] > 0 || option.value === due).map((option) => {
                            const active = option.value === due;

                            return (
                                <button
                                    key={option.value}
                                    type="button"
                                    aria-pressed={active}
                                    onClick={() => setDue(option.value)}
                                    className={cn(
                                        'inline-flex h-8 shrink-0 items-center gap-1.5 rounded-full border px-3 text-sm font-medium whitespace-nowrap transition-colors',
                                        active
                                            ? option.value === 'overdue'
                                                ? 'border-destructive bg-destructive text-white'
                                                : 'border-primary bg-primary text-primary-foreground'
                                            : option.value === 'overdue'
                                              ? 'border-destructive/40 text-destructive hover:bg-destructive/5'
                                              : 'border-input bg-card hover:bg-accent',
                                    )}
                                >
                                    {option.label}
                                    <span className={cn('rounded-full px-1.5 text-xs tabular', active ? 'bg-white/20' : 'bg-muted text-foreground')}>{dueCounts[option.value]}</span>
                                </button>
                            );
                        })}
                    </div>
                    <form onSubmit={submitSearch} className="flex gap-2">
                        <div className="relative flex-1">
                            <Search className="pointer-events-none absolute top-1/2 left-3.5 size-4.5 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                value={search}
                                onChange={(event) => setSearch(event.target.value)}
                                placeholder="Cari nomor WO atau nama artikel…"
                                className="h-11 pl-10 pr-4 text-base "
                            />
                        </div>
                        <Button type="submit" variant="secondary" className="h-11 px-5 font-semibold ">
                            Cari
                        </Button>
                    </form>
                    <QtyBar breakdown={totals} showLegend />
                </div>
            </Card>

            {tab === 'packing-done' && (
                <p className="mb-4 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200">
                    WO ini statusnya sudah <b>selesai di packing</b>, tapi di OPSEW masih ada barang yang belum selesai jahit, jadi tidak dihitung di tab
                    Semua. Cek barangnya: setor yang sudah jadi, atau rapikan qty yang memang tidak dikerjakan.
                </p>
            )}

            {tab === 'hidden' && (
                <p className="mb-4 rounded-md border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-500/40 dark:bg-amber-500/10 dark:text-amber-200">
                    WO ini sudah <b>dinonaktifkan / dihapus di packing</b>, tapi di OPSEW sudah mulai dikerjakan, jadi tidak dihapus dan tidak dihitung di tab
                    Semua. Barang yang ada tetap bisa disetor seperti biasa. Kalau WO diaktifkan lagi di packing, otomatis kembali ke Semua.
                </p>
            )}

            {workOrders.length === 0 ? (
                <EmptyState className="bg-card py-10 text-base">
                    {due !== 'all'
                        ? 'Tidak ada WO dengan tenggat ini.'
                        : tab === 'done'
                          ? 'Belum ada WO yang selesai jahit.'
                          : `Belum ada WO yang berjalan${brand ? ` untuk ${brand}` : ''}.`}
                    {due !== 'all' ? (
                        <Button variant="outline" onClick={() => setDue('all')}>
                            Tampilkan semua tenggat
                        </Button>
                    ) : (
                        canManage &&
                        tab !== 'done' &&
                        tab !== 'hidden' &&
                        tab !== 'packing-done' && (
                            <Button asChild>
                                <Link href={route('work-orders.create')}>
                                    <Plus />
                                    Buat WO
                                </Link>
                            </Button>
                        )
                    )}
                </EmptyState>
            ) : (
                <div className={cn('grid grid-cols-1 gap-4 md:grid-cols-2 xl:grid-cols-3')}>
                    {workOrders.map((workOrder) => (
                        <WorkOrderCard key={workOrder.id} workOrder={workOrder} />
                    ))}
                </div>
            )}
        </AppLayout>
    );
}
