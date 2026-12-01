import { Card } from '@/components/ui/card';
import { EmptyState } from '@/components/empty-state';
import { ReassignRevisionSheet } from '@/components/sewing/desk/defect-sheets';
import { DeskHoldingLine, DeskItemRow } from '@/components/sewing/desk/desk-lines';
import { DeskRecentDeliveries, OtherTailorRevisions, TailorMetrics } from '@/components/sewing/desk/desk-panels';
import { PageIntro } from '@/components/sewing/section';
import { ToneBadge } from '@/components/sewing/tone-badge';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { DeskItemSearch, usualArticles, type DeskGrouping } from '@/domain/production/desk-item-search';
import { PickupCart } from '@/domain/production/pickup-cart';
import AppLayout from '@/layouts/app-layout';
import { dueLabel, variantLabel } from '@/lib/format';
import { ToneStyle } from '@/lib/tone';
import { cn } from '@/lib/utils';
import { floorActions, FloorActions } from '@/services/floor-actions';
import type { BoardRow, DeliveryRecord, RevisionPartRecord, RevisionRecord, TailorRecord, WorkOrderItemRecord } from '@/types/sewing';
import { Link, router } from '@inertiajs/react';
import {
    ArrowLeftRight,
    BarChart3,
    Check,
    ClipboardList,
    Ellipsis,
    HandPlatter,
    Package,
    PackageCheck,
    Search,
    Shirt,
    ShoppingBasket,
    TriangleAlert,
    UserRound,
    Warehouse,
    X,
    Zap,
} from 'lucide-react';
import { useEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react';
import { toast } from 'sonner';

type DeskProps = {
    tailors: TailorRecord[];
    board: BoardRow[];
    availableItems: WorkOrderItemRecord[];
    presetTailorId: number | null;
    recentDeliveries: DeliveryRecord[];
    openRevisions?: RevisionRecord[];
    revisionParts?: RevisionPartRecord[];
};

type TailorFilter = 'all' | 'holding' | 'revisions' | 'today';

export default function DeskIndex({
    tailors,
    board,
    availableItems,
    presetTailorId,
    recentDeliveries,
    openRevisions = [],
    revisionParts = [],
}: DeskProps) {
    const [selectedTailorId, setSelectedTailorId] = useState<number | null>(() => presetTailorId ?? null);
    const [tailorSearch, setTailorSearch] = useState('');
    const [tailorFilter, setTailorFilter] = useState<TailorFilter>('all');
    const [itemQuery, setItemQuery] = useState('');
    const [woQuery, setWoQuery] = useState('');
    const [grouping, setGrouping] = useState<DeskGrouping>('article');
    const searchRef = useRef<HTMLInputElement>(null);
    const [batchBusy, setBatchBusy] = useState(false);
    const [pickupBusy, setPickupBusy] = useState(false);
    const [mobileTab, setMobileTab] = useState<'setor' | 'ambil'>('setor');

    // Selected Tailor
    const selectedTailor = useMemo(() => tailors.find((t) => t.id === selectedTailorId) ?? null, [tailors, selectedTailorId]);

    // Board row for selected tailor (items currently held)
    const tailorBoardRow = useMemo(() => board.find((row) => row.tailor.id === selectedTailorId) ?? null, [board, selectedTailorId]);

    // Active revisions for selected tailor
    const tailorRevisions = useMemo(
        () => (selectedTailorId ? openRevisions.filter((r) => r.tailor_id === selectedTailorId) : []),
        [openRevisions, selectedTailorId],
    );

    const totalRevisionQty = useMemo(() => tailorRevisions.reduce((sum, r) => sum + r.qty, 0), [tailorRevisions]);

    // Revisions that need desk action (waiting material or material ready at desk to be started).
    // In-progress revisions have moved to the tailor and appear in "1. Setor Jahitan Jadi".
    const deskPendingRevisions = useMemo(
        () =>
            tailorRevisions.filter(
                (r) => r.status === 'waiting_material' || r.status === 'material_ready' || (r.status === 'in_progress' && !r.pickup_item_id),
            ),
        [tailorRevisions],
    );

    const deskPendingRevisionQty = useMemo(() => deskPendingRevisions.reduce((sum, r) => sum + r.qty, 0), [deskPendingRevisions]);

    // Revisions from other tailors that are eligible to be reassigned / taken by this tailor
    const otherTailorRevisions = useMemo(() => {
        if (!selectedTailorId) return [];
        return openRevisions.filter((r) => r.tailor_id !== selectedTailorId && r.can_change_tailor);
    }, [openRevisions, selectedTailorId]);

    // Pickup Cart for the selected tailor
    const [cart, setCart] = useState(() => PickupCart.start(selectedTailor));

    // When selected tailor changes, reset cart with that tailor
    useEffect(() => {
        setCart((current) => (current.tailor?.id === selectedTailor?.id ? current.syncWith(availableItems) : PickupCart.start(selectedTailor)));
        // If tailor has no items to deliver, default mobile tab to 'ambil'
        const delivQty = tailorBoardRow?.deliverable_qty ?? tailorBoardRow?.remaining_qty ?? 0;
        if (selectedTailor && delivQty === 0) {
            setMobileTab('ambil');
        } else {
            setMobileTab('setor');
        }
    }, [selectedTailor, availableItems, tailorBoardRow]);

    // Filter counts
    const holdingTailorsCount = useMemo(() => tailors.filter((t) => (t.holding_qty ?? 0) > 0).length, [tailors]);
    const revisionTailorsCount = useMemo(() => tailors.filter((t) => (t.revisions_count ?? 0) > 0).length, [tailors]);
    const todayTailorsCount = useMemo(() => tailors.filter((t) => (t.today_delivered_qty ?? 0) > 0).length, [tailors]);

    // Filtered tailors for selection
    const filteredTailors = useMemo(() => {
        const needle = tailorSearch.toLowerCase().trim();
        let list = tailors;

        if (tailorFilter === 'holding') {
            list = list.filter((t) => (t.holding_qty ?? 0) > 0);
        } else if (tailorFilter === 'revisions') {
            list = list.filter((t) => (t.revisions_count ?? 0) > 0);
        } else if (tailorFilter === 'today') {
            list = list.filter((t) => (t.today_delivered_qty ?? 0) > 0);
        }

        if (needle) {
            list = list.filter((t) => `${t.name} ${t.code ?? ''}`.toLowerCase().includes(needle));
        }

        return list;
    }, [tailors, tailorSearch, tailorFilter]);

    // Warehouse items: search in any word order (or scan a barcode), grouped per article (default) or per WO,
    // most urgent deadline first.
    const itemSearch = useMemo(() => new DeskItemSearch(availableItems, itemQuery, woQuery), [availableItems, itemQuery, woQuery]);
    const itemGroups = useMemo(() => itemSearch.groups(grouping), [itemSearch, grouping]);
    const resultCount = itemGroups.reduce((sum, group) => sum + group.items.length, 0);

    // 1-Click Batch Deliver All
    const handleBatchDeliver = () => {
        const delivQty = tailorBoardRow?.deliverable_qty ?? tailorBoardRow?.remaining_qty ?? 0;
        if (!selectedTailor || !tailorBoardRow || delivQty === 0) return;

        floorActions.send(
            'post',
            route('deliveries.batch-tailor', selectedTailor.id),
            {},
            {
                onStart: () => setBatchBusy(true),
                onFinish: () => setBatchBusy(false),
            },
        );
    };

    // Advance Revision Status
    const advanceRevision = (rev: RevisionRecord, tailorId?: number) => {
        floorActions.send('post', route('revisions.advance', rev.id), tailorId ? { tailor_id: tailorId } : {}, {
            onSuccess: () => toast.success(`Revisi ${rev.article_name} berlanjut: ${rev.next_status_label ?? 'Selesai'}`),
        });
    };

    // Quick Reassign Revision to Active Tailor
    const reassignRevision = (rev: RevisionRecord, targetTailorId: number) => {
        floorActions.send(
            'post',
            route('revisions.reassign', rev.id),
            { tailor_id: targetTailorId },
            {
                onSuccess: () => toast.success(`Revisi ${rev.article_name} dialihkan ke ${selectedTailor?.name}.`),
            },
        );
    };

    // Submit Pickup
    const handleSavePickup = () => {
        if (!cart.isReady) return;

        const payload = {
            ...cart.toPayload(),
            from_desk: true,
        };

        router.post(route('pickups.store'), payload, {
            preserveScroll: true,
            preserveState: true,
            onStart: () => setPickupBusy(true),
            onFinish: () => setPickupBusy(false),
            onSuccess: () => setCart(PickupCart.start(selectedTailor)),
            onError: (errors) => toast.error(FloorActions.firstError(errors)),
        });
    };

    // Filter recent deliveries for the active tailor (only unpaid / belum cair)
    const tailorRecentDeliveries = useMemo(() => {
        const unpaid = recentDeliveries.filter((d) => !d.is_paid);
        if (!selectedTailor) return unpaid.slice(0, 5);

        return unpaid.filter((d) => d.tailor_id === selectedTailor.id);
    }, [recentDeliveries, selectedTailor]);

    // One-tap chips: articles this tailor holds or delivered lately that are in the warehouse now.
    const usual = useMemo(
        () => usualArticles([...(tailorBoardRow?.items ?? []).map((item) => item.article_name), ...tailorRecentDeliveries.map((d) => d.article_name)], availableItems),
        [tailorBoardRow, tailorRecentDeliveries, availableItems],
    );

    // Enter (or a barcode scanner, which types the code then Enter) adds 1 piece of the only match.
    const onSearchKey = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key !== 'Enter') return;
        event.preventDefault();

        const target = itemSearch.target();
        if (!target) {
            if (!itemSearch.isEmpty) toast.info(resultCount === 0 ? 'Tidak ada barang yang cocok.' : `${resultCount} barang cocok — ketik lebih spesifik atau pilih dari daftar.`);
            return;
        }

        const next = cart.qtyOf(target.id) + 1;
        if (next > target.available_qty) {
            toast.error(`Stok ${target.article_name} ${variantLabel(target.color, target.size)} hanya ${target.available_qty} pcs.`);
            return;
        }

        setCart(cart.withQty(target, next));
        toast.success(`${target.article_name} ${variantLabel(target.color, target.size)} +1 (jadi ${next})`);
        setItemQuery('');
    };

    // Group recent deliveries by Work Order (matching Ambil layout)
    const recentDeliveryGroups = useMemo(() => {
        const groups = new Map<string, DeliveryRecord[]>();
        for (const delivery of tailorRecentDeliveries) {
            const key = delivery.work_order_number || 'Lainnya';
            const list = groups.get(key) ?? [];
            list.push(delivery);
            groups.set(key, list);
        }
        return Array.from(groups.entries());
    }, [tailorRecentDeliveries]);

    return (
        <AppLayout title="Loket Cepat (Setor & Ambil)" shortTitle="Loket cepat">
            <PageIntro
                hideTextOnPhone
                actions={
                    <>
                        <div className="hidden flex-wrap gap-2 sm:flex">
                            <Button asChild variant="outline" size="sm" className=" transition-all hover:shadow-sm">
                                <Link href={route('production-reports.index')}>
                                    <BarChart3 className="size-4" />
                                    Rekap Produksi
                                </Link>
                            </Button>
                            <Button asChild variant="outline" size="sm" className=" transition-all hover:shadow-sm">
                                <Link href={route('deliveries.index')}>
                                    <PackageCheck className="size-4" />
                                    Halaman Setor
                                </Link>
                            </Button>
                            <Button asChild variant="outline" size="sm" className=" transition-all hover:shadow-sm">
                                <Link href={route('pickups.create')}>
                                    <HandPlatter className="size-4" />
                                    Halaman Ambil
                                </Link>
                            </Button>
                        </div>
                        {/* HP: tiga tautan di atas dilipat ke satu tombol supaya daftar penjahit langsung terlihat. */}
                        <DropdownMenu>
                            <DropdownMenuTrigger asChild>
                                <Button variant="outline" size="sm" className=" sm:hidden">
                                    <Ellipsis className="size-4" />
                                    Halaman lain
                                </Button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start">
                                <DropdownMenuItem asChild>
                                    <Link href={route('production-reports.index')}>
                                        <BarChart3 />
                                        Rekap Produksi
                                    </Link>
                                </DropdownMenuItem>
                                <DropdownMenuItem asChild>
                                    <Link href={route('deliveries.index')}>
                                        <PackageCheck />
                                        Halaman Setor
                                    </Link>
                                </DropdownMenuItem>
                                <DropdownMenuItem asChild>
                                    <Link href={route('pickups.create')}>
                                        <HandPlatter />
                                        Halaman Ambil
                                    </Link>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </>
                }
            >
                Layanan 1 Meja terpadu: Cek tanggungan, lapor/tindak revisi, setor 1-klik, dan ambil potongan kain baru langsung dalam satu layar
                kilat.
            </PageIntro>

            <div className="flex flex-col gap-6">
                {/* 1. TAILOR SELECTOR OR ACTIVE TAILOR PROFILE */}
                {!selectedTailor ? (
                    <Card asChild>
                        <div className=" border border-border bg-card p-4 sm:p-5 ">
                            <div className="flex flex-col gap-4">
                                <div className="flex flex-wrap items-center justify-between gap-3">
                                    <h2 className="flex items-center gap-2.5 font-display text-lg font-bold text-foreground">
                                        <span className="flex size-8 items-center justify-center rounded-lg bg-primary/10 text-primary">
                                            <UserRound className="size-4.5" />
                                        </span>
                                        Pilih Penjahit yang Berada di Meja Loket:
                                    </h2>
                                    <div className="flex flex-wrap items-center gap-1.5 text-xs sm:text-sm">
                                        <Button variant="ghost"
                                            type="button"
                                            onClick={() => setTailorFilter('all')}
                                            className={cn('h-auto whitespace-normal',
                                                ' px-3 py-1.5 font-semibold transition-all ',
                                                tailorFilter === 'all'
                                                    ? 'bg-primary text-primary-foreground '
                                                    : 'text-muted-foreground hover:bg-muted hover:text-foreground',
                                            )}
                                        >
                                            Semua ({tailors.length})
                                        </Button>
                                        <Button variant="ghost"
                                            type="button"
                                            onClick={() => setTailorFilter('holding')}
                                            className={cn('h-auto whitespace-normal',
                                                ' px-3 py-1.5 font-semibold transition-all ',
                                                tailorFilter === 'holding'
                                                    ? 'bg-amber-600 text-white '
                                                    : 'text-amber-700 dark:text-amber-400 hover:bg-amber-500/10',
                                            )}
                                        >
                                            Pegang Barang ({holdingTailorsCount})
                                        </Button>
                                        {revisionTailorsCount > 0 && (
                                            <Button variant="ghost"
                                                type="button"
                                                onClick={() => setTailorFilter('revisions')}
                                                className={cn('h-auto whitespace-normal',
                                                    ' px-3 py-1.5 font-semibold transition-all ',
                                                    tailorFilter === 'revisions'
                                                        ? 'bg-rose-600 text-white '
                                                        : 'text-rose-600 hover:bg-rose-500/10',
                                                )}
                                            >
                                                Ada Revisi ({revisionTailorsCount})
                                            </Button>
                                        )}
                                        <Button variant="ghost"
                                            type="button"
                                            onClick={() => setTailorFilter('today')}
                                            className={cn('h-auto whitespace-normal',
                                                ' px-3 py-1.5 font-semibold transition-all ',
                                                tailorFilter === 'today'
                                                    ? 'bg-emerald-600 text-white '
                                                    : 'text-emerald-700 dark:text-emerald-400 hover:bg-emerald-500/10',
                                            )}
                                        >
                                            Setor Hari Ini ({todayTailorsCount})
                                        </Button>
                                    </div>
                                </div>

                                <div className="relative">
                                    <Search className="pointer-events-none absolute top-1/2 left-3.5 size-4.5 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        autoFocus
                                        value={tailorSearch}
                                        onChange={(e) => setTailorSearch(e.target.value)}
                                        placeholder="Ketik nama atau kode penjahit (contoh: Budi / P01)..."
                                        className="h-11 pl-10.5 pr-9 text-base "
                                    />
                                    {tailorSearch && (
                                        <Button variant="ghost"
                                            type="button"
                                            onClick={() => setTailorSearch('')}
                                            className="h-auto whitespace-normal absolute top-1/2 right-3 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                        >
                                            <X className="size-4" />
                                        </Button>
                                    )}
                                </div>

                                <div className="grid max-h-80 grid-cols-2 gap-2.5 overflow-y-auto pr-1 sm:grid-cols-3 md:grid-cols-4 lg:grid-cols-5">
                                    {filteredTailors.map((tailor) => {
                                        const holdingQty = tailor.holding_qty ?? 0;
                                        const revCount = tailor.revisions_count ?? 0;
                                        const todayQty = tailor.today_delivered_qty ?? 0;

                                        return (
                                            <Button variant="outline"
                                                key={tailor.id}
                                                type="button"
                                                onClick={() => {
                                                    setSelectedTailorId(tailor.id);
                                                    setTailorSearch('');
                                                }}
                                                className={cn('h-auto whitespace-normal justify-start',
                                                    'group flex flex-col items-start gap-1.5 border p-3 text-left transition-colors',
                                                    holdingQty > 0
                                                        ? 'border-amber-500/40 bg-amber-500/10 hover:border-amber-500/70 hover:bg-amber-500/15'
                                                        : 'border-border bg-card hover:border-foreground/30 hover:bg-muted/40',
                                                )}
                                            >
                                                <div className="flex w-full items-center justify-between gap-1">
                                                    <span className="truncate text-base font-bold text-foreground group-hover:text-primary transition-colors">
                                                        {tailor.name}
                                                    </span>
                                                    {tailor.code && (
                                                        <span className="rounded bg-muted px-1.5 py-0.2 text-[11px] font-semibold text-muted-foreground">
                                                            {tailor.code}
                                                        </span>
                                                    )}
                                                </div>

                                                <div className="mt-0.5 flex w-full flex-wrap items-center justify-between gap-1 text-xs">
                                                    {holdingQty > 0 ? (
                                                        <span className="rounded-md bg-amber-500/15 px-2 py-0.5 font-bold text-amber-700 dark:text-amber-400">
                                                            📦 {holdingQty} pcs
                                                        </span>
                                                    ) : (
                                                        <span className="text-[11px] text-muted-foreground">0 pcs bawa</span>
                                                    )}

                                                    {revCount > 0 && (
                                                        <span className="rounded-md bg-rose-500/15 px-1.5 py-0.5 font-bold text-rose-700 dark:text-rose-400">
                                                            ⚠️ {revCount} rev
                                                        </span>
                                                    )}

                                                    {todayQty > 0 && revCount === 0 && (
                                                        <span className="rounded-md bg-emerald-500/15 px-1.5 py-0.5 font-bold text-emerald-700 dark:text-emerald-400">
                                                            +{todayQty} hari ini
                                                        </span>
                                                    )}

                                                    {tailor.type === 'makloon' && <ToneBadge tone="qc">Makloon</ToneBadge>}
                                                </div>
                                            </Button>
                                        );
                                    })}

                                    {filteredTailors.length === 0 && (
                                        <div className="col-span-full py-10 text-center text-muted-foreground">
                                            Tidak ada penjahit yang cocok dengan "{tailorSearch}".
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    </Card>
                ) : (
                    /* ACTIVE TAILOR BAR & METRICS DASHBOARD */
                    <Card asChild>
                        <div className="flex flex-col gap-4 border border-border bg-card p-4 sm:p-5 ">
                            <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border pb-4">
                                <div className="flex items-center gap-3.5">
                                    <span className="flex size-12 shrink-0 items-center justify-center rounded-xl bg-primary/10 text-xl font-black text-primary shadow-xs ring-2 ring-primary/10">
                                        {selectedTailor.name
                                            .split(/\s+/)
                                            .filter(Boolean)
                                            .slice(0, 2)
                                            .map((w) => w[0].toUpperCase())
                                            .join('')}
                                    </span>
                                    <div>
                                        <div className="flex flex-wrap items-center gap-2">
                                            <h2 className="text-2xl font-black tracking-tight text-foreground">{selectedTailor.name}</h2>
                                            {selectedTailor.code && (
                                                <span className="rounded-md bg-muted px-2 py-0.5 text-xs font-bold text-muted-foreground">
                                                    {selectedTailor.code}
                                                </span>
                                            )}
                                            {selectedTailor.type === 'makloon' && <ToneBadge tone="qc">Makloon</ToneBadge>}
                                        </div>
                                        <p className="text-xs text-muted-foreground mt-0.5 flex items-center gap-1.5">
                                            <span className="size-2 rounded-full bg-emerald-500 animate-pulse" />
                                            Pelayanan Loket Aktif
                                        </p>
                                    </div>
                                </div>

                                <Button
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        setSelectedTailorId(null);
                                        setCart(PickupCart.start(null));
                                    }}
                                    className="h-9 gap-2 font-semibold hover:border-primary hover:text-primary transition-all "
                                >
                                    <ArrowLeftRight className="size-4" />
                                    Ganti Penjahit Lain
                                </Button>
                            </div>

                            <TailorMetrics
                                remainingQty={tailorBoardRow?.remaining_qty ?? 0}
                                deliverableQty={tailorBoardRow?.deliverable_qty ?? tailorBoardRow?.remaining_qty ?? 0}
                                itemsCount={tailorBoardRow?.items.length ?? 0}
                                todayQty={selectedTailor.today_delivered_qty ?? 0}
                                revisionQty={totalRevisionQty}
                                needsAction={deskPendingRevisions.length > 0}
                            />

                            {/* REVISION ALERT & ACTIONS SECTION (IF PENDING REVISIONS EXIST) */}
                            {deskPendingRevisions.length > 0 && (
                                <div className="rounded-xl border-2 border-rose-500/40 bg-rose-500/10 p-4 text-rose-950 dark:text-rose-100 shadow-xs">
                                    <div className="flex flex-wrap items-center justify-between gap-3 mb-3 border-b border-rose-300/40 pb-3">
                                        <div className="flex items-center gap-2.5 font-bold text-base text-rose-700 dark:text-rose-300">
                                            <span className="flex size-7 items-center justify-center rounded-lg bg-rose-500/20 text-rose-600">
                                                <TriangleAlert className="size-4.5" />
                                            </span>
                                            <span>
                                                Perhatian: Ada {deskPendingRevisionQty} pcs jahitan cacat/revisi untuk {selectedTailor.name}!
                                            </span>
                                        </div>
                                        <Button
                                            asChild
                                            size="sm"
                                            variant="outline"
                                            className="h-8 text-xs border-rose-300 bg-card font-semibold hover:bg-rose-50 dark:hover:bg-rose-950/40"
                                        >
                                            <Link
                                                href={route('revisions.index', {
                                                    tailor: selectedTailor.id,
                                                })}
                                            >
                                                Buka Halaman Revisi Lengkap
                                            </Link>
                                        </Button>
                                    </div>

                                    <div className="grid gap-3 sm:grid-cols-2">
                                        {deskPendingRevisions.map((rev) => (
                                            <Card asChild key={rev.id}>
                                            <div

                                                    className="flex flex-col justify-between gap-2.5 bg-card p-3.5 text-xs border border-border/70"
                                                >
                                                    <div className="flex items-start justify-between gap-2">
                                                        <div className="min-w-0 flex-1">
                                                            <p className="font-bold text-sm text-foreground truncate">
                                                                {rev.article_name}{' '}
                                                                <span className="font-normal text-muted-foreground">
                                                                    ({variantLabel(rev.color, rev.size)})
                                                                </span>
                                                            </p>
                                                            <p className="text-[11px] text-muted-foreground mt-0.5">
                                                                WO: {rev.work_order_number} {rev.part_name ? `· Bagian: ${rev.part_name}` : ''}
                                                            </p>
                                                            {rev.notes && (
                                                                <p className="text-[11px] italic text-rose-600 mt-1 bg-rose-500/5 px-2 py-1 rounded-md border border-rose-500/10">
                                                                    "{rev.notes}"
                                                                </p>
                                                            )}
                                                        </div>
                                                        <div className="text-right shrink-0">
                                                            <span className="font-display font-black text-rose-600 text-base">{rev.qty} pcs</span>
                                                            <div className="mt-0.5">
                                                                <ToneBadge tone={ToneStyle.forRevisionStatus(rev.status)}>{rev.status_label}</ToneBadge>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    {/* Physical goods location hint */}
                                                    <div className="flex items-center gap-1.5 text-[11px] text-muted-foreground border-t border-border/50 pt-2">
                                                        {rev.is_holding_stock ? (
                                                            <span className="flex items-center gap-1 text-amber-600 font-semibold">
                                                                <Warehouse className="size-3.5 shrink-0" />
                                                                Barang ada di gudang (tanggung jawab gudang penuhi bahan)
                                                            </span>
                                                        ) : rev.returned_to_warehouse && !rev.is_holding_stock ? (
                                                            <span className="flex items-center gap-1 text-emerald-600 font-semibold">
                                                                <Check className="size-3.5 shrink-0" />
                                                                Bahan pengganti sudah siap di loket
                                                            </span>
                                                        ) : (
                                                            <span className="flex items-center gap-1 text-muted-foreground">
                                                                <Package className="size-3.5 shrink-0" />
                                                                Masih disimpan penjahit
                                                            </span>
                                                        )}
                                                    </div>

                                                    {/* Actions directly at the desk */}
                                                    <div className="flex flex-wrap items-center gap-1.5 pt-1">
                                                        {rev.status === 'waiting_material' && (
                                                            <>
                                                                <Button
                                                                    size="sm"
                                                                    onClick={() => advanceRevision(rev)}
                                                                    className="h-8 flex-1 text-xs font-bold bg-blue-600 hover:bg-blue-700 text-white "
                                                                >
                                                                    <Package className="size-3.5 mr-1" />
                                                                    Bahan Datang
                                                                </Button>
                                                                <ReassignRevisionSheet
                                                                    revision={rev}
                                                                    tailors={tailors}
                                                                    selectedTailor={selectedTailor}
                                                                    trigger={
                                                                        <Button size="sm" variant="outline" className="h-8 text-xs font-semibold">
                                                                            <ArrowLeftRight className="size-3 mr-1" />
                                                                            Alihkan
                                                                        </Button>
                                                                    }
                                                                />
                                                            </>
                                                        )}

                                                        {rev.status === 'material_ready' && (
                                                            <>
                                                                <Button
                                                                    size="sm"
                                                                    onClick={() => advanceRevision(rev)}
                                                                    className="h-8 flex-1 text-xs font-bold bg-indigo-600 hover:bg-indigo-700 text-white "
                                                                >
                                                                    <Shirt className="size-3.5 mr-1" />
                                                                    Mulai Dikerjakan
                                                                </Button>
                                                                <ReassignRevisionSheet
                                                                    revision={rev}
                                                                    tailors={tailors}
                                                                    selectedTailor={selectedTailor}
                                                                    trigger={
                                                                        <Button size="sm" variant="outline" className="h-8 text-xs font-semibold">
                                                                            <ArrowLeftRight className="size-3 mr-1" />
                                                                            Alihkan
                                                                        </Button>
                                                                    }
                                                                />
                                                            </>
                                                        )}

                                                        {rev.status === 'in_progress' && (
                                                            <Button
                                                                size="sm"
                                                                onClick={() => advanceRevision(rev)}
                                                                className="h-8 w-full text-xs font-bold bg-emerald-600 hover:bg-emerald-700 text-white "
                                                            >
                                                                <Check className="size-3.5 mr-1" />
                                                                Selesai Jahit Revisi
                                                            </Button>
                                                        )}
                                                    </div>
                                                </div>
                                        </Card>
                                        ))}
                                    </div>
                                </div>
                            )}

                            {/* Revisi penjahit lain (dilipat) */}
                            <OtherTailorRevisions revisions={otherTailorRevisions} tailor={selectedTailor} onReassign={reassignRevision} />
                        </div>
                    </Card>
                )}

                {/* MOBILE / TABLET SEGMENTED TABS SWITCHER (< lg screens) */}
                {selectedTailor && (
                    <div className="flex rounded-xl bg-muted/60 p-1 border border-border shadow-xs lg:hidden">
                        <Button variant="ghost"
                            type="button"
                            onClick={() => setMobileTab('setor')}
                            className={cn('h-auto whitespace-normal',
                                'flex-1 flex items-center justify-center gap-2 py-2.5 text-sm font-bold transition-colors',
                                mobileTab === 'setor' ? 'bg-card text-emerald-600 ' : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            <PackageCheck className="size-4.5" />
                            <span>1. Setor Jahitan</span>
                            {(tailorBoardRow?.deliverable_qty ?? tailorBoardRow?.remaining_qty ?? 0) > 0 && (
                                <span className="rounded-full bg-emerald-500/15 px-2 py-0.5 text-xs text-emerald-700 font-extrabold">
                                    {tailorBoardRow?.deliverable_qty ?? tailorBoardRow?.remaining_qty}
                                </span>
                            )}
                        </Button>
                        <Button variant="ghost"
                            type="button"
                            onClick={() => {
                                setMobileTab('ambil');
                                // Jump straight to the search box of the pickup list.
                                requestAnimationFrame(() => searchRef.current?.scrollIntoView({ behavior: 'smooth', block: 'center' }));
                            }}
                            className={cn('h-auto whitespace-normal',
                                'flex-1 flex items-center justify-center gap-2 py-2.5 text-sm font-bold transition-all ',
                                mobileTab === 'ambil' ? 'bg-card text-primary ' : 'text-muted-foreground hover:text-foreground',
                            )}
                        >
                            <ShoppingBasket className="size-4.5" />
                            <span>2. Ambil Potongan</span>
                            {cart.totalQty > 0 && (
                                <span className="rounded-full bg-primary/15 px-2 py-0.5 text-xs text-primary font-extrabold">{cart.totalQty}</span>
                            )}
                        </Button>
                    </div>
                )}

                {/* 2. MAIN 2-COLUMN WORKSPACE: SETOR & AMBIL */}
                {selectedTailor ? (
                    <div className="grid gap-6 lg:grid-cols-2">
                        {/* LEFT COLUMN: 1. SETOR JAHITAN JADI */}
                        <Card asChild>
                            <div
                                className={cn(
                                    'flex flex-col gap-4 border border-border bg-card p-4 sm:p-5 ',
                                    mobileTab === 'ambil' ? 'hidden lg:flex' : 'flex',
                                )}
                            >
                                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border pb-3.5">
                                    <div>
                                        <h3 className="flex items-center gap-2 font-display text-lg font-bold text-foreground">
                                            <PackageCheck className="size-5 text-emerald-600" />
                                            1. Setor Jahitan Jadi
                                        </h3>
                                        <p className="text-xs text-muted-foreground">Barang jadi yang dikembalikan penjahit ke loket.</p>
                                    </div>

                                    {tailorBoardRow && (tailorBoardRow.deliverable_qty ?? tailorBoardRow.remaining_qty) > 0 && (
                                        <Button
                                            onClick={handleBatchDeliver}
                                            disabled={batchBusy}
                                            className="gap-2 bg-emerald-600 text-sm font-bold text-white hover:bg-emerald-700 transition-colors"
                                        >
                                            <Zap className="size-4" />
                                            Setor Semua ({tailorBoardRow.deliverable_qty ?? tailorBoardRow.remaining_qty} pcs)
                                        </Button>
                                    )}
                                </div>

                                {(() => {
                                    const deliverableItems =
                                        tailorBoardRow?.items.filter((item) => (item.deliverable_qty ?? item.remaining_qty) > 0) ?? [];

                                    if (deliverableItems.length === 0) {
                                        return (
                                            <div className="flex flex-col items-center justify-center rounded-xl border border-dashed border-border py-12 text-center bg-muted/10">
                                                <span className="mb-2.5 flex size-12 items-center justify-center rounded-xl bg-emerald-500/15 text-emerald-600 shadow-xs">
                                                    <Check className="size-6" />
                                                </span>
                                                <p className="text-base font-bold text-foreground">
                                                    {deskPendingRevisions.length > 0 ? 'Menunggu Tindakan Revisi' : 'Semua Tanggungan Bersih'}
                                                </p>
                                                <p className="text-sm text-muted-foreground max-w-xs mt-1">
                                                    {deskPendingRevisions.length > 0
                                                        ? `${selectedTailor.name} tidak memiliki jahitan siap setor (${deskPendingRevisionQty} pcs menunggu bahan di atas).`
                                                        : `${selectedTailor.name} tidak memiliki tanggungan potongan kain saat ini.`}
                                                </p>
                                            </div>
                                        );
                                    }

                                    return (
                                        <div className="flex flex-col gap-3">
                                            {deliverableItems.map((item) => (
                                                <DeskHoldingLine key={item.id} item={item} revisionParts={revisionParts} />
                                            ))}
                                        </div>
                                    );
                                })()}

                                {/* Setoran terakhir penjahit ini (dilipat) */}
                                <DeskRecentDeliveries
                                    groups={recentDeliveryGroups}
                                    count={tailorRecentDeliveries.length}
                                    tailorName={selectedTailor.name}
                                />
                            </div>
                        </Card>

                        {/* RIGHT COLUMN: 2. AMBIL POTONGAN BARU */}
                        <Card asChild>
                            <div
                                className={cn(
                                    'flex flex-col gap-4 border border-border bg-card p-4 sm:p-5 ',
                                    mobileTab === 'setor' ? 'hidden lg:flex' : 'flex',
                                )}
                            >
                                <div className="flex flex-wrap items-center justify-between gap-3 border-b border-border/60 pb-3.5">
                                    <div>
                                        <h3 className="flex items-center gap-2 font-display text-lg font-bold text-foreground">
                                            <ShoppingBasket className="size-5 text-primary" />
                                            2. Ambil Potongan Baru
                                        </h3>
                                        <p className="text-xs text-muted-foreground">Kain siap jahit dari gudang untuk dibawa penjahit.</p>
                                    </div>

                                    {/* Phones use the basket bar at the bottom instead. */}
                                    <div className="hidden items-center gap-2 lg:flex">
                                        {cart.lines.length > 0 && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => setCart(PickupCart.start(selectedTailor))}
                                                className="h-9 px-2 text-xs text-muted-foreground hover:text-foreground"
                                            >
                                                <X className="size-3.5 mr-1" />
                                                Reset
                                            </Button>
                                        )}
                                        <Button
                                            size="sm"
                                            onClick={handleSavePickup}
                                            disabled={!cart.isReady || pickupBusy}
                                            className={cn(
                                                'h-9 gap-2 text-xs font-bold transition-all px-3.5',
                                                cart.isReady
                                                    ? 'bg-primary hover:bg-primary/90 text-primary-foreground hover:shadow-lg'
                                                    : 'bg-muted text-muted-foreground cursor-not-allowed opacity-60 ',
                                            )}
                                        >
                                            <ShoppingBasket className="size-4" />
                                            Ambil ({cart.totalQty} pcs)
                                        </Button>
                                    </div>
                                </div>


                                {/* Sticks under the page header: search stays in reach however long the list is. */}
                                <div className="sticky top-14 z-10 -mx-4 flex flex-col gap-2 border-b border-border/60 bg-card/95 px-4 py-2.5 backdrop-blur sm:-mx-5 sm:px-5 lg:top-[5.25rem]">
                                    {/* Two boxes: nomor WO (optional) first, then artikel / warna / ukuran within it. */}
                                    <div className="flex gap-2">
                                        <div className="relative w-36 shrink-0 sm:w-44">
                                            <ClipboardList className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                            <Input
                                                value={woQuery}
                                                onChange={(e) => setWoQuery(e.target.value)}
                                                onKeyDown={(e) => {
                                                    if (e.key === 'Enter') {
                                                        e.preventDefault();
                                                        searchRef.current?.focus();
                                                    }
                                                }}
                                                list="desk-wo-numbers"
                                                placeholder="No. WO"
                                                aria-label="Saring nomor WO"
                                                inputMode="search"
                                                enterKeyHint="next"
                                                autoComplete="off"
                                                className={cn("h-11 pl-8.5 text-base", woQuery && "pr-8 border-primary bg-primary/5")}
                                            />
                                            <datalist id="desk-wo-numbers">
                                                {itemSearch.workOrderNumbers().map((number) => (
                                                    <option key={number} value={number} />
                                                ))}
                                            </datalist>
                                            {woQuery && (
                                                <button
                                                    type="button"
                                                    aria-label="Hapus saringan WO"
                                                    onClick={() => setWoQuery('')}
                                                    className="absolute top-1/2 right-1.5 flex size-7 -translate-y-1/2 items-center justify-center rounded text-muted-foreground hover:text-foreground"
                                                >
                                                    <X className="size-3.5" />
                                                </button>
                                            )}
                                        </div>
                                        <div className="relative min-w-0 flex-1">
                                            <Search className="pointer-events-none absolute top-1/2 left-3.5 size-4 -translate-y-1/2 text-muted-foreground" />
                                            <Input
                                                ref={searchRef}
                                                value={itemQuery}
                                                onChange={(e) => setItemQuery(e.target.value)}
                                                onKeyDown={onSearchKey}
                                                placeholder="Cari / scan artikel, warna, ukuran…"
                                                aria-label="Cari barang gudang"
                                                inputMode="search"
                                                enterKeyHint="done"
                                                autoComplete="off"
                                                className="h-11 pl-9.5 pr-10 text-base"
                                            />
                                            {itemQuery && (
                                                <Button
                                                    variant="ghost"
                                                    size="icon"
                                                    type="button"
                                                    aria-label="Hapus pencarian"
                                                    onClick={() => {
                                                        setItemQuery('');
                                                        searchRef.current?.focus();
                                                    }}
                                                    className="absolute top-1/2 right-1 size-9 -translate-y-1/2 text-muted-foreground hover:text-foreground"
                                                >
                                                    <X className="size-4" />
                                                </Button>
                                            )}
                                        </div>
                                    </div>

                                    <div className="flex items-center gap-2">
                                        <div className="-mx-1 flex min-w-0 flex-1 gap-1.5 overflow-x-auto px-1 [scrollbar-width:none]">
                                            {usual.length > 0 && !itemQuery && !woQuery
                                                ? usual.map((name) => (
                                                      <button
                                                          key={name}
                                                          type="button"
                                                          onClick={() => setItemQuery(name)}
                                                          className="inline-flex h-8 shrink-0 items-center rounded-full border border-primary/30 bg-primary/5 px-3 text-xs font-semibold text-primary hover:bg-primary/10"
                                                          title={`Biasa dibawa ${selectedTailor.name}`}
                                                      >
                                                          {name}
                                                      </button>
                                                  ))
                                                : <p className="truncate text-xs text-muted-foreground">
                                                      {itemSearch.isEmpty ? `${availableItems.length} barang di gudang` : `${resultCount} barang cocok`}
                                                      {woQuery && itemGroups.length > 0 && ` · ${new Set(itemGroups.flatMap((group) => group.items.map((item) => item.work_order_number))).size} WO`}
                                                      {itemSearch.target() && ' · tekan Enter untuk +1'}
                                                  </p>}
                                        </div>
                                        <div role="group" aria-label="Kelompokkan" className="flex shrink-0 rounded-md bg-muted p-0.5 text-xs font-semibold">
                                            {(['article', 'wo'] as const).map((value) => (
                                                <button
                                                    key={value}
                                                    type="button"
                                                    aria-pressed={grouping === value}
                                                    onClick={() => setGrouping(value)}
                                                    className={cn('h-7 rounded px-2.5', grouping === value ? 'bg-card text-foreground shadow-xs' : 'text-muted-foreground')}
                                                >
                                                    {value === 'article' ? 'Artikel' : 'WO'}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                </div>

                                {availableItems.length === 0 ? (
                                    <EmptyState className="text-base py-14">
                                        Gudang kosong. Belum ada potongan hancaan siap di gudang.
                                        <Button asChild variant="outline" size="sm" className="mt-3 ">
                                            <Link href={route('work-orders.index')}>
                                                <ClipboardList className="size-4" />
                                                Buka Halaman WO
                                            </Link>
                                        </Button>
                                    </EmptyState>
                                ) : (
                                    // No inner scroll box: the page scrolls, the search bar above stays put.
                                    <div className="flex flex-col gap-3">
                                        {itemGroups.map((group) => (
                                            <div key={group.key} className="flex flex-col gap-1.5">
                                                <div className="flex items-center justify-between gap-2 px-1">
                                                    <h4 className="flex min-w-0 items-center gap-1.5 text-sm font-bold text-foreground">
                                                        {grouping === 'article' ? <Shirt className="size-3.5 shrink-0 text-primary" /> : <ClipboardList className="size-3.5 shrink-0 text-primary" />}
                                                        <span className="truncate">{group.title}</span>
                                                    </h4>
                                                    <span className="shrink-0 text-xs text-muted-foreground">
                                                        {grouping === 'wo' && group.dueAt ? `${dueLabel(group.dueAt)} · ` : ''}
                                                        {group.stock} pcs
                                                    </span>
                                                </div>
                                                {group.items.map((item) => (
                                                    <DeskItemRow
                                                        key={item.id}
                                                        item={item}
                                                        qty={cart.qtyOf(item.id)}
                                                        onQty={(qty) => setCart(cart.withQty(item, qty))}
                                                        showArticle={grouping === 'wo'}
                                                        showWorkOrder={grouping === 'article'}
                                                    />
                                                ))}
                                            </div>
                                        ))}

                                        {itemGroups.length === 0 && <EmptyState>Tidak ada barang gudang yang cocok dengan pencarian.</EmptyState>}
                                    </div>
                                )}
                            </div>
                        </Card>
                    </div>
                ) : (
                    /* EMPTY STATE WHEN NO TAILOR IS SELECTED */
                    <Card asChild>
                        <div className="flex flex-col items-center justify-center border border-dashed border-border py-16 text-center bg-card">
                            <span className="mb-3.5 flex size-14 items-center justify-center rounded-xl bg-primary/10 text-primary shadow-xs ring-2 ring-primary/10">
                                <Zap className="size-8" />
                            </span>
                            <h3 className="font-display text-xl font-bold text-foreground">Siap Melayani Penjahit</h3>
                            <p className="max-w-md text-sm text-muted-foreground mt-1.5">
                                Pilih nama penjahit pada daftar di atas untuk membuka alur setor jahitan dan ambil potongan kain baru secara instan.
                            </p>
                        </div>
                    </Card>
                )}
            </div>

            {/* Basket bar above the phone menu: "Ambil" stays one tap away however far down the list you are. */}
            {selectedTailor && cart.lines.length > 0 && (
                <>
                    <div className="h-16" aria-hidden />
                    <div className="fixed inset-x-0 bottom-[calc(4rem+env(safe-area-inset-bottom))] z-20 border-t border-border bg-card/95 px-3 py-2 shadow-[0_-4px_12px_rgb(0_0_0/0.08)] backdrop-blur lg:bottom-0 lg:left-[17rem]">
                        <div className="mx-auto flex max-w-6xl items-center gap-2">
                            <Button type="button" variant="ghost" size="icon" className="size-10 shrink-0 text-muted-foreground" onClick={() => setCart(PickupCart.start(selectedTailor))} aria-label="Kosongkan keranjang">
                                <X className="size-5" />
                            </Button>
                            <div className="min-w-0 flex-1 leading-tight">
                                <p className="truncate font-bold">
                                    {cart.totalQty} pcs · {cart.lines.length} barang
                                </p>
                                <p className="truncate text-xs text-muted-foreground">untuk {selectedTailor.name}</p>
                            </div>
                            <Button onClick={handleSavePickup} disabled={!cart.isReady || pickupBusy} className="h-10 shrink-0 gap-1.5 px-4 font-bold">
                                <ShoppingBasket className="size-4" />
                                Ambil {cart.totalQty} pcs
                            </Button>
                        </div>
                    </div>
                </>
            )}
        </AppLayout>
    );
}
