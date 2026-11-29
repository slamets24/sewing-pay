import { Card } from '@/components/ui/card';
import { Label } from '@/components/ui/label';
import { ConfirmButton } from '@/components/confirm-button';
import { FormField } from '@/components/form-field';
import { TailorSelect } from '@/components/sewing/quality/record-selects';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import { formatDateTime, formatIdr } from '@/lib/format';
import { floorActions } from '@/services/floor-actions';
import type { ArticleRecord, PriceBenchmarkRow, TailorRecord, WorkHoursSetting } from '@/types/sewing';
import { useForm } from '@inertiajs/react';
import { Check, Clock, LoaderCircle, Trash2 } from 'lucide-react';
import { useState, type FormEvent } from 'react';

type TailorChoice = Pick<TailorRecord, 'id' | 'name' | 'code' | 'type'>;

type PriceBenchmarkSheetProps = {
    article: ArticleRecord | null;
    tailors: TailorChoice[];
    hourlyRate: number;
    /** Pilihan jam kerja + standar harian dari menu Pengaturan. */
    workHours: WorkHoursSetting;
    /** Jam kerja penjahit yang hadir hari ini (absensi), per tailor_id. */
    todayAttendanceHours: Record<number, number>;
    /** articles.update — may set the official rate from the benchmark. */
    canAdoptRate: boolean;
    /** articles.samples — may record and delete sample times. */
    canManageSamples: boolean;
    onOpenChange: (open: boolean) => void;
};

const ROLE_LABEL: Record<NonNullable<PriceBenchmarkRow['role']>, string> = {
    tercepat: 'Tercepat',
    sedang: 'Sedang',
    terlambat: 'Terlambat',
    sampel: 'Sample',
    tengah: 'Nilai tengah',
};

const roundingText = (rounding?: number) => (!rounding ? 'tanpa pembulatan' : `dibulatkan ke ${formatIdr(rounding)}`);

/** Sample times and the benchmark they produce. Adopting the number is a separate step from recording a sample. */
/** YYYY-MM-DD di zona waktu browser. */
const todayString = () => {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};

/** Sample times and the benchmark they produce. Adopting the number is a separate step from recording a sample. */
/** Sample times and the benchmark they produce. Adopting the number is a separate step from recording a sample. */
export function PriceBenchmarkSheet({ article, tailors, workHours, todayAttendanceHours, canAdoptRate, canManageSamples, onOpenChange }: PriceBenchmarkSheetProps) {
    const benchmark = article?.benchmark ?? null;
    const [adopting, setAdopting] = useState(false);

    const form = useForm({
        tailor_id: '' as number | '',
        sample_date: todayString(),
        color: '',
        hours_part: '' as number | '',
        minutes_part: '' as number | '',
    });
    form.transform((data) => ({
        tailor_id: data.tailor_id,
        sample_date: data.sample_date,
        color: data.color,
        duration_minutes: (Number(data.hours_part) || 0) * 60 + (Number(data.minutes_part) || 0) || null,
    }));

    const minutes = (Number(form.data.hours_part) || 0) * 60 + (Number(form.data.minutes_part) || 0);
    // Perkiraan saja: harga pasti memakai jam kerja aktual setelah jam pulang penjahit tercatat.
    const knownHours = form.data.tailor_id !== '' && form.data.sample_date === todayString() ? (todayAttendanceHours[form.data.tailor_id] ?? null) : null;
    const estimateHours = knownHours ?? workHours.default_hours;
    const estimateDaily = workHours.options.find((option) => option.hours === estimateHours)?.daily_rate ?? 0;
    const perHour = estimateHours > 0 ? estimateDaily / estimateHours : 0;
    const estimate = minutes > 0 ? Math.round((perHour * minutes) / 60) : null;

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (!article) return;

        form.post(route('articles.samples.store', article.id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => form.reset('color', 'hours_part', 'minutes_part'),
        });
    };

    const adopt = () => {
        if (!article || benchmark?.suggested_rate == null) return;

        floorActions.send(
            'patch',
            route('articles.update', article.id),
            { sewing_rate: benchmark.suggested_rate },
            { onStart: () => setAdopting(true), onFinish: () => setAdopting(false) },
        );
    };

    const awaitingCount = benchmark?.samples.filter((sample) => sample.awaiting).length ?? 0;

    return (
        <Sheet open={article !== null} onOpenChange={onOpenChange}>
            <SheetContent side="right" className="w-full gap-0 sm:max-w-lg">
                <SheetHeader className="border-b bg-muted/60">
                    <SheetTitle className="font-display text-2xl font-bold uppercase">Patokan sample</SheetTitle>
                    <SheetDescription className="text-base text-muted-foreground">{article?.display_name}</SheetDescription>
                </SheetHeader>

                {article && (
                    <div className="flex min-h-0 flex-1 flex-col gap-5 overflow-y-auto p-4">
                        <BenchmarkMath article={article} adopting={adopting} canAdopt={canAdoptRate} onAdopt={adopt} />

                        {awaitingCount > 0 && (
                            <p className="rounded-md border border-amber-300 bg-amber-50 p-2 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                                {awaitingCount} sample menunggu absensi: harganya dihitung setelah jam pulang penjahitnya tercatat.
                            </p>
                        )}

                        {benchmark && benchmark.samples.length > 0 && (
                            <div className="flex flex-col gap-2">
                                <p className="text-xs font-semibold tracking-wider text-muted-foreground uppercase">Sample tercatat ({benchmark.samples.length})</p>
                                <ul className="flex flex-col gap-2">
                                    {benchmark.samples.map((sample) => (
                                        <Card asChild key={sample.id}>
                                            <li className="flex items-start justify-between gap-3 border bg-card p-3">
                                                <div className="min-w-0">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <p className="text-base font-semibold">{sample.color}</p>
                                                        {sample.awaiting ? (
                                                            <span className="rounded-full border border-amber-300 px-2 text-xs font-semibold text-amber-700">Menunggu absensi</span>
                                                        ) : (
                                                            <span className="text-sm font-bold text-emerald-600 dark:text-emerald-400">{formatIdr(sample.price)}</span>
                                                        )}
                                                    </div>
                                                    <p className="text-xs text-muted-foreground">
                                                        {sample.tailor_name} · {sample.minutes_label}
                                                        {!sample.awaiting && !sample.pieces && sample.working_hours ? ` · jam kerja ${sample.working_hours} jam` : ''}
                                                        {sample.started_at ? ` · ${sample.started_at.slice(0, 10)}` : ''}
                                                    </p>
                                                </div>
                                                {canManageSamples && <DeleteSample articleId={article.id} sampleId={sample.id} />}
                                            </li>
                                        </Card>
                                    ))}
                                </ul>
                            </div>
                        )}

                        {canManageSamples && (
                            <form onSubmit={submit} className="flex flex-col gap-4 border-t pt-4" noValidate>
                                <div>
                                    <p className="flex items-center gap-2 font-semibold">
                                        <Clock className="size-4" aria-hidden />
                                        Catat sample satu warna
                                    </p>
                                    <p className="text-xs text-muted-foreground">
                                        Harga = (standar harian ÷ jam kerja aktual hari itu) × lama menjahit sample. Jam kerja diambil dari absensi setelah jam pulang tercatat.
                                    </p>
                                </div>

                                <div className="grid gap-3 sm:grid-cols-[1fr_10rem]">
                                    <FormField label="Penjahit" htmlFor="sample-tailor" error={form.errors.tailor_id}>
                                        <TailorSelect
                                            id="sample-tailor"
                                            tailors={tailors}
                                            value={form.data.tailor_id === '' ? null : form.data.tailor_id}
                                            onChange={(tailorId) => form.setData('tailor_id', tailorId)}
                                            disabled={tailors.length === 0}
                                        />
                                    </FormField>
                                    <FormField label="Tanggal" htmlFor="sample-date" error={form.errors.sample_date}>
                                        <Input id="sample-date" type="date" max={todayString()} value={form.data.sample_date} onChange={(event) => form.setData('sample_date', event.target.value)} />
                                    </FormField>
                                </div>
                                {tailors.length === 0 && <p className="text-sm text-muted-foreground">Tambah penjahit aktif dulu.</p>}

                                <FormField label="Warna / label (opsional)" htmlFor="sample-color" error={form.errors.color}>
                                    <Input
                                        id="sample-color"
                                        list="sample-colors"
                                        placeholder="Kosong = Sample 1, 2, …"
                                        value={form.data.color}
                                        onChange={(event) => form.setData('color', event.target.value)}
                                        autoComplete="off"
                                    />
                                    <datalist id="sample-colors">
                                        {article.colors.map((color) => (
                                            <option key={color} value={color} />
                                        ))}
                                    </datalist>
                                </FormField>

                                <div className="flex flex-col gap-1.5">
                                    <Label htmlFor="sample-hours-part" className="text-xs font-medium text-muted-foreground">
                                        Lama menjahit sample
                                    </Label>
                                    <div className="flex items-center gap-2">
                                        <Input
                                            id="sample-hours-part"
                                            type="number"
                                            min={0}
                                            max={24}
                                            inputMode="numeric"
                                            placeholder="1"
                                            value={form.data.hours_part}
                                            onChange={(event) => form.setData('hours_part', event.target.value === '' ? '' : Number(event.target.value))}
                                            className="w-20 text-base font-semibold"
                                            aria-label="Jam"
                                        />
                                        <span className="text-sm text-muted-foreground">jam</span>
                                        <Input
                                            type="number"
                                            min={0}
                                            max={59}
                                            inputMode="numeric"
                                            placeholder="30"
                                            value={form.data.minutes_part}
                                            onChange={(event) => form.setData('minutes_part', event.target.value === '' ? '' : Number(event.target.value))}
                                            className="w-20 text-base font-semibold"
                                            aria-label="Menit"
                                        />
                                        <span className="text-sm text-muted-foreground">menit</span>
                                    </div>
                                    {(form.errors as Record<string, string | undefined>).duration_minutes && (
                                        <p className="text-xs text-destructive">{(form.errors as Record<string, string | undefined>).duration_minutes}</p>
                                    )}
                                </div>

                                {estimate !== null && (
                                    <div className="flex flex-col gap-0.5 rounded-lg bg-emerald-50 p-2 text-xs text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">
                                        <div className="flex items-center justify-between">
                                            <span>
                                                Perkiraan: {formatIdr(estimateDaily)} ÷ {estimateHours} jam × {(minutes / 60).toLocaleString('id-ID', { maximumFractionDigits: 2 })} jam
                                            </span>
                                            <strong className="text-sm font-bold">{formatIdr(estimate)}</strong>
                                        </div>
                                        <span className="opacity-80">
                                            {knownHours !== null ? `Jam kerja ${knownHours} jam dari absensi hari ini.` : `Belum ada absensi, perkiraan pakai ${estimateHours} jam.`} Angka pasti setelah jam pulang tercatat.
                                        </span>
                                    </div>
                                )}

                                <Button type="submit" disabled={form.processing || tailors.length === 0 || minutes <= 0} className="mt-1">
                                    {form.processing ? <LoaderCircle className="animate-spin" /> : <Clock />}
                                    Simpan sample
                                </Button>
                            </form>
                        )}
                    </div>
                )}
            </SheetContent>
        </Sheet>
    );
}

function BenchmarkMath({ article, adopting, canAdopt, onAdopt }: { article: ArticleRecord; adopting: boolean; canAdopt: boolean; onAdopt: () => void }) {
    const benchmark = article.benchmark;

    if (!benchmark || !benchmark.ready || benchmark.suggested_rate == null || benchmark.raw_average == null) {
        return (
            <p className="rounded-md border bg-muted/40 p-3 text-base">
                {benchmark ? `Sudah ${benchmark.color_count} dari ${benchmark.needed} sample.` : 'Belum ada sample. Patokan dihitung setelah jumlah sample minimal di Pengaturan terpenuhi.'}
            </p>
        );
    }

    const matches = article.sewing_rate === benchmark.suggested_rate;

    return (
        <div className="flex flex-col gap-3 rounded-md border bg-muted/40 p-3">
            <div>
                <p className="text-sm font-semibold text-muted-foreground">Patokan Tarif Resmi</p>
                <p className="font-display text-3xl leading-tight font-bold tabular text-primary">{formatIdr(benchmark.suggested_rate)}</p>
                <p className="text-xs text-muted-foreground">
                    {benchmark.method_label ?? 'Rata-rata'}: {formatIdr(benchmark.raw_average)}
                    {benchmark.adjustment_percent ? `, penyesuaian ${benchmark.adjustment_percent > 0 ? '+' : ''}${benchmark.adjustment_percent}% = ${formatIdr(benchmark.adjusted_average ?? benchmark.raw_average)}` : ''}, {roundingText(benchmark.rounding ?? 1000)}
                    {benchmark.calculated_at ? ` · Dihitung ${formatDateTime(benchmark.calculated_at)}` : ''}.
                </p>
            </div>

            <ul className="flex flex-col gap-2">
                {benchmark.points.map((point) => (
                    <li key={`${point.role}-${point.color}`} className="text-sm">
                        <span className="font-semibold">{point.role ? ROLE_LABEL[point.role] : 'Sample'}: </span>
                        {point.color} · {point.minutes_label} · <strong className="text-foreground">{formatIdr(point.price)}</strong> · {point.tailor_label}
                    </li>
                ))}
            </ul>

            {benchmark.others.length > 0 && (
                <div>
                    <p className="text-xs font-semibold text-muted-foreground">Tidak masuk hitungan (sample lainnya)</p>
                    <ul className="mt-1 flex flex-col gap-1">
                        {benchmark.others.map((row) => (
                            <li key={row.color} className="text-xs text-muted-foreground">
                                {row.color} · {row.minutes_label} · {formatIdr(row.price)} · {row.tailor_label}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {matches ? (
                <p className="text-xs font-semibold text-emerald-600 flex items-center gap-1">
                    <Check className="size-4" />
                    Tarif resmi sudah memakai patokan ini.
                </p>
            ) : (
                <p className="text-xs text-muted-foreground">
                    Tarif resmi saat ini: {article.sewing_rate > 0 ? formatIdr(article.sewing_rate) : 'Belum diatur'}.
                </p>
            )}

            {canAdopt && !matches && (
                <Button type="button" onClick={onAdopt} disabled={adopting} className="mt-1 font-bold">
                    {adopting ? <LoaderCircle className="animate-spin" /> : null}
                    Pakai Patokan {formatIdr(benchmark.suggested_rate)}
                </Button>
            )}
        </div>
    );
}

function DeleteSample({ articleId, sampleId }: { articleId: number; sampleId: number }) {
    const [busy, setBusy] = useState(false);

    return (
        <ConfirmButton
            confirmLabel="Hapus"
            disabled={busy}
            onConfirm={() => floorActions.send('delete', route('articles.samples.destroy', [articleId, sampleId]), {}, { onStart: () => setBusy(true), onFinish: () => setBusy(false) })}
            className="shrink-0"
            idleClassName="text-destructive hover:text-destructive"
        >
            <Trash2 className="size-4" />
            Hapus
        </ConfirmButton>
    );
}
