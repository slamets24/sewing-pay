import type { WorkOrderItemRecord } from '@/types/sewing';

export type DeskGrouping = 'article' | 'wo';

export type DeskItemGroup = {
    key: string;
    title: string;
    /** Deadline of the most urgent line, shown on the group header. */
    dueAt: string | null;
    stock: number;
    items: WorkOrderItemRecord[];
};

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

    /** The one line Enter (or a barcode scanner) should add: an exact barcode, or the only result. */
    target(): WorkOrderItemRecord | null {
        if (this.isEmpty) return null;

        const results = this.results();

        return results.length === 1 ? results[0] : null;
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
            };

            group.items.push(item);
            group.stock += item.available_qty;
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

/**
 * Articles this tailor usually sews — what they hold now and what they delivered lately — as one-tap search chips.
 * Only articles that are actually in the warehouse are offered.
 */
export function usualArticles(recentArticleNames: string[], items: WorkOrderItemRecord[], limit = 6): string[] {
    const inStock = new Set(items.map((item) => normalize(item.article_name)));
    const seen = new Set<string>();
    const names: string[] = [];

    for (const name of recentArticleNames) {
        const key = normalize(name);
        if (!key || seen.has(key) || !inStock.has(key)) continue;
        seen.add(key);
        names.push(name);
        if (names.length >= limit) break;
    }

    return names;
}
