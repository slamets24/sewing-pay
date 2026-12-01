import { formatDate, todayIso } from '@/lib/format';
import type { WorkOrderSummary } from '@/types/sewing';

const pcs = (qty: number) => `${qty.toLocaleString('id-ID')} pcs`;

type Line = NonNullable<WorkOrderSummary['article_lines']>[number];

export const NO_BRAND = 'Tanpa brand';

/**
 * One spelling per brand: "Azzahra", "AZZAHRA" and " azzahra " are the same brand. Brand names in packingv2 were
 * renamed to capitals, while older articles still carry the old spelling, so everything is shown in capitals.
 */
export const normalizeBrand = (brand: string | null | undefined) => brand?.replace(/\s+/g, ' ').trim().toLocaleUpperCase('id') || NO_BRAND;

/** Brand of one article line, as written in the article master (packingv2). */
export const brandOf = (line: Line) => normalizeBrand(line.brand);

const hasStock = (line: Line) => line.warehouse_qty + line.sewing_qty > 0;
const linesOf = (workOrder: WorkOrderSummary, brand?: string) => (workOrder.article_lines ?? []).filter((line) => brand === undefined || brandOf(line) === brand);
const sum = (lines: Line[], pick: (line: Line) => number) => lines.reduce((total, line) => total + pick(line), 0);

const section = (title: string, lines: Line[], pick: (line: Line) => number) => {
    const rows = lines.filter((line) => pick(line) > 0);
    return rows.length === 0 ? [] : [`${title}:`, ...rows.map((line) => `• ${line.name}: ${pcs(pick(line))}`)];
};

const stockBlock = (lines: Line[]) => [...section('Di gudang', lines, (line) => line.warehouse_qty), ...section('Di penjahit', lines, (line) => line.sewing_qty)];

const totalsLine = (lines: Line[]) => `Di gudang ${pcs(sum(lines, (line) => line.warehouse_qty))} · Di penjahit ${pcs(sum(lines, (line) => line.sewing_qty))}`;

const today = () => formatDate(todayIso());

export const warehouseTotal = (workOrder: WorkOrderSummary) => sum(linesOf(workOrder), (line) => line.warehouse_qty);
export const sewingTotal = (workOrder: WorkOrderSummary) => sum(linesOf(workOrder), (line) => line.sewing_qty);

/** Brands that have pieces in the warehouse or at a tailor, A–Z with "Tanpa brand" last. */
export function reportBrands(workOrders: WorkOrderSummary[]): string[] {
    const brands = new Set(workOrders.flatMap((workOrder) => linesOf(workOrder).filter(hasStock).map(brandOf)));

    return [...brands].sort((a, b) => (a === NO_BRAND ? 1 : b === NO_BRAND ? -1 : a.localeCompare(b, 'id')));
}

/**
 * Laporan satu WO untuk grup WhatsApp: hanya barang yang ada di gudang dan yang sedang di penjahit,
 * per nama artikel (tanpa rincian warna/ukuran). WO berisi lebih dari satu brand dipisah per brand.
 * `brand` membatasi ke satu brand saja. *tebal* memakai format WhatsApp.
 */
export function workOrderWaText(workOrder: WorkOrderSummary, brand?: string): string {
    const lines = linesOf(workOrder, brand);
    const brands = brand === undefined ? reportBrands([workOrder]) : [brand];

    const body =
        brands.length > 1
            ? brands.flatMap((name) => ['', `_${name}_`, ...stockBlock(lines.filter((line) => brandOf(line) === name))]).slice(1)
            : stockBlock(lines);
    const header = brands.length === 1 && brands[0] !== NO_BRAND && brand === undefined ? `*${workOrder.number}* · ${brands[0]}` : `*${workOrder.number}*`;

    return [header, ...(body.length > 0 ? body : ['Tidak ada barang di gudang maupun di penjahit.'])].join('\n');
}

/** WO of one brand (only that brand's lines), skipping WOs with nothing in the warehouse or at a tailor. */
function brandSection(workOrders: WorkOrderSummary[], brand: string): string[] {
    const shown = workOrders.filter((workOrder) => linesOf(workOrder, brand).some(hasStock));

    return shown.map((workOrder) => workOrderWaText(workOrder, brand));
}

/**
 * Beberapa WO sekaligus, dipisah per brand: tiap brand punya judul dan totalnya sendiri.
 * Dengan `brand`, hanya laporan brand itu (untuk dikirim ke grup brand masing-masing).
 */
export function workOrdersWaText(workOrders: WorkOrderSummary[], title: string, brand?: string): string {
    const brands = brand === undefined ? reportBrands(workOrders) : [brand];
    const allLines = workOrders.flatMap((workOrder) => linesOf(workOrder, brand));

    if (brands.length === 0) {
        return [`*${title}* · ${today()}`, '', 'Tidak ada barang di gudang maupun di penjahit.'].join('\n');
    }

    if (brand !== undefined) {
        return [`*${title} — ${brand}* · ${today()}`, totalsLine(allLines), '', brandSection(workOrders, brand).join('\n\n')].join('\n');
    }

    const sections = brands.map((name) => {
        const brandLines = workOrders.flatMap((workOrder) => linesOf(workOrder, name));

        return [`*━━ ${name.toUpperCase()} ━━*`, totalsLine(brandLines), '', brandSection(workOrders, name).join('\n\n')].join('\n');
    });

    return [`*${title}* · ${today()}`, `Total: ${totalsLine(allLines)}`, '', sections.join('\n\n\n')].join('\n');
}

/** Salin ke papan klip; ada cadangan untuk browser yang dibuka lewat http (bukan https), mis. IP lokal. */
export async function copyText(text: string): Promise<boolean> {
    try {
        if (navigator.clipboard && window.isSecureContext) {
            await navigator.clipboard.writeText(text);
            return true;
        }
    } catch {
        // lanjut ke cara lama
    }

    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.appendChild(area);
    area.select();
    let ok = false;
    try {
        ok = document.execCommand('copy');
    } catch {
        ok = false;
    }
    document.body.removeChild(area);
    return ok;
}

export const whatsappShareUrl = (text: string) => `https://wa.me/?text=${encodeURIComponent(text)}`;
