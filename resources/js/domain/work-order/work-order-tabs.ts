import { NO_BRAND, normalizeBrand } from "@/domain/work-order/wa-report";
import { daysUntil } from "@/lib/format";
import type { WorkOrderSummary } from "@/types/sewing";

/**
 * "open" = Semua (yang masih berjalan), "done" = Selesai jahit, "brand:<nama>" = berjalan untuk satu brand,
 * "hidden" = masih berjalan di OPSEW tapi sudah dinonaktifkan di packing, "packing-done" = masih berjalan di OPSEW tapi
 * statusnya sudah selesai di packing. Keduanya tidak ikut Semua / brand, supaya jumlahnya sama dengan WO aktif di packing.
 */
export type WorkOrderTab =
    "open" | "done" | "hidden" | "packing-done" | `brand:${string}`;

/** Masih berjalan di OPSEW, tapi tidak lagi tampil di WO aktif packing. */
const outsidePackingTab = (workOrder: WorkOrderSummary): WorkOrderTab | null =>
    workOrder.packing_hidden
        ? "hidden"
        : workOrder.packing_done
          ? "packing-done"
          : null;

export type DueFilter = "all" | "overdue" | "d3" | "d7" | "none";

export const DUE_FILTERS: { value: DueFilter; label: string }[] = [
    { value: "all", label: "Semua tenggat" },
    { value: "overdue", label: "Lewat deadline" },
    { value: "d3", label: "≤ 3 hari lagi" },
    { value: "d7", label: "≤ 7 hari lagi" },
    { value: "none", label: "Tanpa deadline" },
];

/** Brands in one WO, from its article lines (a WO can hold several brands). */
export const brandsOfWorkOrder = (workOrder: WorkOrderSummary): string[] => {
    const brands = new Set(
        (workOrder.article_lines ?? []).map((line) =>
            normalizeBrand(line.brand),
        ),
    );

    return brands.size > 0 ? [...brands] : [NO_BRAND];
};

const matchesDue = (workOrder: WorkOrderSummary, due: DueFilter): boolean => {
    if (due === "all") return true;
    if (!workOrder.due_at) return due === "none";
    if (due === "none") return false;

    const days = daysUntil(workOrder.due_at);

    return due === "overdue" ? days < 0 : due === "d3" ? days <= 3 : days <= 7;
};

const matchesTab = (
    workOrder: WorkOrderSummary,
    tab: WorkOrderTab,
): boolean => {
    if (tab === "done") return workOrder.is_done;
    if (workOrder.is_done) return false;
    const outside = outsidePackingTab(workOrder);
    if (tab === "hidden" || tab === "packing-done") return outside === tab;
    if (outside) return false;
    if (tab === "open") return true;

    return brandsOfWorkOrder(workOrder).includes(tab.slice("brand:".length));
};

/**
 * Nearest deadline first (overdue at the very top), WOs without a deadline after those, and within the same
 * deadline the oldest WO first — so the newest WO ends up at the bottom.
 */
const byDeadline = (a: WorkOrderSummary, b: WorkOrderSummary): number => {
    if (a.due_at !== b.due_at) {
        if (!a.due_at) return 1;
        if (!b.due_at) return -1;
        return a.due_at < b.due_at ? -1 : 1;
    }

    const orderedA = a.ordered_at ?? "";
    const orderedB = b.ordered_at ?? "";

    return orderedA !== orderedB ? (orderedA < orderedB ? -1 : 1) : a.id - b.id;
};

export class WorkOrderBoard {
    constructor(private readonly workOrders: WorkOrderSummary[]) {}

    /** Tabs with counts: Semua (berjalan), one per brand (A–Z), Selesai / Nonaktif di packing (if any), Selesai. */
    tabs(): { value: WorkOrderTab; label: string; count: number }[] {
        const notDone = this.workOrders.filter(
            (workOrder) => !workOrder.is_done,
        );
        const open = notDone.filter(
            (workOrder) => !outsidePackingTab(workOrder),
        );
        const hiddenCount = notDone.filter(
            (workOrder) => outsidePackingTab(workOrder) === "hidden",
        ).length;
        const packingDoneCount = notDone.filter(
            (workOrder) => outsidePackingTab(workOrder) === "packing-done",
        ).length;
        const perBrand = new Map<string, number>();

        for (const workOrder of open) {
            for (const brand of brandsOfWorkOrder(workOrder))
                perBrand.set(brand, (perBrand.get(brand) ?? 0) + 1);
        }

        // A–Z like the WO list in packingv2; "Tanpa brand" last.
        const brands = [...perBrand.entries()].sort(([nameA], [nameB]) =>
            nameA === NO_BRAND
                ? 1
                : nameB === NO_BRAND
                  ? -1
                  : nameA.localeCompare(nameB, "id", { sensitivity: "base" }),
        );

        return [
            { value: "open", label: "Semua", count: open.length },
            // A single brand tab would just repeat "Semua".
            ...(brands.length > 1
                ? brands.map(([name, count]) => ({
                      value: `brand:${name}` as WorkOrderTab,
                      label: name,
                      count,
                  }))
                : []),
            ...(packingDoneCount > 0
                ? [
                      {
                          value: "packing-done" as WorkOrderTab,
                          label: "Selesai di packing",
                          count: packingDoneCount,
                      },
                  ]
                : []),
            ...(hiddenCount > 0
                ? [
                      {
                          value: "hidden" as WorkOrderTab,
                          label: "Nonaktif di packing",
                          count: hiddenCount,
                      },
                  ]
                : []),
            {
                value: "done",
                label: "Selesai",
                count: this.workOrders.length - notDone.length,
            },
        ];
    }

    /** How many WOs of the tab fall in each deadline window. */
    dueCounts(tab: WorkOrderTab): Record<DueFilter, number> {
        const inTab = this.workOrders.filter((workOrder) =>
            matchesTab(workOrder, tab),
        );

        return Object.fromEntries(
            DUE_FILTERS.map((filter) => [
                filter.value,
                inTab.filter((workOrder) => matchesDue(workOrder, filter.value))
                    .length,
            ]),
        ) as Record<DueFilter, number>;
    }

    visible(tab: WorkOrderTab, due: DueFilter): WorkOrderSummary[] {
        return this.workOrders
            .filter(
                (workOrder) =>
                    matchesTab(workOrder, tab) && matchesDue(workOrder, due),
            )
            .sort(byDeadline);
    }

    static brandOfTab(tab: WorkOrderTab): string | null {
        return tab.startsWith("brand:") ? tab.slice("brand:".length) : null;
    }
}
