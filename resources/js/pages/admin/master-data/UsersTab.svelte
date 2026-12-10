<script lang="ts">
    import { SvelteMap } from 'svelte/reactivity';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import CalendarDays from '@lucide/svelte/icons/calendar-days';
    import KeyRound from '@lucide/svelte/icons/key-round';
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Unlock from '@lucide/svelte/icons/unlock';
    import Upload from '@lucide/svelte/icons/upload';
    import EmployeeEditModal from '@/components/admin/EmployeeEditModal.svelte';
    import EmployeeWizardModal from '@/components/admin/EmployeeWizardModal.svelte';
    import FileDropzone from '@/components/ui/FileDropzone.svelte';
    import {
        contractAlertMeta,
        employmentStatusLabel,
        formatIdDate,
    } from '@/components/admin/employeeProfileHelpers';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import {
        activeBadge,
        BADGE_BASE,
        type DivisionItem,
        type EligibleGantiHariOrigin,
        type LocationItem,
        type PatternItem,
        type SendJsonFn,
        type ShiftItem,
        type UpcomingGantiHariItem,
        type UserItem,
    } from './shared';

    let {
        users,
        activeOffices,
        activeShifts,
        activePatterns,
        divisions = [],
        options = {},
        currentYear,
        currentUserId,
        currentUserNik,
        eligibleGantiHariOrigins,
        upcomingGantiHari,
        busy,
        sendJson,
        search = $bindable(''),
    }: {
        users: UserItem[];
        activeOffices: LocationItem[];
        activeShifts: ShiftItem[];
        activePatterns: PatternItem[];
        divisions?: DivisionItem[];
        options?: { banks?: string[] };
        currentYear: number;
        currentUserId: number;
        currentUserNik: string;
        eligibleGantiHariOrigins: EligibleGantiHariOrigin[];
        upcomingGantiHari: UpcomingGantiHariItem[];
        busy: boolean;
        sendJson: SendJsonFn;
        search?: string;
    } = $props();

    let userRoleFilter = $state('');
    let userDivisionFilter = $state('');

    const filteredUsers = $derived(
        users.filter((u) => {
            if (userRoleFilter && u.role !== userRoleFilter) return false;
            if (userDivisionFilter && String(u.division_id ?? '') !== userDivisionFilter) {
                return false;
            }
            if (search.trim()) {
                const q = search.trim().toLowerCase();
                if (
                    !u.nik.toLowerCase().includes(q) &&
                    !u.name.toLowerCase().includes(q) &&
                    !u.email.toLowerCase().includes(q)
                ) {
                    return false;
                }
            }
            return true;
        }),
    );

    function roleLabel(role: UserItem['role']): string {
        return role === 'HR_ADMIN' ? 'HR Admin' : 'Karyawan';
    }

    function availableLeave(u: UserItem): string {
        const b = u.leave_balances?.[0];
        if (!b) return '-';
        const avail =
            Number(b.base_quota) -
            Number(b.prorated_deduction) -
            Number(b.collective_leave_deduction) -
            Number(b.used_days) -
            Number(b.pending_days) +
            Number(b.adjustment_days);
        return `${avail}`;
    }

    // User Create Wizard & Edit Modal State
    let modalError = $state<string | null>(null);
    let createWizardOpen = $state(false);
    let editUserId = $state<number | null>(null);

    function openCreateUser() {
        createWizardOpen = true;
    }

    function openEditUser(u: UserItem) {
        editUserId = u.id;
    }

    // Secondary Action Modals State
    let resetTarget = $state<UserItem | null>(null);
    let resetPasswordVal = $state('');

    let balanceTarget = $state<UserItem | null>(null);
    let balYear = $state(0);
    let balAdj = $state(0);
    let balReason = $state('');

    let overrideTarget = $state<UserItem | null>(null);
    let ovDate = $state('');
    let ovDayOff = $state(false);
    let ovShiftId = $state<number | ''>('');
    let ovReplacementDate = $state('');
    let ovNotes = $state('');
    const overrideEligibleOrigins = $derived(
        overrideTarget
            ? eligibleGantiHariOrigins.filter((o) => o.user_id === overrideTarget?.id)
            : [],
    );
    const overrideUpcomingGantiHari = $derived(
        overrideTarget
            ? upcomingGantiHari.filter((g) => g.user_id === overrideTarget?.id)
            : [],
    );

    let csvBalanceOpen = $state(false);
    let csvBalanceYear = $state(0);
    let csvBalanceText = $state('nik,year,adjustment_days,notes\nOFF001,2026,2,Saldo awal\nSLS001,2026,-1.5,Koreksi');
    const balancePreview = $derived.by(() => {
        const b = balanceTarget?.leave_balances?.[0];
        if (!b) return null;
        const adj = Number(balAdj);

        return (
            Number(b.base_quota) -
            Number(b.prorated_deduction) -
            Number(b.collective_leave_deduction) -
            Number(b.used_days) -
            Number(b.pending_days) +
            (Number.isFinite(adj) ? adj : 0)
        );
    });
    const csvBalanceRows = $derived.by(() => {
        const lines = csvBalanceText
            .replace(/^\uFEFF/, '')
            .split(/\r?\n/)
            .map((l) => l.trim().replace(/"/g, ''))
            .filter(Boolean);

        const rows = lines
            .filter((line, idx) => {
                if (idx !== 0) return true;
                const firstCell = line.split(/[,;]/)[0]?.trim().toLowerCase() ?? '';
                return firstCell !== 'nik';
            })
            .map((line) => {
                const parts = line.split(/[,;]/).map((s) => s.trim());
                const nikRaw = parts[0] ?? '';
                const hasYearCol = parts.length >= 3;
                const yearRaw = hasYearCol ? (parts[1] ?? '') : String(csvBalanceYear);
                const adjRaw = hasYearCol ? (parts[2] ?? '') : (parts[1] ?? '');
                const notesRaw = hasYearCol ? parts.slice(3).join(',').trim() : '';

                const nikUpper = nikRaw.toUpperCase();
                const formulaUnsafe =
                    /^[=+\-@\t\r]/.test(nikRaw) ||
                    /^[=+@\t\r]/.test(adjRaw) ||
                    (adjRaw.startsWith('-') && Number.isNaN(Number(adjRaw))) ||
                    /^[=+\-@\t\r]/.test(notesRaw);
                const yearNum = yearRaw === '' ? Number(csvBalanceYear) : Number(yearRaw);
                const invalidYear = !Number.isInteger(yearNum) || yearNum < 2000 || yearNum > 2100;
                const adjNum = Number(adjRaw);
                const invalidAdj =
                    adjRaw === '' || Number.isNaN(adjNum) || adjNum < -30 || adjNum > 30;
                const invalidStep = !invalidAdj && !Number.isInteger(adjNum * 2);
                const matchedUser = users.find((u) => u.nik.toUpperCase() === nikUpper);
                const isSelf = nikUpper !== '' && nikUpper === currentUserNik;
                const notFound = !formulaUnsafe && !matchedUser;
                const joinDateStr = matchedUser?.join_date?.slice(0, 10) ?? '';
                const oneYearDate = joinDateStr
                    ? `${Number(joinDateStr.slice(0, 4)) + 1}${joinDateStr.slice(4)}`
                    : '';
                const todayStr = new Date().toISOString().slice(0, 10);
                const refDate = yearNum === currentYear ? todayStr : `${yearNum}-12-31`;
                const ineligibleTenure =
                    !invalidAdj && adjNum > 0 && oneYearDate !== '' && oneYearDate > refDate;

                return {
                    nik: nikRaw,
                    year: Number.isInteger(yearNum) ? yearNum : Number(csvBalanceYear),
                    userName: matchedUser?.name ?? '-',
                    adjustment_days: Number.isNaN(adjNum) ? 0 : adjNum,
                    notes: notesRaw,
                    unsafe: formulaUnsafe,
                    invalidYear,
                    invalidAdj,
                    invalidStep,
                    ineligibleTenure,
                    notFound,
                    isSelf,
                    duplicateNik: false,
                    hasError:
                        formulaUnsafe ||
                        invalidYear ||
                        invalidAdj ||
                        invalidStep ||
                        ineligibleTenure ||
                        notFound,
                };
            });

        const nikCounts = new SvelteMap<string, number>();
        for (const row of rows) {
            const key = row.nik.trim().toUpperCase();
            if (key !== '') nikCounts.set(key, (nikCounts.get(key) ?? 0) + 1);
        }

        return rows.map((row) => {
            const duplicateNik = (nikCounts.get(row.nik.trim().toUpperCase()) ?? 0) > 1;
            return { ...row, duplicateNik, hasError: row.hasError || duplicateNik };
        });
    });
</script>

<section class="rounded-2xl border border-border bg-card">
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-border p-3">
        <div class="flex flex-wrap items-center gap-2">
            <Input
                bind:value={search}
                placeholder="Cari NIK, nama, email..."
                class="h-8 w-52 border-input text-xs"
            />
            <select
                bind:value={userRoleFilter}
                class="h-8 rounded-md border border-input bg-background px-2 text-xs text-foreground"
            >
                <option value="">Semua Peran</option>
                <option value="EMPLOYEE">Karyawan</option>
                <option value="HR_ADMIN">HR Admin</option>
            </select>
            <select
                bind:value={userDivisionFilter}
                class="h-8 rounded-md border border-input bg-background px-2 text-xs text-foreground"
            >
                <option value="">Semua Divisi</option>
                {#each divisions as div (div.id)}
                    <option value={String(div.id)}>{div.name}</option>
                {/each}
            </select>
        </div>
        <div class="flex flex-wrap gap-2">
            <Button
                size="sm"
                variant="outline"
                class="h-8 cursor-pointer text-xs"
                onclick={() => {
                    csvBalanceYear = currentYear;
                    modalError = null;
                    csvBalanceOpen = true;
                }}
            >
                <Upload class="mr-1 size-3.5" /> Impor CSV Saldo Cuti
            </Button>
            <Button
                size="sm"
                class="h-8 cursor-pointer bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17]"
                onclick={openCreateUser}
            >
                <Plus class="mr-1 size-3.5" /> Tambah Karyawan
            </Button>
        </div>
    </div>

    <div class="overflow-x-auto">
        <table class="w-full text-left text-[13px]">
            <thead class="h-10 bg-background text-xs font-medium text-muted-foreground">
                <tr>
                    <th class="px-2.5">NIK / Nama</th>
                    <th class="px-2.5">KTP &amp; Rekening</th>
                    <th class="px-2.5">Role</th>
                    <th class="px-2.5">Divisi</th>
                    <th class="px-2.5">Kantor</th>
                    <th class="px-2.5">Pola Shift</th>
                    <th class="px-2.5">Tgl Masuk</th>
                    <th class="px-2.5">Sisa Cuti</th>
                    <th class="px-2.5">Status</th>
                    <th class="px-2.5">Aksi</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-border">
                {#each filteredUsers as u (u.id)}
                    {@const isSelf = u.id === currentUserId}
                    {@const alertMeta = contractAlertMeta(u.contract_alert)}
                    <tr class="hover:bg-muted/40">
                        <td class="px-2.5 py-2">
                            <div class="flex items-center gap-2">
                                {#if u.reference_photo_signed_url}
                                    <img
                                        src={u.reference_photo_signed_url}
                                        alt={u.name}
                                        class="size-7 rounded-full border border-border object-cover"
                                    />
                                {/if}
                                <div>
                                    <p class="font-medium text-foreground">
                                        <span class="tabular-nums text-muted-foreground">{u.nik}</span> — {u.name}
                                        {#if isSelf}
                                            <span class={`${BADGE_BASE} ml-1.5 border-primary/25 bg-muted text-primary`}>
                                                Akun Anda
                                            </span>
                                        {/if}
                                    </p>
                                    <p class="text-[11px] text-muted-foreground">{u.email}</p>
                                </div>
                            </div>
                        </td>
                        <td class="px-2.5 py-2 text-xs">
                            <p class="font-mono text-[11px] tabular-nums text-muted-foreground">
                                KTP: {u.nik_ktp_masked ?? '-'}
                            </p>
                            <p class="font-mono text-[11px] tabular-nums text-muted-foreground">
                                {u.bank_name ? `${u.bank_name}: ` : ''}{u.bank_account_number_masked ?? '-'}
                            </p>
                        </td>
                        <td class="px-2.5 py-2 text-xs">{roleLabel(u.role)}</td>
                        <td class="px-2.5 py-2 text-xs">{u.division_name ?? u.organization ?? '-'}</td>
                        <td class="px-2.5 py-2 text-xs">{u.office_location?.name ?? '-'}</td>
                        <td class="px-2.5 py-2 text-xs">{u.default_shift_pattern?.name ?? 'Fleksibel'}</td>
                        <td class="px-2.5 py-2 font-mono text-xs tabular-nums">{u.join_date.slice(0, 10)}</td>
                        <td class="px-2.5 py-2 font-mono text-xs tabular-nums">{availableLeave(u)} hr</td>
                        <td class="px-2.5 py-2">
                            <div class="flex flex-wrap items-center gap-1">
                                <span class={activeBadge(u.is_active)}>
                                    {u.is_active ? 'Aktif' : 'Nonaktif'}
                                </span>
                                {#if u.employment_status}
                                    <span class={`${BADGE_BASE} border-border bg-muted text-foreground`}>
                                        {employmentStatusLabel(u.employment_status)}
                                    </span>
                                {/if}
                                {#if alertMeta}
                                    <span class={`${BADGE_BASE} ${alertMeta.className}`}>
                                        <AlertTriangle class="size-3" />
                                        {alertMeta.label}
                                    </span>
                                {/if}
                            </div>
                            {#if u.employment_status === 'KONTRAK' && u.contract_end_date}
                                <p class="mt-0.5 text-[10px] tabular-nums text-muted-foreground">
                                    s/d {formatIdDate(u.contract_end_date)}
                                </p>
                            {/if}
                        </td>
                        <td class="px-2.5 py-2">
                            <div class="flex flex-wrap gap-1">
                                <Button
                                    size="sm"
                                    variant="outline"
                                    class="h-7 cursor-pointer px-2 text-[11px]"
                                    onclick={() => openEditUser(u)}
                                >
                                    <Pencil class="mr-1 size-3" /> Edit
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={isSelf || busy}
                                    class="h-7 cursor-pointer px-2 text-[11px]"
                                    onclick={() => {
                                        resetTarget = u;
                                        resetPasswordVal = '';
                                        modalError = null;
                                    }}
                                >
                                    <KeyRound class="mr-1 size-3" /> Reset PW
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={isSelf || busy}
                                    class="h-7 cursor-pointer px-2 text-[11px]"
                                    onclick={() =>
                                        sendJson(
                                            `/admin/users/${u.id}/unlock`,
                                            'POST',
                                            {},
                                            `Kunci login ${u.nik} dibuka.`,
                                        )}
                                >
                                    <Unlock class="mr-1 size-3" /> Unlock
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={isSelf || busy}
                                    class="h-7 cursor-pointer px-2 text-[11px]"
                                    onclick={() => {
                                        balanceTarget = u;
                                        balYear = currentYear;
                                        balAdj = Number(u.leave_balances?.[0]?.adjustment_days ?? 0);
                                        balReason = '';
                                        modalError = null;
                                    }}
                                >
                                    Saldo
                                </Button>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={isSelf || busy}
                                    class="h-7 cursor-pointer px-2 text-[11px]"
                                    onclick={() => {
                                        overrideTarget = u;
                                        ovDate = new Date().toISOString().slice(0, 10);
                                        ovDayOff = false;
                                        ovShiftId = activeShifts[0]?.id ?? '';
                                        ovReplacementDate = '';
                                        ovNotes = '';
                                        modalError = null;
                                    }}
                                >
                                    <CalendarDays class="mr-1 size-3" /> Jadwal
                                </Button>
                            </div>
                        </td>
                    </tr>
                {/each}
            </tbody>
        </table>
    </div>
</section>

<EmployeeWizardModal
    bind:open={createWizardOpen}
    offices={activeOffices}
    {divisions}
    {options}
/>

<EmployeeEditModal
    bind:userId={editUserId}
    {currentUserId}
    offices={activeOffices}
    patterns={activePatterns}
    {divisions}
    {options}
/>

{#if resetTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Reset Password: {resetTarget.nik}</h3>
            <p class="mt-1 text-xs text-muted-foreground">Karyawan wajib mengganti password saat login berikutnya.</p>
            <Input
                bind:value={resetPasswordVal}
                type="password"
                placeholder="Password baru (min 8 karakter)"
                class="mt-3 h-8 text-xs"
            />
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        resetTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={async () => {
                        if (!resetTarget) return;
                        modalError = null;
                        const ok = await sendJson(
                            `/admin/users/${resetTarget.id}/reset-password`,
                            'POST',
                            { new_password: resetPasswordVal },
                            `Password ${resetTarget.nik} direset.`,
                            (msg) => {
                                modalError = msg;
                            },
                        );
                        if (ok) resetTarget = null;
                    }}
                >
                    Reset Password
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if balanceTarget}
    {@const curBal = balanceTarget.leave_balances?.[0]}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Penyesuaian Saldo Cuti: {balanceTarget.nik}</h3>
            {#if curBal}
                <div class="mt-2 grid grid-cols-3 gap-1 rounded border border-border bg-muted/40 p-2 font-mono text-[11px] tabular-nums text-foreground">
                    <span>Jatah: {curBal.base_quota}</span>
                    <span>Prorata: {Number(curBal.prorated_deduction) > 0 ? `-${curBal.prorated_deduction}` : '0'}</span>
                    <span>Cutber: -{curBal.collective_leave_deduction}</span>
                    <span>Terpakai: {curBal.used_days}</span>
                    <span>Pending: {curBal.pending_days}</span>
                    <span>Adj: {curBal.adjustment_days}</span>
                </div>
                {#if balancePreview !== null}
                    <p class="mt-1 text-[11px] font-medium">
                        Sisa setelah penyesuaian: <span class="font-mono tabular-nums">{balancePreview.toFixed(1)}</span> Hari
                    </p>
                {/if}
                {#if Number(balYear) !== currentYear}
                    <p class="mt-1 text-[11px] text-amber-800 dark:text-amber-300">
                        Rincian di atas adalah saldo tahun {currentYear}; tahun {balYear} dihitung ulang setelah disimpan.
                    </p>
                {/if}
            {/if}
            <div class="mt-3 space-y-2 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Tahun</span>
                    <Input bind:value={balYear} type="number" class="h-8 text-xs" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Adjustment Days (-30 s/d 30)</span>
                    <Input bind:value={balAdj} type="number" step="0.5" class="h-8 text-xs" />
                </label>
                <label class="block">
                    <span class="mb-1 block font-medium">Alasan Penyesuaian</span>
                    <Input bind:value={balReason} placeholder="Minimal 3 karakter" class="h-8 text-xs" />
                </label>
            </div>
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        balanceTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={async () => {
                        if (!balanceTarget) return;
                        modalError = null;
                        const ok = await sendJson(
                            `/admin/users/${balanceTarget.id}/leave-balance`,
                            'POST',
                            { year: Number(balYear), adjustment_days: Number(balAdj), reason: balReason },
                            `Saldo cuti ${balanceTarget.nik} diperbarui.`,
                            (msg) => {
                                modalError = msg;
                            },
                        );
                        if (ok) balanceTarget = null;
                    }}
                >
                    Simpan Saldo
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if overrideTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="max-h-[90vh] w-full max-w-md overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Atur Jadwal Khusus: {overrideTarget.nik}</h3>
            <div class="mt-3 space-y-2 text-xs">
                <label class="block">
                    <span class="mb-1 block font-medium">Tanggal (&gt;= Hari Ini)</span>
                    <Input bind:value={ovDate} type="date" class="h-8 text-xs" />
                </label>
                <label class="flex items-center gap-2">
                    <input type="checkbox" bind:checked={ovDayOff} />
                    <span>Tandai sebagai Hari Libur (OFF)</span>
                </label>
                {#if ovDayOff}
                    {#if overrideTarget.role === 'EMPLOYEE'}
                        <label class="block">
                            <span class="mb-1 block font-medium">Tanggal Asal Ganti Hari (opsional)</span>
                            <Input bind:value={ovReplacementDate} type="date" class="h-8 text-xs" />
                            <span class="mt-1 block text-[11px] text-muted-foreground">
                                Pilih tanggal libur dengan kehadiran di hari libur yang sudah disetujui.
                            </span>
                        </label>
                        {#if overrideEligibleOrigins.length > 0}
                            <div class="rounded border border-border bg-muted/40 p-2">
                                <p class="mb-1 text-[11px] font-medium text-foreground">
                                    Kehadiran hari libur yang memenuhi syarat:
                                </p>
                                <div class="flex flex-wrap gap-1.5">
                                    {#each overrideEligibleOrigins as origin (`${origin.source_type}-${origin.source_id}`)}
                                        <button
                                            type="button"
                                            class={`cursor-pointer rounded border px-2 py-1 font-mono text-[11px] tabular-nums transition ${
                                                ovReplacementDate === origin.source_date
                                                    ? 'border-primary bg-primary text-primary-foreground'
                                                    : 'border-border bg-card text-foreground hover:border-primary'
                                            }`}
                                            onclick={() => (ovReplacementDate = origin.source_date)}
                                        >
                                            {origin.source_date} (≤ {origin.deadline_date})
                                        </button>
                                    {/each}
                                </div>
                            </div>
                        {/if}
                    {/if}
                    <label class="block">
                        <span class="mb-1 block font-medium">Catatan / Alasan</span>
                        <Input bind:value={ovNotes} placeholder="Wajib untuk ganti hari" class="h-8 text-xs" />
                    </label>
                {/if}
                {#if !ovDayOff}
                    <label class="block">
                        <span class="mb-1 block font-medium">Shift</span>
                        <select bind:value={ovShiftId} class="h-8 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground">
                            {#each activeShifts as s (s.id)}
                                <option value={s.id}>{s.code} - {s.name}</option>
                            {/each}
                        </select>
                    </label>
                {/if}
            </div>
            {#if overrideUpcomingGantiHari.length > 0}
                <div class="mt-3 rounded border border-border bg-muted/40 p-2.5 text-xs">
                    <p class="mb-1.5 font-medium text-foreground">Ganti Hari Mendatang</p>
                    <div class="space-y-1.5">
                        {#each overrideUpcomingGantiHari as item (item.id)}
                            <div class="flex items-center justify-between gap-2 rounded border border-border bg-card px-2 py-1.5">
                                <div class="min-w-0">
                                    <p class="font-mono text-[11px] font-medium text-foreground tabular-nums">
                                        {item.work_date}
                                        <span class="font-normal text-muted-foreground">
                                            ← {item.compensation_source_date}
                                        </span>
                                    </p>
                                    {#if item.notes}
                                        <p class="truncate text-[11px] text-muted-foreground">{item.notes}</p>
                                    {/if}
                                </div>
                                <Button
                                    size="sm"
                                    variant="outline"
                                    disabled={busy}
                                    class="h-6 shrink-0 cursor-pointer border-red-300 px-2 text-[11px] text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-400 dark:hover:bg-red-950/50"
                                    onclick={async () => {
                                        if (!overrideTarget) return;
                                        modalError = null;
                                        await sendJson(
                                            `/admin/users/${overrideTarget.id}/schedule-override/cancel`,
                                            'POST',
                                            { work_date: item.work_date },
                                            `Ganti hari ${overrideTarget.nik} pada ${item.work_date} dibatalkan.`,
                                            (msg) => {
                                                modalError = msg;
                                            },
                                        );
                                    }}
                                >
                                    Batalkan
                                </Button>
                            </div>
                        {/each}
                    </div>
                </div>
            {/if}
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        overrideTarget = null;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={async () => {
                        if (!overrideTarget) return;
                        modalError = null;
                        const ok = await sendJson(
                            `/admin/users/${overrideTarget.id}/schedule-override`,
                            'POST',
                            {
                                work_date: ovDate,
                                is_day_off: ovDayOff,
                                shift_id: ovDayOff || ovShiftId === '' ? null : Number(ovShiftId),
                                replacement_for_date: ovDayOff && ovReplacementDate !== '' ? ovReplacementDate : null,
                                notes: ovNotes.trim() || null,
                            },
                            `Jadwal ${overrideTarget.nik} pada ${ovDate} diperbarui.`,
                            (msg) => {
                                modalError = msg;
                            },
                        );
                        if (ok) overrideTarget = null;
                    }}
                >
                    Simpan Override
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if csvBalanceOpen}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="max-h-[90vh] w-full max-w-xl overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Impor CSV Saldo Awal Cuti</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Format: `nik,year,adjustment_days,notes` (kelipatan 0.5; 2 kolom `nik,adjustment_days` juga didukung). Jika ada satu baris salah, impor batal semua. NIK duplikat ditolak. Cuti terpakai dan cuti menunggu tetap aman.
            </p>
            <div class="mt-3 space-y-2 text-xs">
                <div class="flex items-center gap-2">
                    <label class="flex items-center gap-2 font-medium">
                        <span>Tahun:</span>
                        <Input bind:value={csvBalanceYear} type="number" class="h-8 w-28 text-xs" />
                    </label>
                    <a
                        class="ml-auto font-medium text-primary underline"
                        href="data:text/csv;charset=utf-8,nik%2Cyear%2Cadjustment_days%2Cnotes%0AOFF001%2C2026%2C2%2CSaldo%20awal%0ASLS001%2C2026%2C-1.5%2CKoreksi"
                        download="template-saldo-cuti.csv"
                    >
                        Unduh Template
                    </a>
                </div>
                <FileDropzone
                    compact
                    accept=".csv,text/csv"
                    allowedExtensions={['.csv']}
                    hint="Maksimal 2 MB"
                    placeholder="Pilih file CSV atau tarik ke sini"
                    onFilesChange={(next) => {
                        const file = next[0];
                        if (file) {
                            void file.text().then((t) => {
                                csvBalanceText = t;
                            });
                        }
                    }}
                />
                <textarea bind:value={csvBalanceText} rows="4" class="w-full rounded-md border border-input bg-background p-2 font-mono text-xs text-foreground"></textarea>
                <div class="max-h-44 overflow-y-auto rounded border border-border">
                    <table class="w-full text-left text-xs">
                        <thead class="bg-muted">
                            <tr>
                                <th class="px-2 py-1">NIK</th>
                                <th class="px-2 py-1">Nama</th>
                                <th class="px-2 py-1">Tahun</th>
                                <th class="px-2 py-1">Adjustment</th>
                                <th class="px-2 py-1">Catatan</th>
                                <th class="px-2 py-1">Validasi</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border">
                            {#each csvBalanceRows as row, idx (idx)}
                                <tr>
                                    <td class="px-2 py-1 font-mono tabular-nums">{row.nik}</td>
                                    <td class="px-2 py-1">{row.userName}</td>
                                    <td class="px-2 py-1 font-mono tabular-nums">{row.year}</td>
                                    <td class="px-2 py-1 font-mono tabular-nums">{row.adjustment_days}</td>
                                    <td class="px-2 py-1 text-muted-foreground">{row.notes || '-'}</td>
                                    <td class="px-2 py-1">
                                        {#if row.unsafe}
                                            <span class="text-red-700 dark:text-red-400">Formula berbahaya!</span>
                                        {:else if row.invalidYear}
                                            <span class="text-red-700 dark:text-red-400">Tahun tidak valid</span>
                                        {:else if row.invalidAdj}
                                            <span class="text-red-700 dark:text-red-400">Angka di luar -30..30</span>
                                        {:else if row.invalidStep}
                                            <span class="text-red-700 dark:text-red-400">Harus kelipatan 0.5</span>
                                        {:else if row.ineligibleTenure}
                                            <span class="text-red-700 dark:text-red-400">Masa kerja &lt; 1 thn (saldo + ditolak)</span>
                                        {:else if row.duplicateNik}
                                            <span class="text-red-700 dark:text-red-400">NIK duplikat</span>
                                        {:else if row.notFound}
                                            <span class="text-red-700 dark:text-red-400">NIK tidak ditemukan</span>
                                        {:else if row.isSelf}
                                            <span class="text-amber-800 dark:text-amber-300">Akun sendiri (dilewati)</span>
                                        {:else}
                                            <span class="text-emerald-700 dark:text-emerald-400">Siap</span>
                                        {/if}
                                    </td>
                                </tr>
                            {/each}
                        </tbody>
                    </table>
                </div>
            </div>
            {#if modalError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    onclick={() => {
                        csvBalanceOpen = false;
                        modalError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy || csvBalanceRows.length === 0 || csvBalanceRows.some((r) => r.hasError)}
                    class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={async () => {
                        modalError = null;
                        const ok = await sendJson(
                            '/admin/users/leave-balances/import',
                            'POST',
                            {
                                year: Number(csvBalanceYear),
                                rows: csvBalanceRows.map((r) => ({
                                    nik: r.nik,
                                    year: r.year,
                                    adjustment_days: r.adjustment_days,
                                    notes: r.notes || null,
                                })),
                            },
                            'Saldo cuti CSV berhasil diimpor.',
                            (msg) => {
                                modalError = msg;
                            },
                        );
                        if (ok) csvBalanceOpen = false;
                    }}
                >
                    Proses Impor
                </Button>
            </div>
        </div>
    </div>
{/if}
