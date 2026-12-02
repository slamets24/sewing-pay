import { FormField } from '@/components/form-field';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { formatDate, todayIso } from '@/lib/format';
import type { PayoutSummary } from '@/types/sewing';
import { Link, useForm } from '@inertiajs/react';
import { ArrowRight, CalendarCheck, TriangleAlert } from 'lucide-react';
import type { FormEvent } from 'react';

/** Usulan rentang gajian berikutnya dari server: mulai sehari setelah pencairan terakhir, panjang sesuai Pengaturan. */
export type NextPayoutPeriod = { start: string; end: string; days: number };

const daysBetween = (from: string, to: string) => Math.round((Date.parse(`${to}T00:00:00`) - Date.parse(`${from}T00:00:00`)) / 86_400_000) + 1;

/** Picks the date range (dari – sampai) for a new pay run. Locked while another draft is still open. */
export function CreatePayoutForm({
    hasDraft,
    draft,
    nextPeriod,
    oldestUnpaidDate,
    storeRoute = 'payouts.store',
    showRoute = 'payouts.show',
    notesPlaceholder = 'Misal: gajian minggu pertama Oktober',
}: {
    hasDraft: boolean;
    draft: PayoutSummary | null;
    nextPeriod: NextPayoutPeriod;
    oldestUnpaidDate: string | null;
    /** Dipakai juga untuk pencairan makloon (route berbeda, bentuk data sama). */
    storeRoute?: string;
    showRoute?: string;
    notesPlaceholder?: string;
}) {
    const form = useForm({ period_start: nextPeriod.start, cutoff_date: nextPeriod.end, notes: '' });
    const locked = hasDraft;
    const length = form.data.period_start && form.data.cutoff_date ? daysBetween(form.data.period_start, form.data.cutoff_date) : null;
    // Ada pekerjaan belum dibayar sebelum tanggal mulai: tidak ikut pencairan ini.
    const leftBehind = oldestUnpaidDate !== null && form.data.period_start !== '' && oldestUnpaidDate < form.data.period_start;
    const notYetOver = form.data.cutoff_date > todayIso();

    const submit = (event: FormEvent) => {
        event.preventDefault();
        if (locked) return;

        form.post(route(storeRoute), { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            {locked && (
                <Alert className="border-primary/70 bg-primary/15 text-base">
                    <TriangleAlert />
                    <AlertTitle className="line-clamp-none text-base font-bold">Masih ada draft. Selesaikan atau hapus dulu.</AlertTitle>
                    {draft && (
                        <AlertDescription className="text-base text-foreground">
                            <p>
                                Draft <span className="font-semibold">{draft.code}</span> ({draft.period_label ?? `s.d. ${formatDate(draft.cutoff_date)}`}) belum selesai dibayar.
                            </p>
                            <Button asChild variant="outline" className="mt-2">
                                <Link href={route(showRoute, draft.id)}>
                                    <ArrowRight />
                                    Buka draft {draft.code}
                                </Link>
                            </Button>
                        </AlertDescription>
                    )}
                </Alert>
            )}

            <fieldset disabled={locked || form.processing} className="grid gap-4 disabled:opacity-60 sm:grid-cols-2 lg:grid-cols-[12rem_12rem_minmax(0,1fr)]">
                <FormField label="Dari tanggal" htmlFor="period_start" error={form.errors.period_start}>
                    <Input
                        id="period_start"
                        type="date"
                        required
                        max={form.data.cutoff_date || undefined}
                        value={form.data.period_start}
                        onChange={(event) => form.setData('period_start', event.target.value)}
                        aria-invalid={Boolean(form.errors.period_start)}
                    />
                </FormField>
                <FormField label="Sampai tanggal" htmlFor="cutoff_date" error={form.errors.cutoff_date}>
                    <Input
                        id="cutoff_date"
                        type="date"
                        required
                        min={form.data.period_start || undefined}
                        value={form.data.cutoff_date}
                        onChange={(event) => form.setData('cutoff_date', event.target.value)}
                        aria-invalid={Boolean(form.errors.cutoff_date)}
                    />
                </FormField>
                <FormField label="Catatan" htmlFor="payout_notes" error={form.errors.notes} className="sm:col-span-2 lg:col-span-1">
                    <Input
                        id="payout_notes"
                        value={form.data.notes}
                        maxLength={500}
                        placeholder={notesPlaceholder}
                        onChange={(event) => form.setData('notes', event.target.value)}
                    />
                </FormField>
            </fieldset>

            {!locked && (
                <div className="flex flex-col gap-1 text-sm text-muted-foreground">
                    <p>
                        Periode {formatDate(form.data.period_start)} – {formatDate(form.data.cutoff_date)}
                        {length !== null && length > 0 && <> · {length} hari</>}
                        {length !== null && length !== nextPeriod.days && length > 0 && <> (biasanya {nextPeriod.days} hari)</>}
                    </p>
                    {notYetOver && <p className="text-stage-revision">Tanggal sampai belum lewat. Setoran setelah hari ini baru masuk kalau draft dihitung ulang.</p>}
                    {leftBehind && (
                        <p className="font-semibold text-stage-revision">
                            Ada pekerjaan belum dibayar sejak {formatDate(oldestUnpaidDate)}, sebelum tanggal mulai. Pekerjaan itu tidak ikut pencairan ini.
                        </p>
                    )}
                </div>
            )}

            <div>
                <Button type="submit" size="lg" disabled={locked || form.processing}>
                    <CalendarCheck />
                    {form.processing ? 'Membuat…' : 'Buat pencairan'}
                </Button>
            </div>
        </form>
    );
}
