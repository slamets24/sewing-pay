import type { PickupCart } from '@/domain/production/pickup-cart';
import type { WorkOrderItemRecord } from '@/types/sewing';

export type DeskGrouping = 'article' | 'wo';

/**
 * One row on the desk: one colour/size of an article. Per artikel it gathers the same variant from every WO
 * (most urgent WO first, so pieces are taken from there first); per WO it is a single WO line.
 */
export type DeskVariant = {
    key: string;
    items: WorkOrderItemRecord[];
    stock: number;
};

export type DeskItemGroup = {
    key: string;
    title: string;
    /** Deadline of the most urgent line, shown on the group header. */
    dueAt: string | null;
    stock: number;
    items: WorkOrderItemRecord[];
    variants: DeskVariant[];
};

const variantKey = (item: WorkOrderItemRecord) => `${item.article_id}|${normalize(item.color ?? '')}|${normalize(item.size ?? '')}`;

/** Pieces of one variant currently in the basket. */
export const variantQty = (cart: PickupCart, items: WorkOrderItemRecord[]) => items.reduce((sum, item) => sum + cart.qtyOf(item.id), 0);

/** Puts `total` pieces of one variant in the basket, filling the most urgent WO first. */
export function withVariantQty(cart: PickupCart, items: WorkOrderItemRecord[], total: number): PickupCart {
    let remaining = Math.max(0, total);
    let next = cart;

    for (const item of items) {
        const take = Math.min(item.available_qty, remaining);
        next = next.withQty(item, take);
        remaining -= take;
    }

    return next;
}

const normalize = (value: string) => value.toLowerCase().replace(/\s+/g, ' ').trim();

/** "LOKA - 387", "loka387" and "387" all compare as letters and digits only. */
const compact = (value: string) => value.toLowerCase().replace(/[^a-z0-9]/g, '');

const haystack = (item: WorkOrderItemRecord) =>
    normalize([item.article_name, item.color, item.size, item.work_order_number, item.barcode_value].filter(Boolean).join(' '));

/** Deadline first (overdue on top, none last), then the older WO, so the most urgent pieces leave first. */
const byUrgency = (a: WorkOrderItemRecord, b: WorkOrderItemRecord) => {
    if (a.due_at !== b.due_at) {
        if (!a.due_at) return 1;
        if (!b.due_at) return -1;
        return a.due_at < b.due_at ? -1 : 1;
    }

    return (a.work_order_number ?? '').localeCompare(b.work_order_number ?? '', 'id', { numeric: true }) || a.id - b.id;
};

/**
 * Search for the quick desk: every word must match somewhere (article, colour, size, WO number or barcode), in any
 * order — "ammara l", "l ammara", "387 black" all work. A scanned barcode matches its line exactly.
 */
export class DeskItemSearch {
    private readonly words: string[];

    private readonly workOrder: string;

    /**
     * @param query        free text: article, colour, size, WO number or barcode
     * @param workOrderQuery optional second box: narrow to WO numbers containing this (e.g. "387")
     */
    constructor(
        private readonly items: WorkOrderItemRecord[],
        readonly query: string,
        readonly workOrderQuery = '',
    ) {
        this.words = normalize(query).split(' ').filter(Boolean);
        this.workOrder = compact(workOrderQuery);
    }

    get isEmpty(): boolean {
        return this.words.length === 0 && this.workOrder === '';
    }

    /** WO numbers in the warehouse, for the WO box's suggestions. */
    workOrderNumbers(): string[] {
        return [...new Set(this.items.map((item) => item.work_order_number).filter((number): number is string => Boolean(number)))].sort((a, b) =>
            a.localeCompare(b, 'id', { numeric: true }),
        );
    }

    results(): WorkOrderItemRecord[] {
        const inWorkOrder = this.workOrder === '' ? this.items : this.items.filter((item) => compact(item.work_order_number ?? '').includes(this.workOrder));

        const exact = this.barcodeHit(inWorkOrder);
        if (exact) return [exact];

        return inWorkOrder.filter((item) => this.words.every((word) => haystack(item).includes(word))).sort(byUrgency);
    }

    /**
     * The variant Enter (or a barcode scanner) should add to: an exact barcode, or results that are all the same
     * article · colour · size (possibly spread over several WOs).
     */
    target(): WorkOrderItemRecord[] | null {
        if (this.isEmpty) return null;

        const results = this.results();
        if (results.length === 0) return null;

        const key = variantKey(results[0]);

        return results.every((item) => variantKey(item) === key) ? results : null;
    }

    groups(grouping: DeskGrouping): DeskItemGroup[] {
        const groups = new Map<string, DeskItemGroup>();

        for (const item of this.results()) {
            const key = grouping === 'article' ? `a:${item.article_id}` : `w:${item.work_order_number ?? '-'}`;
            const group = groups.get(key) ?? {
                key,
                title: grouping === 'article' ? item.article_name : (item.work_order_number ?? '-'),
                dueAt: item.due_at,
                stock: 0,
                items: [],
                variants: [],
            };

            group.items.push(item);
            group.stock += item.available_qty;

            const rowKey = grouping === 'article' ? variantKey(item) : `item:${item.id}`;
            const variant = group.variants.find((candidate) => candidate.key === rowKey);
            if (variant) {
                variant.items.push(item);
                variant.stock += item.available_qty;
            } else {
                group.variants.push({ key: rowKey, items: [item], stock: item.available_qty });
            }

            groups.set(key, group);
        }

        // Results are already in urgency order, so a group's first line is its most urgent one.
        return [...groups.values()];
    }

    private barcodeHit(items: WorkOrderItemRecord[]): WorkOrderItemRecord | null {
        const code = this.query.trim();
        if (code.length < 4 || /\s/.test(code)) return null;

        return items.find((item) => item.barcode_value && item.barcode_value === code) ?? null;
    }
}
