import { formatDate, formatIdr, variantLabel } from "@/lib/format";
import type { MakloonPieceRow, MakloonSlipRecord } from "@/types/sewing";

const pcs = (qty: number) => `${qty} pcs`;
export const itemName = (
    wo: string | null,
    article: string,
    color: string | null,
    size: string | null,
) =>
    [wo, [article, variantLabel(color, size)].filter(Boolean).join(" ")]
        .filter(Boolean)
        .join(" · ");

const pieceLines = (rows: MakloonPieceRow[], sinceLabel: string) =>
    rows.map(
        (row) =>
            `• ${itemName(row.wo_number, row.article, row.color, row.size)}: ${pcs(row.qty)}${row.since ? ` (${sinceLabel} ${formatDate(row.since)})` : ""}`,
    );

/** Setoran digabung per WO + artikel + warna/ukuran + tarif, supaya pesan WA tetap pendek. */
export function groupedLines(slip: MakloonSlipRecord) {
    const groups = new Map<
        string,
        { name: string; qty: number; rate: number; subtotal: number }
    >();

    for (const line of slip.lines) {
        const key = [
            line.wo_number,
            line.article,
            line.color,
            line.size,
            line.rate,
        ].join("|");
        const group = groups.get(key) ?? {
            name: itemName(line.wo_number, line.article, line.color, line.size),
            qty: 0,
            rate: line.rate,
            subtotal: 0,
        };
        group.qty += line.qty;
        group.subtotal += line.subtotal;
        groups.set(key, group);
    }

    return [...groups.values()];
}

/** Rekap satu makloon untuk WhatsApp: yang disetor (dibayar), yang diambil periode itu, dan sisa di tangan. */
export function makloonSlipText(
    slip: MakloonSlipRecord,
    periodLabel: string,
): string {
    const lines = [
        `*Rekap Makloon · ${slip.tailor.name}*`,
        `Periode ${periodLabel}`,
        "",
    ];

    lines.push(`*Disetor: ${pcs(slip.delivered_qty)}*`);
    lines.push(
        ...(slip.lines.length > 0
            ? groupedLines(slip).map(
                  (g) =>
                      `• ${g.name}: ${g.qty} × ${formatIdr(g.rate)} = ${formatIdr(g.subtotal)}`,
              )
            : ["• Belum ada setoran."]),
    );

    if (slip.adjustment_amount !== 0) {
        lines.push(`Total setoran: ${formatIdr(slip.gross_amount)}`);
        lines.push(
            `${slip.adjustment_amount < 0 ? "Potongan" : "Tambahan"}: ${formatIdr(Math.abs(slip.adjustment_amount))}${slip.notes ? ` (${slip.notes})` : ""}`,
        );
    }

    lines.push(`*Dibayar: ${formatIdr(slip.net_amount)}*`, "");
    lines.push(`*Diambil periode ini: ${pcs(slip.picked_qty)}*`);
    lines.push(
        ...(slip.picked.length > 0
            ? pieceLines(slip.picked, "diambil")
            : ["• Tidak ada ambilan."]),
    );
    lines.push("", `*Masih di tangan: ${pcs(slip.holding_qty)}*`);
    lines.push(
        ...(slip.holding.length > 0
            ? pieceLines(slip.holding, "sejak")
            : ["• Tidak ada."]),
    );

    return lines.join("\n");
}

/** wa.me ke nomor makloon (08… → 628…), atau tanpa nomor kalau belum diisi. */
export function makloonWhatsappUrl(phone: string | null, text: string): string {
    const digits = (phone ?? "").replace(/\D/g, "").replace(/^0/, "62");

    return `https://wa.me/${digits}?text=${encodeURIComponent(text)}`;
}
