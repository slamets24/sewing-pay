import { EmptyState } from "@/components/empty-state";
import { DeskVariantRow } from "@/components/sewing/desk/desk-lines";
import { Button } from "@/components/ui/button";
import { Input } from "@/components/ui/input";
import {
    DeskItemSearch,
    variantQty,
    withVariantQty,
    type DeskGrouping,
} from "@/domain/production/desk-item-search";
import type { PickupCart } from "@/domain/production/pickup-cart";
import { dueLabel, variantLabel } from "@/lib/format";
import { cn } from "@/lib/utils";
import type { WorkOrderItemRecord } from "@/types/sewing";
import { Link } from "@inertiajs/react";
import { ClipboardList, Search, Shirt, X } from "lucide-react";
import {
    useId,
    useMemo,
    useRef,
    useState,
    type KeyboardEvent,
    type RefObject,
} from "react";
import { toast } from "sonner";

type WarehouseItemPickerProps = {
    items: WorkOrderItemRecord[];
    cart: PickupCart;
    onCart: (cart: PickupCart) => void;
    /** Lets the page focus / scroll to the search box. */
    searchRef?: RefObject<HTMLInputElement | null>;
    /** Negative margin + padding so the sticky search bar spans the card's full width. */
    bleedClassName?: string;
};

/**
 * Warehouse items to hand to a tailor: search by No. WO + artikel (or scan), grouped per artikel
 * — same colour/size across WOs merged into one row, taken from the most urgent WO first — or per WO.
 * Shared by Loket Cepat and the Ambil barang page so both behave the same.
 */
export function WarehouseItemPicker({
    items,
    cart,
    onCart,
    searchRef: externalRef,
    bleedClassName = "-mx-5 px-5",
}: WarehouseItemPickerProps) {
    const [itemQuery, setItemQuery] = useState("");
    const [woQuery, setWoQuery] = useState("");
    const [grouping, setGrouping] = useState<DeskGrouping>("article");
    const ownRef = useRef<HTMLInputElement>(null);
    const searchRef = externalRef ?? ownRef;
    const listId = useId();

    const itemSearch = useMemo(
        () => new DeskItemSearch(items, itemQuery, woQuery),
        [items, itemQuery, woQuery],
    );
    const itemGroups = useMemo(
        () => itemSearch.groups(grouping),
        [itemSearch, grouping],
    );
    // Rows on screen (one per colour/size per artikel), which is what "x barang cocok" counts.
    const resultCount = itemGroups.reduce(
        (sum, group) => sum + group.variants.length,
        0,
    );

    // Enter (or a barcode scanner, which types the code then Enter) adds 1 piece of the only match.
    const onSearchKey = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key !== "Enter") return;
        event.preventDefault();

        const target = itemSearch.target();
        if (!target) {
            if (!itemSearch.isEmpty)
                toast.info(
                    resultCount === 0
                        ? "Tidak ada barang yang cocok."
                        : `${resultCount} barang cocok — ketik lebih spesifik atau pilih dari daftar.`,
                );
            return;
        }

        const name = `${target[0].article_name} ${variantLabel(target[0].color, target[0].size)}`;
        const stock = target.reduce((sum, item) => sum + item.available_qty, 0);
        const next = variantQty(cart, target) + 1;
        if (next > stock) {
            toast.error(`Stok ${name} hanya ${stock} pcs.`);
            return;
        }

        onCart(withVariantQty(cart, target, next));
        toast.success(`${name} +1 (jadi ${next})`);
        setItemQuery("");
    };

    return (
        <>
            {/* Sticks under the page header: search stays in reach however long the list is. */}
            <div
                className={cn(
                    "sticky top-14 z-10 flex flex-col gap-2 border-b border-border/60 bg-card/95 py-2.5 backdrop-blur lg:top-[5.25rem]",
                    bleedClassName,
                )}
            >
                {/* Two boxes: nomor WO (optional) first, then artikel / warna / ukuran within it. */}
                <div className="flex gap-2">
                    <div className="relative w-36 shrink-0 sm:w-44">
                        <ClipboardList className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground" />
                        <Input
                            value={woQuery}
                            onChange={(e) => setWoQuery(e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === "Enter") {
                                    e.preventDefault();
                                    searchRef.current?.focus();
                                }
                            }}
                            list={listId}
                            placeholder="No. WO"
                            aria-label="Saring nomor WO"
                            inputMode="search"
                            enterKeyHint="next"
                            autoComplete="off"
                            className={cn(
                                "h-11 pl-8.5 text-base",
                                woQuery && "pr-8 border-primary bg-primary/5",
                            )}
                        />
                        <datalist id={listId}>
                            {itemSearch.workOrderNumbers().map((number) => (
                                <option key={number} value={number} />
                            ))}
                        </datalist>
                        {woQuery && (
                            <button
                                type="button"
                                aria-label="Hapus saringan WO"
                                onClick={() => setWoQuery("")}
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
                                    setItemQuery("");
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
                    <p className="min-w-0 flex-1 truncate text-xs text-muted-foreground">
                        {itemSearch.isEmpty
                            ? `${items.length} barang di gudang`
                            : `${resultCount} barang cocok`}
                        {woQuery &&
                            itemGroups.length > 0 &&
                            ` · ${new Set(itemGroups.flatMap((group) => group.items.map((item) => item.work_order_number))).size} WO`}
                        {itemSearch.target() && " · tekan Enter untuk +1"}
                    </p>
                    <div
                        role="group"
                        aria-label="Kelompokkan"
                        className="flex shrink-0 rounded-md bg-muted p-0.5 text-xs font-semibold"
                    >
                        {(["article", "wo"] as const).map((value) => (
                            <button
                                key={value}
                                type="button"
                                aria-pressed={grouping === value}
                                onClick={() => setGrouping(value)}
                                className={cn(
                                    "h-7 rounded px-2.5",
                                    grouping === value
                                        ? "bg-card text-foreground shadow-xs"
                                        : "text-muted-foreground",
                                )}
                            >
                                {value === "article" ? "Artikel" : "WO"}
                            </button>
                        ))}
                    </div>
                </div>
            </div>

            {items.length === 0 ? (
                <EmptyState className="text-base py-14">
                    Gudang kosong. Belum ada potongan hancaan siap di gudang.
                    <Button
                        asChild
                        variant="outline"
                        size="sm"
                        className="mt-3 "
                    >
                        <Link href={route("work-orders.index")}>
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
                                    {grouping === "article" ? (
                                        <Shirt className="size-3.5 shrink-0 text-primary" />
                                    ) : (
                                        <ClipboardList className="size-3.5 shrink-0 text-primary" />
                                    )}
                                    <span className="truncate">
                                        {group.title}
                                    </span>
                                </h4>
                                <span className="shrink-0 text-xs text-muted-foreground">
                                    {grouping === "wo" && group.dueAt
                                        ? `${dueLabel(group.dueAt)} · `
                                        : ""}
                                    {group.stock} pcs
                                </span>
                            </div>
                            {group.variants.map((variant) => (
                                <DeskVariantRow
                                    key={variant.key}
                                    items={variant.items}
                                    qty={variantQty(cart, variant.items)}
                                    onQty={(qty) =>
                                        onCart(
                                            withVariantQty(
                                                cart,
                                                variant.items,
                                                qty,
                                            ),
                                        )
                                    }
                                    showArticle={grouping === "wo"}
                                />
                            ))}
                        </div>
                    ))}

                    {itemGroups.length === 0 && (
                        <EmptyState>
                            Tidak ada barang gudang yang cocok dengan pencarian.
                        </EmptyState>
                    )}
                </div>
            )}
        </>
    );
}
