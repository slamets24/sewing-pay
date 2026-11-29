import { StickyBar } from '@/components/sewing/sticky-bar';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import type { AbilityGroup, AbilitySelection, RoleRecord } from '@/domain/master/role-form';
import type { Ability } from '@/lib/abilities';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { Lock, ShieldAlert } from 'lucide-react';
import { Fragment, useMemo, useState } from 'react';
import { toast } from 'sonner';

type Draft = Record<number, Ability[]>;

const sameAbilities = (a: readonly Ability[], b: readonly Ability[]) => a.length === b.length && a.every((value) => b.includes(value));

/**
 * Semua role × semua ability dalam satu tabel (seperti di aplikasi Packing).
 * Centang langsung di sel; perubahan dikumpulkan lalu disimpan sekali lewat tombol di bawah.
 */
export function RoleMatrix({ roles, groups, selection }: { roles: RoleRecord[]; groups: AbilityGroup[]; selection: AbilitySelection }) {
    const initial = useMemo<Draft>(() => Object.fromEntries(roles.map((role) => [role.id, role.abilities])), [roles]);
    const [draft, setDraft] = useState<Draft>(initial);
    const [busy, setBusy] = useState(false);

    const editable = roles.filter((role) => !role.is_locked);
    const changedRoles = editable.filter((role) => !sameAbilities(draft[role.id] ?? [], initial[role.id] ?? []));

    const toggle = (role: RoleRecord, ability: Ability, on: boolean) =>
        setDraft((current) => ({
            ...current,
            [role.id]: selection.toggle(current[role.id] ?? [], ability, on),
        }));

    const toggleGroup = (role: RoleRecord, group: AbilityGroup, on: boolean) =>
        setDraft((current) => ({
            ...current,
            [role.id]: selection.setGroup(current[role.id] ?? [], group, on),
        }));

    const save = () =>
        router.put(
            route('roles.matrix'),
            {
                roles: Object.fromEntries(changedRoles.map((role) => [role.id, draft[role.id] ?? []])),
            },
            {
                preserveScroll: true,
                onStart: () => setBusy(true),
                onFinish: () => setBusy(false),
                onError: (errors) => toast.error(Object.values(errors)[0] ?? 'Gagal menyimpan akses.'),
            },
        );

    const cellState = (role: RoleRecord, ability: Ability): boolean => (role.is_owner ? true : (draft[role.id] ?? []).includes(ability));

    return (
        <>
            <div className="overflow-auto rounded-lg border [max-height:calc(100dvh-14rem)]">
                <table className="w-full border-separate border-spacing-0 text-sm">
                    <thead>
                        <tr>
                            <th className="sticky top-0 left-0 z-30 min-w-56 border-b bg-muted px-3 py-2 text-left text-xs font-semibold text-muted-foreground uppercase">
                                Ability
                            </th>
                            {roles.map((role) => (
                                <th
                                    key={role.id}
                                    scope="col"
                                    className="sticky top-0 z-20 min-w-24 border-b border-l bg-muted px-2 py-2 text-center text-xs font-semibold"
                                >
                                    <span className="flex items-center justify-center gap-1">
                                        {role.is_locked && <Lock className="size-3 text-muted-foreground" aria-label="Akses tetap" />}
                                        {role.name}
                                    </span>
                                    <span className="block font-normal text-muted-foreground">
                                        {role.is_owner ? 'semua' : `${(draft[role.id] ?? []).length} akses`}
                                    </span>
                                </th>
                            ))}
                        </tr>
                    </thead>
                    <tbody>
                        {groups.map((group) => (
                            <Fragment key={group.label}>
                                <tr>
                                    <th
                                        scope="rowgroup"
                                        className="sticky left-0 z-10 border-b bg-card px-3 pt-4 pb-1.5 text-left text-xs font-bold tracking-wide text-primary uppercase"
                                    >
                                        {group.label}
                                    </th>
                                    {roles.map((role) => {
                                        const state = role.is_owner ? true : selection.groupState(draft[role.id] ?? [], group);
                                        return (
                                            <td key={role.id} className="border-b border-l bg-card px-2 pt-4 pb-1.5 text-center">
                                                <Checkbox
                                                    checked={state}
                                                    disabled={role.is_locked || busy}
                                                    onCheckedChange={(checked) => toggleGroup(role, group, checked === true)}
                                                    aria-label={`Semua ${group.label} untuk ${role.name}`}
                                                />
                                            </td>
                                        );
                                    })}
                                </tr>
                                {group.abilities.map((ability) => (
                                    <tr key={ability.value} className="hover:bg-muted/40">
                                        <th scope="row" className="sticky left-0 z-10 border-b bg-card px-3 py-2 text-left font-normal">
                                            <span className="flex items-center gap-1.5">
                                                {ability.sensitive && (
                                                    <ShieldAlert className="size-3.5 shrink-0 text-stage-revision" aria-label="Akses sensitif" />
                                                )}
                                                {ability.owner_only && (
                                                    <Lock className="size-3.5 shrink-0 text-muted-foreground" aria-label="Khusus Owner" />
                                                )}
                                                <span className="font-medium">{ability.label}</span>
                                            </span>
                                            <span className="block text-xs text-muted-foreground">{ability.description}</span>
                                        </th>
                                        {roles.map((role) => {
                                            const checked = cellState(role, ability.value);
                                            const changed = !role.is_owner && checked !== (initial[role.id] ?? []).includes(ability.value);
                                            return (
                                                <td
                                                    key={role.id}
                                                    className={cn(
                                                        'border-b border-l px-2 py-2 text-center',
                                                        changed && 'bg-amber-100/70 dark:bg-amber-900/30',
                                                    )}
                                                >
                                                    <Checkbox
                                                        checked={checked}
                                                        disabled={role.is_locked || ability.owner_only || busy}
                                                        onCheckedChange={(on) => toggle(role, ability.value, on === true)}
                                                        aria-label={`${ability.label} untuk ${role.name}`}
                                                    />
                                                </td>
                                            );
                                        })}
                                    </tr>
                                ))}
                            </Fragment>
                        ))}
                    </tbody>
                </table>
            </div>
            <p className="mt-2 text-xs text-muted-foreground">
                Kolom bergembok = akses tetap (Owner dan role tanpa login). Mencentang tombol aksi ikut mencentang halamannya; sel kuning = belum
                disimpan.
            </p>

            {changedRoles.length > 0 && (
                <StickyBar title={`${changedRoles.length} role berubah`} subtitle={changedRoles.map((role) => role.name).join(', ')}>
                    <Button type="button" variant="outline" onClick={() => setDraft(initial)} disabled={busy}>
                        Batal
                    </Button>
                    <Button type="button" onClick={save} disabled={busy}>
                        {busy ? 'Menyimpan…' : 'Simpan akses'}
                    </Button>
                </StickyBar>
            )}
        </>
    );
}
