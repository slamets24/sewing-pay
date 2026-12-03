import type { WorkOrderItemRecord } from '@/types/sewing';

export type ItemStageFilter = 'all' | 'print' | 'cut' | 'vendor' | 'gudang' | 'jahit';

const STAGES: { value: ItemStageFilter; label: string; quantity: (item: WorkOrderItemRecord) => number }[] = [
    { value: 'all', label: 'Semua', quantity: (item) => item.planned_qty },
    { value: 'print', label: 'Printing', quantity: (item) => item.is_polosan ? 0 : item.printing_qty },
    { value: 'cut', label: 'Cutting', quantity: (item) => item.cutting_qty },
    { value: 'vendor', label: 'Vendor', quantity: (item) => (item.vendor_waiting_qty ?? 0) + (item.vendor_qty ?? 0) },
    { value: 'gudang', label: 'Gudang', quantity: (item) => item.available_qty },
    { value: 'jahit', label: 'Penjahit', quantity: (item) => item.sewing_qty },
];

const normalize = (value: string) => value.toLowerCase().replace(/\s+/g, ' ').trim();

/**
 * Narrows the article lines of one WO by free text (every word must match name, colour, size or barcode,
 * in any order: "aviri brown xl") and by the stage the pieces are in.
 */
export class WorkOrderItemFilter {
    constructor(
        readonly query: string = '',
        readonly stage: ItemStageFilter = 'all',
    ) {}

    withQuery(query: string): WorkOrderItemFilter {
        return new WorkOrderItemFilter(query, this.stage);
    }

    withStage(stage: ItemStageFilter): WorkOrderItemFilter {
        return new WorkOrderItemFilter(this.query, stage);
    }

    get isActive(): boolean {
        return normalize(this.query) !== '' || this.stage !== 'all';
    }

    apply(items: WorkOrderItemRecord[]): WorkOrderItemRecord[] {
        const stage = STAGES.find((option) => option.value === this.stage) ?? STAGES[0];

        return items.filter((item) => (stage.value === 'all' || stage.quantity(item) > 0) && WorkOrderItemFilter.matchesText(item, this.query));
    }

    /** Stage chips show pieces in each stage; empty stages are hidden. */
    stageOptions(items: WorkOrderItemRecord[]): { value: ItemStageFilter; label: string; count: number }[] {
        const byText = items.filter((item) => WorkOrderItemFilter.matchesText(item, this.query));

        return STAGES.map((option) => ({ value: option.value, label: option.label, count: byText.reduce((total, item) => total + option.quantity(item), 0) })).filter(
            (option) => option.value === 'all' || option.count > 0 || option.value === this.stage,
        );
    }

    static matchesText(item: WorkOrderItemRecord, query: string): boolean {
        const words = normalize(query).split(' ').filter(Boolean);
        if (words.length === 0) return true;

        const haystack = normalize([item.article_name, item.color, item.size, item.barcode_value, item.is_polosan ? 'polosan' : ''].filter(Boolean).join(' '));

        return words.every((word) => haystack.includes(word));
    }
}
