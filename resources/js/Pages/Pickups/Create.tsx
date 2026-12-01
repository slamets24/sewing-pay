import { EmptyState } from '@/components/empty-state';
import { FormField } from '@/components/form-field';
import { WarehouseItemPicker } from '@/components/sewing/desk/warehouse-item-picker';
import { PageIntro, Section } from '@/components/sewing/section';
import { StickyBar } from '@/components/sewing/sticky-bar';
import { ToneBadge } from '@/components/sewing/tone-badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { PickupCart } from '@/domain/production/pickup-cart';
import { NowDateTimeInput } from '@/components/sewing/now-datetime-input';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import { FloorActions } from '@/services/floor-actions';
import type { TailorRecord, WorkOrderItemRecord } from '@/types/sewing';
import { Link, router } from '@inertiajs/react';
import { Check, ClipboardList, HandPlatter, Search, ShoppingBasket, UserRound, X, Zap } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';

type CreateProps = {
    tailors: TailorRecord[];
    availableItems: WorkOrderItemRecord[];
    presetTailorId: number | null;
};

export default function PickupCreate({ tailors, availableItems, presetTailorId }: CreateProps) {
    const [cart, setCart] = useState(() => PickupCart.start(tailors.find((tailor) => tailor.id === presetTailorId) ?? null));
    const [tailorQuery, setTailorQuery] = useState('');
    const [processing, setProcessing] = useState(false);

    useEffect(() => setCart((current) => current.syncWith(availableItems)), [availableItems]);

    const filteredTailors = useMemo(() => {
        const needle = tailorQuery.toLowerCase().trim();

        return needle ? tailors.filter((t) => `${t.name} ${t.code ?? ''}`.toLowerCase().includes(needle)) : tailors;
    }, [tailors, tailorQuery]);

    const submit = () =>
        router.post(route('pickups.store'), cart.toPayload(), {
            onStart: () => setProcessing(true),
            onFinish: () => setProcessing(false),
            onError: (errors) => toast.error(FloorActions.firstError(errors)),
        });

    return (
        <AppLayout title="Ambil barang">
            <PageIntro
                actions={
                    <Button asChild className="gap-1.5 font-bold ">
                        <Link href={route('desk.index', cart.tailor ? { tailor: cart.tailor.id } : undefined)}>
                            <Zap className="size-4" />
                            Loket Cepat (Setor & Ambil)
                        </Link>
                    </Button>
                }
            />

            <div className="flex flex-col gap-5 pb-20 lg:pb-28">
                <Section title="1. Pilih penjahit" icon={UserRound}>
                    {tailors.length === 0 ? (
                        <EmptyState>Belum ada penjahit aktif. Owner bisa menambahkannya di menu Penjahit.</EmptyState>
                    ) : (
                        <>
                            {tailors.length > 6 && (
                                <div className="relative mb-3">
                                    <Search className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                                    <Input
                                        value={tailorQuery}
                                        onChange={(event) => setTailorQuery(event.target.value)}
                                        placeholder="Cari nama atau kode penjahit (50 penjahit)..."
                                        className="pl-9"
                                    />
                                </div>
                            )}

                            {filteredTailors.length === 0 ? (
                                <EmptyState>Tidak ada penjahit yang cocok dengan "{tailorQuery}".</EmptyState>
                            ) : (
                                <div className="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
                                    {filteredTailors.map((tailor) => {
                                        const selected = cart.tailor?.id === tailor.id;

                                        return (
                                            <Button variant="outline"
                                                key={tailor.id}
                                                type="button"
                                                onClick={() => setCart(cart.withTailor(selected ? null : tailor))}
                                                aria-pressed={selected}
                                                className={cn('h-auto whitespace-normal justify-start',
                                                    'flex min-h-16 flex-col items-start justify-center gap-1 border bg-card px-3 py-2 text-left transition-colors focus-visible:ring-4 focus-visible:ring-ring/50 focus-visible:outline-none',
                                                    selected ? 'border-primary bg-primary/20' : 'hover:border-foreground/40',
                                                )}
                                            >
                                                <span className="flex w-full items-center justify-between gap-2 text-base font-bold">
                                                    {tailor.name}
                                                    {selected && <Check className="size-5 shrink-0" />}
                                                </span>
                                                <span className="flex items-center gap-2 text-sm text-muted-foreground">
                                                    {tailor.code}
                                                    {tailor.type === 'makloon' && <ToneBadge tone="qc">Makloon</ToneBadge>}
                                                </span>
                                            </Button>
                                        );
                                    })}
                                </div>
                            )}
                        </>
                    )}
                </Section>

                {/* overflow-visible so the search bar can stick under the header while the list scrolls. */}
                <Section title="2. Barang yang dibawa" icon={ShoppingBasket} className="overflow-visible">
                    <WarehouseItemPicker items={availableItems} cart={cart} onCart={setCart} />
                </Section>

                <Section title="3. Keterangan (opsional)" icon={ClipboardList}>
                    <div className="grid gap-4 sm:grid-cols-2">
                        <FormField label="Tanggal ambil" htmlFor="picked-at">
                            <NowDateTimeInput id="picked-at" value={cart.pickedAt} onChange={(value) => setCart(cart.withPickedAt(value))} />
                        </FormField>
                        <FormField label="Catatan" htmlFor="pickup-notes">
                            <Input id="pickup-notes" value={cart.notes} onChange={(event) => setCart(cart.withNotes(event.target.value))} />
                        </FormField>
                    </div>
                </Section>
            </div>

            <StickyBar
                title={`${cart.tailor ? cart.tailor.name : 'Pilih penjahit'} · ${cart.totalQty} pcs`}
                subtitle={`${cart.lines.length} barang${cart.tailor ? (cart.isMakloon ? ' · makloon' : '') : ''}`}
            >
                {cart.lines.length > 0 && (
                    <Button variant="outline" onClick={() => setCart(PickupCart.start(cart.tailor))} aria-label="Kosongkan">
                        <X />
                        <span className="hidden sm:inline">Kosongkan</span>
                    </Button>
                )}
                <Button size="lg" onClick={submit} disabled={!cart.isReady || processing}>
                    <HandPlatter />
                    Simpan<span className="hidden sm:inline"> ambil</span>
                </Button>
            </StickyBar>
        </AppLayout>
    );
}
