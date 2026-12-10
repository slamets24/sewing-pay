import { ConfirmAction } from '@/components/confirm-action';
import { PageIntro, Section } from '@/components/sewing/section';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect, NativeSelectOption } from '@/components/ui/native-select';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/app-layout';
import { formatIdr } from '@/lib/format';
import { Head, router } from '@inertiajs/react';
import { Calculator, CalendarRange, Clock, MessageSquareText, Plus, RefreshCw, RotateCcw, Save, Trash2, UtensilsCrossed } from 'lucide-react';
import { useId, useRef, useState } from 'react';
import { toast } from 'sonner';

type MealTier = { min_years: number; amount: number; target_deduction: number };
type MealSettings = {
    tiers: MealTier[];
    target_start: string;
    target_end: string;
};
type WorkHourOption = { hours: number; daily_rate: number };
type WorkHours = { options: WorkHourOption[]; default_hours: number };
type BenchmarkRules = {
    min_samples: number;
    method: string;
    rounding: number;
    adjustment_percent: number;
    fallback_hourly_rate: number;
};
type Option = { value: string; label: string };
type Placeholder = { token: string; label: string };

type SettingsProps = {
    meal: MealSettings;
    workHours: WorkHours;
    payoutPeriodDays: number;
    makloonPeriodDays: number;
    benchmark: BenchmarkRules;
    benchmarkMethods: Option[];
    roundingOptions: number[];
    slipMessage: { text: string; default: string; placeholders: Placeholder[] };
    updatedAt: Record<string, string | null>;
};

const showFirstError = (errors: Record<string, string>) => toast.error(Object.values(errors)[0] ?? 'Gagal menyimpan. Coba lagi.');

const numberOrZero = (value: string) => (value === '' ? 0 : Number(value));

const tierLabel = (tiers: MealTier[], index: number) => {
    const next = tiers[index + 1];
    const from = tiers[index].min_years;

    return next ? `${from}–${next.min_years} th` : `≥ ${from} th`;
};

const roundingLabel = (value: number) => (value === 0 ? 'Tidak dibulatkan' : `Ke ${formatIdr(value)} terdekat`);

function UpdatedAt({ value }: { value?: string | null }) {
    return value ? (
        <span className="text-xs text-muted-foreground">Terakhir diubah {value}</span>
    ) : (
        <span className="text-xs text-muted-foreground">Masih memakai nilai bawaan</span>
    );
}

/** Halaman Pengaturan: aturan yang sering berganti, diubah admin sendiri tanpa ubah kode. */
export default function SettingsIndex({
    meal,
    workHours,
    payoutPeriodDays,
    makloonPeriodDays,
    benchmark,
    benchmarkMethods,
    roundingOptions,
    slipMessage,
    updatedAt,
}: SettingsProps) {
    return (
        <AppLayout title="Pengaturan" shortTitle="Pengaturan">
            <Head title="Pengaturan" />

            <PageIntro>Aturan yang sering berganti. Perubahan langsung dipakai di absensi, patokan tarif sample, dan pesan slip gaji.</PageIntro>

            <div className="flex flex-col gap-5">
                <MealSettingsSection settings={meal} updatedAt={updatedAt.meal_allowance} />
                <WorkHoursSection settings={workHours} updatedAt={updatedAt.work_hours} />
                <PayoutPeriodSection days={payoutPeriodDays} makloonDays={makloonPeriodDays} updatedAt={updatedAt.payout_period} />
                <BenchmarkSection
                    rules={benchmark}
                    methods={benchmarkMethods}
                    roundingOptions={roundingOptions}
                    updatedAt={updatedAt.price_benchmark}
                />
                <SlipMessageSection {...slipMessage} updatedAt={updatedAt.slip_message} />
            </div>
        </AppLayout>
    );
}

/** Uang makan per masa kerja + potongan hari target. Absensi yang belum dibayar ikut dihitung ulang. */
function MealSettingsSection({ settings, updatedAt }: { settings: MealSettings; updatedAt?: string | null }) {
    const fieldId = useId();
    const [tiers, setTiers] = useState<MealTier[]>(settings.tiers);
    const [targetStart, setTargetStart] = useState(settings.target_start);
    const [targetEnd, setTargetEnd] = useState(settings.target_end);
    const [busy, setBusy] = useState(false);

    const updateTier = (index: number, key: keyof MealTier, value: string) =>
        setTiers(tiers.map((tier, i) => (i === index ? { ...tier, [key]: numberOrZero(value) } : tier)));

    const save = () =>
        router.put(
            route('settings.meal'),
            { tiers, target_start: targetStart, target_end: targetEnd },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: showFirstError,
            },
        );

    return (
        <Section
            title="Uang makan"
            icon={UtensilsCrossed}
            description="Nominal per hari hadir mengikuti masa kerja (dari tanggal masuk penjahit). Di hari target, jam kerja yang kurang dipotong per jam: uang makan ÷ jam target × jam yang kurang. Tidak ada pembulatan."
            actions={<UpdatedAt value={updatedAt} />}
        >
            <div className="flex flex-col gap-3">
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-left text-xs text-muted-foreground uppercase">
                            <tr>
                                <th className="px-3 py-2">Masa kerja mulai (tahun)</th>
                                <th className="px-3 py-2">Uang makan / hari</th>
                                <th className="px-3 py-2">Contoh hari target 12 jam, hadir 10 jam</th>
                                <th className="px-3 py-2">
                                    <span className="sr-only">Hapus</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {tiers.map((tier, index) => (
                                <tr key={index}>
                                    <td className="px-3 py-2">
                                        <Input
                                            type="number"
                                            min={0}
                                            step={0.5}
                                            value={tier.min_years}
                                            onChange={(e) => updateTier(index, 'min_years', e.target.value)}
                                            className="h-9 w-24"
                                            disabled={index === 0}
                                            aria-label={`Masa kerja mulai tingkat ${index + 1}`}
                                        />
                                        <span className="mt-1 block text-xs text-muted-foreground">{tierLabel(tiers, index)}</span>
                                    </td>
                                    <td className="px-3 py-2">
                                        <Input
                                            type="number"
                                            min={0}
                                            step={1000}
                                            value={tier.amount}
                                            onChange={(e) => updateTier(index, 'amount', e.target.value)}
                                            className="h-9 w-32 tabular"
                                            aria-label={`Uang makan tingkat ${index + 1}`}
                                        />
                                    </td>
                                    <td className="px-3 py-2 text-xs whitespace-nowrap text-muted-foreground tabular">
                                        {formatIdr(tier.amount)} − ({formatIdr(tier.amount)} ÷ 12 × 2) ={' '}
                                        {formatIdr(tier.amount - Math.round((tier.amount * 2) / 12))}
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {index > 0 && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => setTiers(tiers.filter((_, i) => i !== index))}
                                                aria-label={`Hapus tingkat ${index + 1}`}
                                            >
                                                <Trash2 className="size-4" />
                                            </Button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <div className="flex flex-wrap items-end gap-3">
                    <Button
                        type="button"
                        variant="outline"
                        size="sm"
                        onClick={() =>
                            setTiers([
                                ...tiers,
                                {
                                    min_years: (tiers[tiers.length - 1]?.min_years ?? 0) + 1,
                                    amount: tiers[tiers.length - 1]?.amount ?? 0,
                                    target_deduction: 0,
                                },
                            ])
                        }
                    >
                        <Plus className="size-4" />
                        Tambah tingkat
                    </Button>
                    <div className="flex flex-col gap-1">
                        <Label htmlFor={`${fieldId}-target-start`} className="text-xs font-medium text-muted-foreground">
                            Jam hari target bawaan
                        </Label>
                        <div className="flex items-center gap-1">
                            <Input
                                id={`${fieldId}-target-start`}
                                type="time"
                                value={targetStart}
                                onChange={(e) => setTargetStart(e.target.value)}
                                className="h-9 w-28 px-2"
                            />
                            <span className="text-muted-foreground">–</span>
                            <Input
                                type="time"
                                value={targetEnd}
                                onChange={(e) => setTargetEnd(e.target.value)}
                                className="h-9 w-28 px-2"
                                aria-label="Jam selesai hari target bawaan"
                            />
                        </div>
                    </div>
                    <ConfirmAction
                        title="Simpan aturan uang makan?"
                        description="Uang makan semua absensi yang belum dibayar akan dihitung ulang dengan aturan baru."
                        confirmLabel="Simpan aturan"
                        onConfirm={save}
                    >
                        <Button type="button" size="sm" className="h-9 sm:ml-auto" disabled={busy}>
                            <Save className="size-4" />
                            {busy ? 'Menyimpan…' : 'Simpan uang makan'}
                        </Button>
                    </ConfirmAction>
                </div>
            </div>
        </Section>
    );
}

/** Pilihan jam kerja di absensi + standar nilai harian (gaji harian setara) yang dipakai patokan tarif sample. */
function WorkHoursSection({ settings, updatedAt }: { settings: WorkHours; updatedAt?: string | null }) {
    const [options, setOptions] = useState<WorkHourOption[]>(settings.options);
    const [defaultHours, setDefaultHours] = useState(settings.default_hours);
    const [busy, setBusy] = useState(false);

    const update = (index: number, key: keyof WorkHourOption, value: string) => {
        const next = numberOrZero(value);
        // Jam bawaan ikut pindah kalau baris bawaannya yang diubah jamnya.
        if (key === 'hours' && options[index].hours === defaultHours) setDefaultHours(next);
        setOptions(options.map((option, i) => (i === index ? { ...option, [key]: next } : option)));
    };

    const remove = (index: number) => {
        const removed = options[index];
        const next = options.filter((_, i) => i !== index);
        setOptions(next);
        if (removed.hours === defaultHours && next[0]) setDefaultHours(next[0].hours);
    };

    const add = () => {
        const last = options[options.length - 1];
        setOptions([...options, { hours: (last?.hours ?? 8) + 1, daily_rate: last?.daily_rate ?? 0 }]);
    };

    const save = () =>
        router.put(
            route('settings.work-hours'),
            { options, default_hours: defaultHours },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: showFirstError,
            },
        );

    return (
        <Section
            title="Jam kerja & standar harian"
            icon={Clock}
            description="Pilihan jam kerja di absensi dan sample. Standar harian = nilai kerja sehari untuk jam itu; patokan tarif sample menghitung nilai per jam dari sini."
            actions={<UpdatedAt value={updatedAt} />}
        >
            <div className="flex flex-col gap-3">
                <div className="overflow-x-auto rounded-lg border">
                    <table className="w-full text-sm">
                        <thead className="bg-muted/50 text-left text-xs text-muted-foreground uppercase">
                            <tr>
                                <th className="px-3 py-2">Jam kerja</th>
                                <th className="px-3 py-2">Standar harian</th>
                                <th className="px-3 py-2">Per jam</th>
                                <th className="px-3 py-2">Bawaan</th>
                                <th className="px-3 py-2">
                                    <span className="sr-only">Hapus</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody className="divide-y">
                            {options.map((option, index) => (
                                <tr key={index}>
                                    <td className="px-3 py-2">
                                        <div className="flex items-center gap-1">
                                            <Input
                                                type="number"
                                                min={1}
                                                max={24}
                                                value={option.hours}
                                                onChange={(e) => update(index, 'hours', e.target.value)}
                                                className="h-9 w-20 tabular"
                                                aria-label={`Jam kerja pilihan ${index + 1}`}
                                            />
                                            <span className="text-muted-foreground">jam</span>
                                        </div>
                                    </td>
                                    <td className="px-3 py-2">
                                        <Input
                                            type="number"
                                            min={0}
                                            step={100}
                                            value={option.daily_rate}
                                            onChange={(e) => update(index, 'daily_rate', e.target.value)}
                                            className="h-9 w-36 tabular"
                                            aria-label={`Standar harian ${option.hours} jam`}
                                        />
                                    </td>
                                    <td className="px-3 py-2 whitespace-nowrap tabular text-muted-foreground">
                                        {option.hours > 0 ? formatIdr(Math.round(option.daily_rate / option.hours)) : '—'}
                                    </td>
                                    <td className="px-3 py-2">
                                        <input
                                            type="radio"
                                            name="default-hours"
                                            className="size-4 accent-primary"
                                            checked={defaultHours === option.hours}
                                            onChange={() => setDefaultHours(option.hours)}
                                            aria-label={`Jadikan ${option.hours} jam bawaan`}
                                        />
                                    </td>
                                    <td className="px-3 py-2 text-right">
                                        {options.length > 1 && (
                                            <Button
                                                type="button"
                                                variant="ghost"
                                                size="sm"
                                                onClick={() => remove(index)}
                                                aria-label={`Hapus ${option.hours} jam`}
                                            >
                                                <Trash2 className="size-4" />
                                            </Button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <div className="flex flex-wrap items-center gap-3">
                    <Button type="button" variant="outline" size="sm" onClick={add} disabled={options.length >= 12 || options.some((o) => o.hours >= 24)}>
                        <Plus className="size-4" />
                        Tambah jam kerja
                    </Button>
                    <p className="text-xs text-muted-foreground">
                        Absensi lama tidak berubah. Saran tarif lama baru ikut berubah setelah "Hitung ulang saran tarif".
                    </p>
                    <Button type="button" size="sm" className="h-9 sm:ml-auto" onClick={save} disabled={busy}>
                        <Save className="size-4" />
                        {busy ? 'Menyimpan…' : 'Simpan jam kerja'}
                    </Button>
                </div>
            </div>
        </Section>
    );
}

/** Lama satu periode gajian (internal) dan pencairan makloon: usulan rentang "dari – sampai" saat membuat pencairan. */
function PayoutPeriodSection({ days, makloonDays, updatedAt }: { days: number; makloonDays: number; updatedAt?: string | null }) {
    const fieldId = useId();
    const [value, setValue] = useState(days);
    const [makloonValue, setMakloonValue] = useState(makloonDays);
    const [busy, setBusy] = useState(false);

    const save = () =>
        router.put(
            route('settings.payout-period'),
            { days: value, makloon_days: makloonValue },
            { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false), onError: showFirstError },
        );

    const hint = (n: number) => (n === 14 ? '(2 minggu)' : n === 7 ? '(1 minggu)' : '');

    return (
        <Section
            title="Periode gajian"
            icon={CalendarRange}
            description="Saat membuat pencairan, tanggal mulai otomatis sehari setelah pencairan terakhir, dan tanggal sampai = mulai + lama periode. Tanggalnya tetap bisa diubah."
            actions={<UpdatedAt value={updatedAt} />}
        >
            <div className="flex flex-wrap items-end gap-x-6 gap-y-3">
                <div className="flex flex-col gap-1">
                    <Label htmlFor={`${fieldId}-days`}>Gaji penjahit internal</Label>
                    <div className="flex items-center gap-2">
                        <Input
                            id={`${fieldId}-days`}
                            type="number"
                            min={1}
                            max={62}
                            value={value}
                            onChange={(e) => setValue(numberOrZero(e.target.value))}
                            className="h-9 w-24 tabular"
                        />
                        <span className="text-sm text-muted-foreground">hari {hint(value)}</span>
                    </div>
                </div>
                <div className="flex flex-col gap-1">
                    <Label htmlFor={`${fieldId}-makloon-days`}>Pencairan makloon</Label>
                    <div className="flex items-center gap-2">
                        <Input
                            id={`${fieldId}-makloon-days`}
                            type="number"
                            min={1}
                            max={62}
                            value={makloonValue}
                            onChange={(e) => setMakloonValue(numberOrZero(e.target.value))}
                            className="h-9 w-24 tabular"
                        />
                        <span className="text-sm text-muted-foreground">hari {hint(makloonValue)}</span>
                    </div>
                </div>
                <Button type="button" size="sm" className="h-9 sm:ml-auto" onClick={save} disabled={busy || value < 1 || makloonValue < 1}>
                    <Save className="size-4" />
                    {busy ? 'Menyimpan…' : 'Simpan periode'}
                </Button>
            </div>
        </Section>
    );
}

/** Cara menghitung saran tarif jahit dari sample. Tarif resmi artikel tetap dipilih manual. */
function BenchmarkSection({
    rules,
    methods,
    roundingOptions,
    updatedAt,
}: {
    rules: BenchmarkRules;
    methods: Option[];
    roundingOptions: number[];
    updatedAt?: string | null;
}) {
    const fieldId = useId();
    const [form, setForm] = useState<BenchmarkRules>(rules);
    const [busy, setBusy] = useState(false);
    const set = <K extends keyof BenchmarkRules>(key: K, value: BenchmarkRules[K]) => setForm({ ...form, [key]: value });
    const hooks = {
        preserveScroll: true,
        onStart: () => setBusy(true),
        onFinish: () => setBusy(false),
        onError: showFirstError,
    };

    const save = () => router.put(route('settings.benchmark'), { ...form }, hooks);
    const recalculate = () => router.post(route('settings.benchmark.recalculate'), {}, hooks);

    const example = 10_000;
    const adjusted = example * (1 + form.adjustment_percent / 100);
    const rounded = form.rounding > 0 ? Math.round(adjusted / form.rounding) * form.rounding : Math.round(adjusted);

    return (
        <Section
            title="Patokan tarif sample"
            icon={Calculator}
            description="Saran tarif jahit dihitung dari waktu jahit sample × nilai per jam. Di sini diatur berapa sample minimal, cara merata-rata, penyesuaian, dan pembulatannya."
            actions={<UpdatedAt value={updatedAt} />}
        >
            <div className="flex flex-col gap-4">
                <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                    <div className="flex flex-col gap-1">
                        <Label htmlFor={`${fieldId}-method`}>Cara hitung</Label>
                        <NativeSelect id={`${fieldId}-method`} size="sm" value={form.method} onChange={(e) => set('method', e.target.value)}>
                            {methods.map((method) => (
                                <NativeSelectOption key={method.value} value={method.value}>
                                    {method.label}
                                </NativeSelectOption>
                            ))}
                        </NativeSelect>
                    </div>
                    <div className="flex flex-col gap-1">
                        <Label htmlFor={`${fieldId}-min`}>Minimal sample</Label>
                        <Input
                            id={`${fieldId}-min`}
                            type="number"
                            min={1}
                            max={20}
                            value={form.min_samples}
                            onChange={(e) => set('min_samples', numberOrZero(e.target.value))}
                            className="h-9"
                        />
                        <span className="text-xs text-muted-foreground">Saran tarif baru muncul setelah sebanyak ini sample (warna) dicatat.</span>
                    </div>
                    <div className="flex flex-col gap-1">
                        <Label htmlFor={`${fieldId}-rounding`}>Pembulatan</Label>
                        <NativeSelect
                            id={`${fieldId}-rounding`}
                            size="sm"
                            value={String(form.rounding)}
                            onChange={(e) => set('rounding', Number(e.target.value))}
                        >
                            {roundingOptions.map((value) => (
                                <NativeSelectOption key={value} value={String(value)}>
                                    {roundingLabel(value)}
                                </NativeSelectOption>
                            ))}
                        </NativeSelect>
                    </div>
                    <div className="flex flex-col gap-1">
                        <Label htmlFor={`${fieldId}-adjust`}>Penyesuaian (%)</Label>
                        <Input
                            id={`${fieldId}-adjust`}
                            type="number"
                            min={-50}
                            max={100}
                            step={0.5}
                            value={form.adjustment_percent}
                            onChange={(e) => set('adjustment_percent', numberOrZero(e.target.value))}
                            className="h-9"
                        />
                        <span className="text-xs text-muted-foreground">Mis. 5 = saran dinaikkan 5%, -5 = diturunkan 5%.</span>
                    </div>
                    <div className="flex flex-col gap-1">
                        <Label htmlFor={`${fieldId}-hourly`}>Nilai per jam cadangan</Label>
                        <Input
                            id={`${fieldId}-hourly`}
                            type="number"
                            min={1}
                            step={100}
                            value={form.fallback_hourly_rate}
                            onChange={(e) => set('fallback_hourly_rate', numberOrZero(e.target.value))}
                            className="h-9 tabular"
                        />
                        <span className="text-xs text-muted-foreground">Dipakai kalau sample tidak punya jam kerja tercatat.</span>
                    </div>
                    <div className="flex flex-col justify-center gap-1 rounded-lg border border-dashed p-3 text-sm">
                        <span className="text-xs text-muted-foreground">Contoh: rata-rata sample {formatIdr(example)}</span>
                        <span className="font-semibold tabular">Saran tarif {formatIdr(rounded)}</span>
                    </div>
                </div>
                <div className="flex flex-wrap items-center gap-2">
                    <ConfirmAction
                        title="Hitung ulang saran tarif?"
                        description="Semua sample dihitung ulang dengan standar harian terbaru. Tarif resmi artikel tidak berubah."
                        confirmLabel="Hitung ulang"
                        onConfirm={recalculate}
                    >
                        <Button type="button" variant="outline" size="sm" disabled={busy}>
                            <RefreshCw className="size-4" />
                            Hitung ulang saran tarif
                        </Button>
                    </ConfirmAction>
                    <Button type="button" size="sm" className="h-9 sm:ml-auto" onClick={save} disabled={busy}>
                        <Save className="size-4" />
                        {busy ? 'Menyimpan…' : 'Simpan patokan'}
                    </Button>
                </div>
            </div>
        </Section>
    );
}

const PREVIEW_VALUES: Record<string, string> = {
    '{nama}': 'Bu Siti',
    '{kode}': 'PO-2026-0042',
    '{tanggal}': '26 Nov 2026',
    '{qty}': '120',
    '{total}': '1.250.000',
    '{link}': 'https://opsew.app/slip/abc123',
};

/** Template pesan WhatsApp yang dikirim bersama link slip gaji. */
function SlipMessageSection({ text, default: defaultText, placeholders, updatedAt }: SettingsProps['slipMessage'] & { updatedAt?: string | null }) {
    const fieldId = useId();
    const [value, setValue] = useState(text);
    const [busy, setBusy] = useState(false);
    const textareaRef = useRef<HTMLTextAreaElement>(null);

    const insert = (token: string) => {
        const element = textareaRef.current;
        const start = element?.selectionStart ?? value.length;
        const end = element?.selectionEnd ?? value.length;
        setValue(value.slice(0, start) + token + value.slice(end));
        requestAnimationFrame(() => {
            element?.focus();
            element?.setSelectionRange(start + token.length, start + token.length);
        });
    };

    const save = () =>
        router.put(
            route('settings.slip-message'),
            { text: value },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: showFirstError,
            },
        );

    const preview = Object.entries(PREVIEW_VALUES).reduce((message, [token, sample]) => message.split(token).join(sample), value);

    return (
        <Section
            title="Pesan WA slip gaji"
            icon={MessageSquareText}
            description="Teks yang dikirim ke penjahit bersama link slip. Tap kode di bawah untuk menyisipkan data otomatis."
            actions={<UpdatedAt value={updatedAt} />}
        >
            <div className="grid gap-4 lg:grid-cols-2">
                <div className="flex min-w-0 flex-col gap-2">
                    <Label htmlFor={`${fieldId}-text`}>Template</Label>
                    <Textarea
                        id={`${fieldId}-text`}
                        ref={textareaRef}
                        value={value}
                        onChange={(e) => setValue(e.target.value)}
                        rows={7}
                        className="font-mono text-sm"
                    />
                    <div className="flex flex-wrap gap-1.5">
                        {placeholders.map((placeholder) => (
                            <Button
                                key={placeholder.token}
                                type="button"
                                variant="outline"
                                size="sm"
                                className="h-7 px-2 text-xs"
                                onClick={() => insert(placeholder.token)}
                                title={placeholder.label}
                            >
                                {placeholder.token}
                                <span className="text-muted-foreground">{placeholder.label}</span>
                            </Button>
                        ))}
                    </div>
                    {!value.includes('{link}') && (
                        <Badge variant="destructive" className="w-fit">
                            Wajib ada {'{link}'}
                        </Badge>
                    )}
                </div>
                <div className="flex min-w-0 flex-col gap-2">
                    <span className="text-sm font-medium">Contoh pesan</span>
                    <div className="rounded-lg bg-emerald-50 p-3 text-sm whitespace-pre-wrap break-words text-emerald-950 dark:bg-emerald-950/40 dark:text-emerald-50">
                        {preview}
                    </div>
                </div>
            </div>
            <div className="mt-3 flex flex-wrap items-center gap-2">
                <Button type="button" variant="ghost" size="sm" onClick={() => setValue(defaultText)} disabled={value === defaultText}>
                    <RotateCcw className="size-4" />
                    Kembalikan bawaan
                </Button>
                <Button type="button" size="sm" className="h-9 sm:ml-auto" onClick={save} disabled={busy || !value.includes('{link}')}>
                    <Save className="size-4" />
                    {busy ? 'Menyimpan…' : 'Simpan template'}
                </Button>
            </div>
        </Section>
    );
}
