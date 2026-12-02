import { EmptyState } from "@/components/empty-state";
import { TrendChart } from "@/components/sewing/reports/trend-chart";
import type { TrendDay } from "@/components/sewing/reports/types";
import { PageIntro, Section } from "@/components/sewing/section";
import { StatTile } from "@/components/sewing/stat-tile";
import { Button } from "@/components/ui/button";
import { Card } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import AppLayout from "@/layouts/app-layout";
import {
    formatDate,
    formatIdr,
    progressPercent,
    variantLabel,
} from "@/lib/format";
import { cn } from "@/lib/utils";
import type { MakloonPieceRow } from "@/types/sewing";
import { Link, router } from "@inertiajs/react";
import {
    CheckCircle2,
    Clock,
    Filter,
    Hand,
    PackageCheck,
    Shirt,
    Trophy,
    Users,
    Wallet,
} from "lucide-react";
import { useState } from "react";

type MakloonStats = {
    delivered_qty: number;
    delivered_amount: number;
    picked_qty: number;
    holding_qty: number;
    active_tailors: number;
    revision_qty: number;
    quality_rate: number;
    avg_days: number | null;
    unpaid_amount: number;
};

type MakloonTailorRow = {
    id: number;
    name: string;
    code: string | null;
    picked_qty: number;
    delivered_qty: number;
    delivered_amount: number;
    holding_qty: number;
    oldest_holding_days: number | null;
    revision_qty: number;
    quality_rate: number | null;
    avg_days: number | null;
    unpaid_amount: number;
    holding: MakloonPieceRow[];
};

type MakloonStatsProps = {
    stats: MakloonStats;
    trend: (TrendDay & { picked_qty: number })[];
    tailors: MakloonTailorRow[];
    topArticles: { name: string; qty: number; amount: number }[];
    filters: { preset: string; from: string; to: string };
};

const PRESETS = [
    { id: "7_days", label: "7 Hari" },
    { id: "14_days", label: "14 Hari" },
    { id: "30_days", label: "30 Hari" },
    { id: "this_month", label: "Bulan Ini" },
    { id: "custom", label: "Kustom" },
];

const days = (value: number | null) =>
    value === null ? "-" : `${value.toLocaleString("id-ID")} hari`;

/** Statistik khusus penjahit makloon (menu terpisah dari Rekap Produksi). */
export default function MakloonStatsIndex({
    stats,
    trend,
    tailors,
    topArticles,
    filters,
}: MakloonStatsProps) {
    const [preset, setPreset] = useState(filters.preset);
    const [from, setFrom] = useState(filters.from);
    const [to, setTo] = useState(filters.to);
    const visit = (params: Record<string, string>) =>
        router.get(route("makloon-stats.index"), params, {
            preserveState: true,
            preserveScroll: true,
        });
    const maxArticle = Math.max(
        ...topArticles.map((article) => article.qty),
        1,
    );

    return (
        <AppLayout title="Statistik makloon" shortTitle="Statistik makloon">
            <div className="flex flex-col gap-5">
                <PageIntro
                    hideTextOnPhone
                    actions={
                        <Button asChild variant="outline">
                            <Link href={route("makloon-payouts.index")}>
                                <Wallet />
                                Pembayaran makloon
                            </Link>
                        </Button>
                    }
                >
                    Ambilan, setoran, nilai, sisa di tangan, revisi, dan lama
                    pengerjaan khusus penjahit makloon.{" "}
                    {formatDate(filters.from)} – {formatDate(filters.to)}.
                </PageIntro>

                <Card asChild>
                    <div className="flex flex-col gap-3 border bg-card p-4 sm:flex-row sm:items-center sm:justify-between">
                        <div className="flex flex-wrap items-center gap-1.5">
                            <span className="mr-1 hidden items-center gap-1 text-xs font-bold tracking-wider text-muted-foreground uppercase sm:flex">
                                <Filter className="size-3.5" />
                                Periode:
                            </span>
                            {PRESETS.map((option) => (
                                <Button
                                    key={option.id}
                                    type="button"
                                    variant={
                                        preset === option.id
                                            ? "default"
                                            : "secondary"
                                    }
                                    aria-pressed={preset === option.id}
                                    className="h-auto px-3 py-1.5 text-xs"
                                    onClick={() => {
                                        setPreset(option.id);
                                        if (option.id !== "custom")
                                            visit({ preset: option.id });
                                    }}
                                >
                                    {option.label}
                                </Button>
                            ))}
                        </div>
                        {preset === "custom" && (
                            <div className="flex flex-wrap items-center gap-2">
                                <Input
                                    type="date"
                                    aria-label="Dari tanggal"
                                    value={from}
                                    max={to}
                                    onChange={(event) =>
                                        setFrom(event.target.value)
                                    }
                                    className="h-9 w-auto"
                                />
                                <span className="text-muted-foreground">–</span>
                                <Input
                                    type="date"
                                    aria-label="Sampai tanggal"
                                    value={to}
                                    min={from}
                                    onChange={(event) =>
                                        setTo(event.target.value)
                                    }
                                    className="h-9 w-auto"
                                />
                                <Button
                                    type="button"
                                    size="sm"
                                    className="h-9"
                                    onClick={() =>
                                        visit({ preset: "custom", from, to })
                                    }
                                >
                                    Terapkan
                                </Button>
                            </div>
                        )}
                    </div>
                </Card>

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <StatTile
                        label="Disetor"
                        value={`${stats.delivered_qty} pcs`}
                        hint={formatIdr(stats.delivered_amount)}
                        icon={PackageCheck}
                        tone="done"
                    />
                    <StatTile
                        label="Diambil"
                        value={`${stats.picked_qty} pcs`}
                        hint={`${stats.active_tailors} makloon aktif`}
                        icon={Hand}
                        tone="ready"
                    />
                    <StatTile
                        label="Masih di tangan"
                        value={`${stats.holding_qty} pcs`}
                        hint="Hari ini, semua makloon"
                        icon={Shirt}
                        tone="sewing"
                    />
                    <StatTile
                        label="Belum dibayar"
                        value={formatIdr(stats.unpaid_amount)}
                        hint="Semua setoran belum dicairkan"
                        icon={Wallet}
                        tone="primary"
                    />
                    <StatTile
                        label="Kualitas"
                        value={`${stats.quality_rate.toLocaleString("id-ID")}%`}
                        hint={`${stats.revision_qty} pcs revisi`}
                        icon={CheckCircle2}
                        tone="qc"
                    />
                    <StatTile
                        label="Rata-rata lama"
                        value={days(stats.avg_days)}
                        hint="Dari diambil sampai disetor"
                        icon={Clock}
                        tone="neutral"
                    />
                </div>

                <TrendChart trend={trend} />

                <Section
                    title="Per makloon"
                    icon={Users}
                    description={`${tailors.length} makloon`}
                >
                    {tailors.length === 0 ? (
                        <EmptyState>
                            Belum ada aktivitas makloon di periode ini.
                        </EmptyState>
                    ) : (
                        <div className="flex flex-col gap-3">
                            {tailors.map((tailor) => (
                                <TailorStats key={tailor.id} tailor={tailor} />
                            ))}
                        </div>
                    )}
                </Section>

                {topArticles.length > 0 && (
                    <Section
                        title="Artikel terbanyak disetor makloon"
                        icon={Trophy}
                    >
                        <ul className="flex flex-col gap-2.5">
                            {topArticles.map((article) => (
                                <li
                                    key={article.name}
                                    className="flex flex-col gap-1"
                                >
                                    <div className="flex justify-between gap-3 text-sm">
                                        <span className="font-semibold">
                                            {article.name}
                                        </span>
                                        <span className="tabular text-muted-foreground">
                                            {article.qty} pcs ·{" "}
                                            {formatIdr(article.amount)}
                                        </span>
                                    </div>
                                    <div className="h-2 rounded-full bg-muted">
                                        <div
                                            className="h-2 rounded-full bg-primary"
                                            style={{
                                                width: `${progressPercent(article.qty, maxArticle)}%`,
                                            }}
                                        />
                                    </div>
                                </li>
                            ))}
                        </ul>
                    </Section>
                )}
            </div>
        </AppLayout>
    );
}

function TailorStats({ tailor }: { tailor: MakloonTailorRow }) {
    const stale = (tailor.oldest_holding_days ?? 0) > 14;

    return (
        <div className="rounded-lg border p-3">
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <p className="text-base font-bold">
                    {tailor.name}{" "}
                    {tailor.code && (
                        <span className="text-sm font-normal text-muted-foreground">
                            · {tailor.code}
                        </span>
                    )}
                </p>
                {tailor.unpaid_amount > 0 && (
                    <span className="text-sm font-semibold text-primary tabular">
                        Belum dibayar {formatIdr(tailor.unpaid_amount)}
                    </span>
                )}
            </div>
            <dl className="mt-2 grid grid-cols-3 gap-x-3 gap-y-2 text-sm sm:grid-cols-6">
                <Cell label="Diambil" value={`${tailor.picked_qty} pcs`} />
                <Cell
                    label="Disetor"
                    value={`${tailor.delivered_qty} pcs`}
                    hint={formatIdr(tailor.delivered_amount)}
                />
                <Cell
                    label="Di tangan"
                    value={`${tailor.holding_qty} pcs`}
                    hint={
                        tailor.oldest_holding_days !== null
                            ? `terlama ${tailor.oldest_holding_days} hari`
                            : undefined
                    }
                    warn={stale}
                />
                <Cell label="Revisi" value={`${tailor.revision_qty} pcs`} />
                <Cell
                    label="Kualitas"
                    value={
                        tailor.quality_rate === null
                            ? "-"
                            : `${tailor.quality_rate.toLocaleString("id-ID")}%`
                    }
                />
                <Cell label="Rata-rata lama" value={days(tailor.avg_days)} />
            </dl>
            {tailor.holding.length > 0 && (
                <details className="mt-2 rounded-md bg-muted/40 px-3 py-2">
                    <summary className="cursor-pointer text-sm font-semibold select-none">
                        Lihat yang masih di tangan ({tailor.holding.length}{" "}
                        barang)
                    </summary>
                    <ul className="mt-2 flex flex-col gap-1 text-sm">
                        {tailor.holding.map((row, index) => (
                            <li
                                key={index}
                                className="flex justify-between gap-3"
                            >
                                <span className="min-w-0">
                                    {[
                                        row.wo_number,
                                        row.article,
                                        variantLabel(row.color, row.size),
                                    ]
                                        .filter(Boolean)
                                        .join(" · ")}
                                    {row.since && (
                                        <span className="text-muted-foreground">
                                            {" "}
                                            · sejak {formatDate(row.since)}
                                        </span>
                                    )}
                                </span>
                                <span className="shrink-0 font-semibold tabular">
                                    {row.qty} pcs
                                </span>
                            </li>
                        ))}
                    </ul>
                </details>
            )}
        </div>
    );
}

function Cell({
    label,
    value,
    hint,
    warn = false,
}: {
    label: string;
    value: string;
    hint?: string;
    warn?: boolean;
}) {
    return (
        <div className="min-w-0">
            <dt className="text-xs text-muted-foreground">{label}</dt>
            <dd
                className={cn(
                    "font-bold tabular",
                    warn && "text-stage-revision",
                )}
            >
                {value}
            </dd>
            {hint && (
                <dd
                    className={cn(
                        "truncate text-xs text-muted-foreground",
                        warn && "text-stage-revision",
                    )}
                >
                    {hint}
                </dd>
            )}
        </div>
    );
}
