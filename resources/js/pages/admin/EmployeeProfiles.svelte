<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Profil Karyawan',
                href: '/admin/employees',
            },
        ],
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import { onDestroy, untrack } from 'svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import Check from '@lucide/svelte/icons/check';
    import Copy from '@lucide/svelte/icons/copy';
    import Eye from '@lucide/svelte/icons/eye';
    import KeyRound from '@lucide/svelte/icons/key-round';
    import MoreVertical from '@lucide/svelte/icons/more-vertical';
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Power from '@lucide/svelte/icons/power';
    import RotateCcw from '@lucide/svelte/icons/rotate-ccw';
    import Search from '@lucide/svelte/icons/search';
    import Trash2 from '@lucide/svelte/icons/trash-2';
    import X from '@lucide/svelte/icons/x';
    import AppHead from '@/components/AppHead.svelte';
    import EmployeeEditModal from '@/components/admin/EmployeeEditModal.svelte';
    import EmployeeWizardModal from '@/components/admin/EmployeeWizardModal.svelte';
    import {
        contractAlertMeta,
        employmentStatusLabel,
        fetchEmployeeDetail,
        formatIdDate,
        maritalStatusLabel,
        religionLabel,
        roleDisplayLabel,
        type ContractAlertStatus,
        type EmployeeDivisionRef,
        type EmployeeLocationRef,
        type EmployeeOptions,
        type EmployeePatternRef,
        type EmployeeProfileDetail,
        type EmployeeRole,
    } from '@/components/admin/employeeProfileHelpers';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';

    type DirectoryUser = {
        id: number;
        nik: string;
        name: string;
        email: string;
        phone: string | null;
        nik_ktp_masked: string | null;
        bank_account_number_masked: string | null;
        bank_name: string | null;
        role: EmployeeRole;
        office_location_id: number;
        office_location_name: string | null;
        default_shift_pattern_id: number | null;
        default_shift_pattern_name: string | null;
        division_id: number | null;
        division_name: string | null;
        employment_status: string | null;
        is_active: boolean;
        join_date: string;
        contract_end_date: string | null;
        contract_alert: ContractAlertStatus;
    };

    type DirectoryFilters = {
        office_location_id?: number | string | null;
        employment_status?: string | null;
        division_id?: number | string | null;
        is_active?: boolean | string | number | null;
        search?: string | null;
    };

    let {
        users,
        offices,
        shiftPatterns,
        divisions = [],
        filters,
        options,
    }: {
        users: DirectoryUser[];
        offices: EmployeeLocationRef[];
        shiftPatterns: EmployeePatternRef[];
        divisions?: EmployeeDivisionRef[];
        filters: DirectoryFilters;
        options: EmployeeOptions;
    } = $props();

    const currentUserId = $derived(page.props.auth.user?.id ?? 0);

    let filterOffice = $state('');
    let filterEmployment = $state('');
    let filterDivision = $state('');
    let filterActive = $state('');
    let searchQuery = $state('');

    $effect(() => {
        const nextOffice = filters.office_location_id
            ? String(filters.office_location_id)
            : '';
        const nextEmployment = filters.employment_status ?? '';
        const nextDivision = filters.division_id ? String(filters.division_id) : '';
        const nextActive =
            filters.is_active === undefined ||
            filters.is_active === null ||
            filters.is_active === ''
                ? ''
                : filters.is_active === true ||
                    filters.is_active === 1 ||
                    filters.is_active === '1'
                  ? '1'
                  : '0';
        const nextSearch = filters.search ?? '';

        untrack(() => {
            filterOffice = nextOffice;
            filterEmployment = nextEmployment;
            filterDivision = nextDivision;
            filterActive = nextActive;
            searchQuery = nextSearch;
        });
    });

    let wizardOpen = $state(false);
    let editUserId = $state<number | null>(null);

    let actionBusy = $state(false);
    let actionError = $state<string | null>(null);
    let actionSuccess = $state<string | null>(null);

    let openMenuId = $state<number | null>(null);
    let menuCoords = $state<{ top: number; right: number }>({ top: 0, right: 0 });

    let resetConfirmTarget = $state<DirectoryUser | null>(null);
    let tempPasswordModal = $state<{ user: DirectoryUser; password: string } | null>(null);
    let tempPasswordCopied = $state(false);
    let toggleActiveTarget = $state<DirectoryUser | null>(null);
    let deleteTarget = $state<DirectoryUser | null>(null);
    let modalError = $state<string | null>(null);

    let detailOpen = $state(false);
    let detailLoading = $state(false);
    let detailError = $state<string | null>(null);
    let detailUser = $state<EmployeeProfileDetail | null>(null);
    let detailSubject = $state('');
    let detailController: AbortController | null = null;

    const summary = $derived({
        total: users.length,
        kontrak: users.filter((u) => u.employment_status === 'KONTRAK').length,
        tetap: users.filter((u) => u.employment_status === 'TETAP').length,
        alerts: users.filter((u) => u.contract_alert !== null).length,
    });

    const activeFilterCount = $derived(
        [
            searchQuery.trim() !== '',
            filterOffice !== '',
            filterEmployment !== '',
            filterDivision !== '',
            filterActive !== '',
        ].filter(Boolean).length,
    );

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';

    function generateTempPassword(): string {
        const upper = 'ABCDEFGHJKLMNPQRSTUVWXYZ';
        const lower = 'abcdefghjkmnpqrstuvwxyz';
        const digits = '23456789';
        const symbols = '!@#$%';
        const all = upper + lower + digits + symbols;
        const pick = (pool: string) => pool[Math.floor(Math.random() * pool.length)];
        const chars = [pick(upper), pick(lower), pick(digits), pick(symbols)];
        for (let i = 0; i < 8; i++) {
            chars.push(pick(all));
        }
        return chars.sort(() => Math.random() - 0.5).join('');
    }

    function toggleRowMenu(userId: number, event: MouseEvent): void {
        event.stopPropagation();
        if (openMenuId === userId) {
            openMenuId = null;
            return;
        }
        const btn = event.currentTarget as HTMLElement;
        const rect = btn.getBoundingClientRect();
        menuCoords = {
            top: rect.bottom + 4,
            right: window.innerWidth - rect.right,
        };
        openMenuId = userId;
    }

    function handleWindowKeydown(event: KeyboardEvent): void {
        if (event.key === 'Escape' && openMenuId !== null) {
            openMenuId = null;
        }
    }

    function handleWindowClick(): void {
        if (openMenuId !== null) {
            openMenuId = null;
        }
    }

    async function sendUserAction(
        url: string,
        method: 'POST' | 'PATCH' | 'DELETE',
        payload: Record<string, unknown>,
    ): Promise<{ ok: boolean; data: Record<string, unknown>; message?: string }> {
        actionBusy = true;
        modalError = null;
        actionError = null;
        actionSuccess = null;
        try {
            const res = await fetch(url, {
                method,
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });
            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            } & Record<string, unknown>;
            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : undefined;
                const msg = firstErr || data.message || 'Operasi gagal diproses.';
                modalError = msg;
                return { ok: false, data, message: msg };
            }
            return { ok: true, data };
        } catch {
            const msg = 'Koneksi bermasalah. Silakan coba lagi.';
            modalError = msg;
            return { ok: false, data: {}, message: msg };
        } finally {
            actionBusy = false;
        }
    }

    async function confirmResetPassword(): Promise<void> {
        if (!resetConfirmTarget) return;
        const target = resetConfirmTarget;
        const tempPassword = generateTempPassword();
        const res = await sendUserAction(
            `/admin/users/${target.id}/reset-password`,
            'POST',
            { new_password: tempPassword },
        );
        if (!res.ok) return;
        const returnedPassword =
            typeof res.data.temporary_password === 'string' && res.data.temporary_password
                ? res.data.temporary_password
                : tempPassword;
        resetConfirmTarget = null;
        tempPasswordCopied = false;
        tempPasswordModal = { user: target, password: returnedPassword };
        actionSuccess = `Kata sandi ${target.name} berhasil direset.`;
    }

    async function confirmToggleActive(): Promise<void> {
        if (!toggleActiveTarget) return;
        const target = toggleActiveTarget;
        const nextActive = !target.is_active;
        const res = await sendUserAction(`/admin/users/${target.id}`, 'PATCH', {
            is_active: nextActive,
        });
        if (!res.ok) return;
        toggleActiveTarget = null;
        actionSuccess = nextActive
            ? `Akun ${target.name} berhasil diaktifkan kembali.`
            : `Akun ${target.name} dinonaktifkan (Resign).`;
        router.reload({ only: ['users'] });
    }

    async function confirmDeleteUser(): Promise<void> {
        if (!deleteTarget) return;
        const target = deleteTarget;
        const res = await sendUserAction(`/admin/users/${target.id}`, 'DELETE', {});
        if (!res.ok) return;
        deleteTarget = null;
        actionSuccess = `Akun ${target.name} berhasil dihapus.`;
        router.reload({ only: ['users'] });
    }

    async function copyTempPassword(): Promise<void> {
        if (!tempPasswordModal) return;
        try {
            await navigator.clipboard.writeText(tempPasswordModal.password);
            tempPasswordCopied = true;
        } catch {
            tempPasswordCopied = false;
        }
    }

    function applyFilters() {
        const params: Record<string, string> = {};
        if (filterOffice) params.office_location_id = filterOffice;
        if (filterEmployment) params.employment_status = filterEmployment;
        if (filterDivision) params.division_id = filterDivision;
        if (filterActive !== '') params.is_active = filterActive;
        if (searchQuery.trim()) params.search = searchQuery.trim();

        router.get('/admin/employees', params, {
            preserveState: true,
            preserveScroll: true,
            replace: true,
        });
    }

    function resetFilters() {
        filterOffice = '';
        filterEmployment = '';
        filterDivision = '';
        filterActive = '';
        searchQuery = '';
        router.get(
            '/admin/employees',
            {},
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }

    function closeDetail() {
        detailController?.abort();
        detailController = null;
        detailOpen = false;
        detailLoading = false;
        detailError = null;
        detailUser = null;
    }

    async function openDetail(row: DirectoryUser) {
        detailController?.abort();
        const controller = new AbortController();
        detailController = controller;

        detailSubject = `${row.nik} — ${row.name}`;
        detailUser = null;
        detailError = null;
        detailLoading = true;
        detailOpen = true;

        try {
            const data = await fetchEmployeeDetail(row.id, controller.signal);
            if (controller.signal.aborted) return;
            detailUser = data;
        } catch (err) {
            if ((err as { name?: string })?.name === 'AbortError') return;
            detailError =
                err instanceof Error
                    ? err.message
                    : 'Gagal memuat detail karyawan.';
        } finally {
            if (detailController === controller) {
                detailLoading = false;
            }
        }
    }

    onDestroy(() => {
        detailController?.abort();
    });
</script>

<AppHead title="Profil Karyawan" />

<svelte:window onkeydown={handleWindowKeydown} onclick={handleWindowClick} />

<div class="space-y-5 p-6 text-foreground">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Direktori Profil Karyawan
            </h1>
            <p class="mt-0.5 text-xs text-muted-foreground">
                Data karyawan lintas cabang, status kerja kontrak/tetap, dan rekening gaji
            </p>
        </div>

        <Button
            size="sm"
            class="h-9 cursor-pointer rounded-[10px] bg-primary px-3.5 text-xs font-medium text-primary-foreground hover:bg-[#4E2E17]"
            onclick={() => {
                wizardOpen = true;
            }}
        >
            <Plus class="mr-1.5 size-4" />
            Tambah Karyawan
        </Button>
    </div>

    <!-- Summary Cards -->
    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <div class="rounded-2xl border border-border bg-card p-4">
            <p class="text-xs text-muted-foreground">Total Ditampilkan</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums text-foreground">
                {summary.total}
            </p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
            <p class="text-xs text-muted-foreground">Karyawan Tetap</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums text-emerald-700 dark:text-emerald-400">
                {summary.tetap}
            </p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
            <p class="text-xs text-muted-foreground">Karyawan Kontrak</p>
            <p class="mt-1.5 text-2xl font-medium tabular-nums text-primary">
                {summary.kontrak}
            </p>
        </div>
        <div class="rounded-2xl border border-border bg-card p-4">
            <p class="text-xs text-muted-foreground">Peringatan Kontrak (&le;30 hr)</p>
            <p
                class="mt-1.5 text-2xl font-medium tabular-nums {summary.alerts >
                0
                    ? 'text-amber-700 dark:text-amber-400'
                    : 'text-foreground'}"
            >
                {summary.alerts}
            </p>
        </div>
    </div>

    {#if actionError}
        <div class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
            {actionError}
        </div>
    {/if}
    {#if actionSuccess}
        <div class="rounded-2xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300">
            {actionSuccess}
        </div>
    {/if}

    <!-- Filter Toolbar -->
    <form
        class="flex flex-wrap items-center gap-2 rounded-2xl border border-border bg-card p-3"
        onsubmit={(e) => {
            e.preventDefault();
            applyFilters();
        }}
    >
        <div class="relative min-w-52 flex-1">
            <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
            <Input
                bind:value={searchQuery}
                placeholder="Cari NIK, nama, atau email…"
                class="h-8 rounded-lg bg-background pl-8 text-xs text-foreground"
            />
        </div>

        <div class="inline-flex items-center rounded-lg border border-border bg-background p-0.5 text-[11px]">
            {#each [
                { val: '', label: 'Semua' },
                { val: '1', label: 'Aktif' },
                { val: '0', label: 'Nonaktif' },
            ] as pill (pill.val)}
                <button
                    type="button"
                    onclick={() => {
                        filterActive = pill.val;
                        applyFilters();
                    }}
                    class="cursor-pointer rounded-md px-2.5 py-1 font-medium transition-colors {filterActive === pill.val
                        ? 'bg-primary text-primary-foreground'
                        : 'text-muted-foreground hover:text-foreground'}"
                >
                    {pill.label}
                </button>
            {/each}
        </div>

        <select
            bind:value={filterOffice}
            onchange={applyFilters}
            aria-label="Filter cabang"
            class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
        >
            <option value="">Semua Cabang</option>
            {#each offices as o (o.id)}
                <option value={String(o.id)}>{o.name}</option>
            {/each}
        </select>

        <select
            bind:value={filterEmployment}
            onchange={applyFilters}
            aria-label="Filter status kerja"
            class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
        >
            <option value="">Semua Status Kerja</option>
            {#each options.employment_status ?? [] as opt (opt)}
                <option value={opt}>{employmentStatusLabel(opt)}</option>
            {/each}
        </select>

        <select
            bind:value={filterDivision}
            onchange={applyFilters}
            aria-label="Filter divisi"
            class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
        >
            <option value="">Semua Divisi</option>
            {#each divisions as div (div.id)}
                <option value={String(div.id)}>{div.name}</option>
            {/each}
        </select>

        <div class="ml-auto flex items-center gap-2">
            {#if activeFilterCount > 0}
                <span class="inline-flex items-center rounded-full border border-primary/25 bg-primary/10 px-2.5 py-0.5 text-[11px] font-medium text-primary">
                    {activeFilterCount} filter aktif
                </span>
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer rounded-lg px-2.5 text-xs"
                    onclick={resetFilters}
                >
                    <RotateCcw class="mr-1 size-3" />
                    Reset Filter
                </Button>
            {/if}
            <Button
                type="submit"
                size="sm"
                class="h-8 cursor-pointer rounded-lg bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
            >
                Terapkan
            </Button>
        </div>
    </form>

    <!-- Directory Table -->
    <section class="overflow-x-auto rounded-2xl border border-border bg-card">
        <div class="border-b border-border px-4 py-3">
            <h2 class="text-base font-medium text-foreground">
                Daftar Karyawan ({users.length})
            </h2>
        </div>

        {#if users.length === 0}
            <p class="px-4 py-8 text-center text-xs text-muted-foreground">
                Tidak ada data karyawan yang sesuai filter.
            </p>
        {:else}
            <table class="w-full text-left text-[13px]">
                <thead>
                    <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                        <th class="px-3 font-medium">NIK / Nama</th>
                        <th class="px-3 font-medium">Divisi</th>
                        <th class="px-3 font-medium">Cabang &amp; Shift</th>
                        <th class="px-3 font-medium">NIK KTP</th>
                        <th class="px-3 font-medium">Rekening Bank</th>
                        <th class="px-3 font-medium">Status Kerja</th>
                        <th class="px-3 font-medium">Status Akun</th>
                        <th class="px-3 text-right font-medium">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border">
                    {#each users as u (u.id)}
                        {@const alertMeta = contractAlertMeta(u.contract_alert)}
                        <tr
                            class="cursor-pointer transition-colors hover:bg-muted/40"
                            onclick={() => openDetail(u)}
                        >
                            <td class="px-3 py-2.5">
                                <p class="font-medium text-foreground">
                                    <span class="font-mono text-xs tabular-nums text-muted-foreground">
                                        {u.nik}
                                    </span>
                                    — {u.name}
                                </p>
                                <p class="text-[11px] text-muted-foreground">
                                    {u.email}{u.phone ? ` · ${u.phone}` : ''}
                                </p>
                            </td>
                            <td class="px-3 py-2.5 text-xs text-foreground">
                                {u.division_name ?? '—'}
                            </td>
                            <td class="px-3 py-2.5 text-xs">
                                <p class="font-medium text-foreground">
                                    {u.office_location_name ?? '—'}
                                </p>
                                <p class="text-[11px] text-muted-foreground">
                                    {roleDisplayLabel(u.role)} · {u.default_shift_pattern_name ?? 'Fleksibel'}
                                </p>
                            </td>
                            <td class="px-3 py-2.5 font-mono text-xs tabular-nums text-muted-foreground">
                                {u.nik_ktp_masked ?? '—'}
                            </td>
                            <td class="px-3 py-2.5 text-xs">
                                <p class="text-foreground">{u.bank_name ?? '—'}</p>
                                <p class="font-mono text-[11px] tabular-nums text-muted-foreground">
                                    {u.bank_account_number_masked ?? '—'}
                                </p>
                            </td>
                            <td class="px-3 py-2.5 text-xs">
                                <div class="flex flex-wrap items-center gap-1.5">
                                    <span class="{badgeBase} border-border bg-muted text-foreground">
                                        {employmentStatusLabel(u.employment_status)}
                                    </span>
                                    {#if alertMeta}
                                        <span class="{badgeBase} {alertMeta.className}">
                                            <AlertTriangle class="size-3" />
                                            {alertMeta.label}
                                        </span>
                                    {/if}
                                </div>
                                {#if u.employment_status === 'KONTRAK' && u.contract_end_date}
                                    <p class="mt-0.5 text-[11px] tabular-nums text-muted-foreground">
                                        Berakhir: {formatIdDate(u.contract_end_date)}
                                    </p>
                                {/if}
                            </td>
                            <td class="px-3 py-2.5">
                                <span
                                    class="{badgeBase} {u.is_active
                                        ? 'border-emerald-300 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300'
                                        : 'border-border bg-muted text-muted-foreground'}"
                                >
                                    {u.is_active ? 'Aktif' : 'Nonaktif'}
                                </span>
                            </td>
                            <td class="px-3 py-2.5 text-right" onclick={(e: MouseEvent) => e.stopPropagation()}>
                                <button
                                    type="button"
                                    aria-label="Menu tindakan karyawan"
                                    aria-haspopup="menu"
                                    aria-expanded={openMenuId === u.id}
                                    onclick={(e) => toggleRowMenu(u.id, e)}
                                    class="inline-flex size-8 cursor-pointer items-center justify-center rounded-lg border border-border bg-background text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                                >
                                    <MoreVertical class="size-4" />
                                </button>
                                {#if openMenuId === u.id}
                                    <div
                                        role="menu"
                                        tabindex="-1"
                                        style="top: {menuCoords.top}px; right: {menuCoords.right}px;"
                                        onclick={(e) => e.stopPropagation()}
                                        onkeydown={(e) => e.stopPropagation()}
                                        class="fixed z-50 w-52 rounded-xl border border-border bg-popover p-1 text-left text-xs text-popover-foreground shadow-lg"
                                    >
                                        <button
                                            type="button"
                                            role="menuitem"
                                            onclick={() => {
                                                openMenuId = null;
                                                void openDetail(u);
                                            }}
                                            class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 hover:bg-muted"
                                        >
                                            <Eye class="size-3.5 text-muted-foreground" />
                                            <span>Lihat Detail</span>
                                        </button>
                                        <button
                                            type="button"
                                            role="menuitem"
                                            onclick={() => {
                                                openMenuId = null;
                                                editUserId = u.id;
                                            }}
                                            class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 hover:bg-muted"
                                        >
                                            <Pencil class="size-3.5 text-muted-foreground" />
                                            <span>Edit</span>
                                        </button>
                                        {#if u.id !== currentUserId}
                                            <button
                                                type="button"
                                                role="menuitem"
                                                onclick={() => {
                                                    openMenuId = null;
                                                    modalError = null;
                                                    resetConfirmTarget = u;
                                                }}
                                                class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 hover:bg-muted"
                                            >
                                                <KeyRound class="size-3.5 text-muted-foreground" />
                                                <span>Reset Kata Sandi</span>
                                            </button>
                                            <button
                                                type="button"
                                                role="menuitem"
                                                onclick={() => {
                                                    openMenuId = null;
                                                    modalError = null;
                                                    toggleActiveTarget = u;
                                                }}
                                                class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 {u.is_active
                                                    ? 'text-amber-700 hover:bg-amber-50 dark:text-amber-400 dark:hover:bg-amber-950/50'
                                                    : 'text-emerald-700 hover:bg-emerald-50 dark:text-emerald-400 dark:hover:bg-emerald-950/50'}"
                                            >
                                                <Power class="size-3.5" />
                                                <span>{u.is_active ? 'Nonaktifkan (Resign)' : 'Aktifkan'}</span>
                                            </button>
                                            <div class="my-1 border-t border-border/70"></div>
                                            <button
                                                type="button"
                                                role="menuitem"
                                                onclick={() => {
                                                    openMenuId = null;
                                                    modalError = null;
                                                    deleteTarget = u;
                                                }}
                                                class="flex w-full cursor-pointer items-center gap-2 rounded-lg px-2.5 py-1.5 text-destructive hover:bg-destructive/10"
                                            >
                                                <Trash2 class="size-3.5" />
                                                <span>Hapus Akun</span>
                                            </button>
                                        {/if}
                                    </div>
                                {/if}
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        {/if}
    </section>
</div>

<!-- Employee Full Detail Modal -->
{#if detailOpen}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="detail-employee-title"
    >
        <div
            class="max-h-[92vh] w-full max-w-2xl overflow-y-auto rounded-2xl border border-border bg-card p-5 text-foreground shadow-xl"
        >
            <div class="mb-4 flex items-start justify-between gap-3 border-b border-border pb-3">
                <div>
                    <h3 id="detail-employee-title" class="text-base font-semibold">
                        Detail Profil Karyawan
                    </h3>
                    <p class="text-xs text-muted-foreground">{detailSubject}</p>
                </div>
                <button
                    type="button"
                    aria-label="Tutup detail"
                    class="rounded-md p-1 text-muted-foreground hover:bg-muted hover:text-foreground"
                    onclick={closeDetail}
                >
                    <X class="size-4" />
                </button>
            </div>

            {#if detailLoading}
                <p class="py-8 text-center text-xs text-muted-foreground">
                    Memuat detail karyawan…
                </p>
            {:else if detailError}
                <div
                    role="alert"
                    class="rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {detailError}
                </div>
            {:else if detailUser}
                <div class="space-y-4 text-xs">
                    {#if detailUser.reference_photo_url}
                        <div class="flex items-center gap-3">
                            <img
                                src={detailUser.reference_photo_url}
                                alt={detailUser.name}
                                class="size-16 rounded-xl border border-border object-cover"
                            />
                            <div>
                                <p class="text-sm font-semibold text-foreground">
                                    {detailUser.name}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {detailUser.nik} · {roleDisplayLabel(detailUser.role)}
                                </p>
                            </div>
                        </div>
                    {/if}

                    <div>
                        <h4 class="mb-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                            Data Pribadi
                        </h4>
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-2.5 rounded-xl border border-border bg-background p-3.5 sm:grid-cols-2">
                            <div>
                                <dt class="text-muted-foreground">Nama Lengkap</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.name}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Email</dt>
                                <dd class="mt-0.5 font-medium break-all">{detailUser.email}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">No. HP / Telepon</dt>
                                <dd class="mt-0.5 font-medium tabular-nums">{detailUser.phone ?? '—'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">NIK KTP</dt>
                                <dd class="mt-0.5 font-mono font-medium tabular-nums">{detailUser.nik_ktp ?? '—'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Tanggal Lahir</dt>
                                <dd class="mt-0.5 font-medium tabular-nums">{formatIdDate(detailUser.birth_date)}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Status Pernikahan</dt>
                                <dd class="mt-0.5 font-medium">{maritalStatusLabel(detailUser.marital_status)}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Agama</dt>
                                <dd class="mt-0.5 font-medium">{religionLabel(detailUser.religion)}</dd>
                            </div>
                            <div class="sm:col-span-2">
                                <dt class="text-muted-foreground">Alamat KTP</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.ktp_address ?? '—'}</dd>
                            </div>
                            <div class="sm:col-span-2">
                                <dt class="text-muted-foreground">Alamat Domisili Saat Ini</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.current_address ?? '—'}</dd>
                            </div>
                        </dl>
                    </div>

                    <div>
                        <h4 class="mb-2 text-[11px] font-semibold tracking-wide text-muted-foreground uppercase">
                            Status Kerja &amp; Rekening Bank
                        </h4>
                        <dl class="grid grid-cols-1 gap-x-4 gap-y-2.5 rounded-xl border border-border bg-background p-3.5 sm:grid-cols-2">
                            <div>
                                <dt class="text-muted-foreground">ID Karyawan (NIK)</dt>
                                <dd class="mt-0.5 font-mono font-medium">{detailUser.nik}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Peran</dt>
                                <dd class="mt-0.5 font-medium">{roleDisplayLabel(detailUser.role)}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Cabang (Homebase)</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.office_location_name ?? '—'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Pola Shift Default</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.default_shift_pattern_name ?? 'Fleksibel'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Tanggal Bergabung</dt>
                                <dd class="mt-0.5 font-medium tabular-nums">{formatIdDate(detailUser.join_date)}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Status Kerja</dt>
                                <dd class="mt-0.5 font-medium">{employmentStatusLabel(detailUser.employment_status)}</dd>
                            </div>
                            {#if detailUser.employment_status === 'KONTRAK' || detailUser.contract_end_date}
                                <div>
                                    <dt class="text-muted-foreground">Berakhir Kontrak</dt>
                                    <dd class="mt-0.5 font-medium tabular-nums">{formatIdDate(detailUser.contract_end_date)}</dd>
                                </div>
                            {/if}
                            <div>
                                <dt class="text-muted-foreground">Status Akun</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.is_active ? 'Aktif' : 'Nonaktif'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Divisi</dt>
                                <dd class="mt-0.5 font-medium">
                                    {detailUser.division_name ?? detailUser.organization ?? '—'}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Jabatan</dt>
                                <dd class="mt-0.5 font-medium">
                                    {detailUser.job_position ?? '—'}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Nama Bank</dt>
                                <dd class="mt-0.5 font-medium">{detailUser.bank_name ?? '—'}</dd>
                            </div>
                            <div>
                                <dt class="text-muted-foreground">Nomor Rekening</dt>
                                <dd class="mt-0.5 font-mono font-medium tabular-nums">{detailUser.bank_account_number ?? '—'}</dd>
                            </div>
                        </dl>
                    </div>
                </div>
            {/if}

            <div class="mt-5 flex justify-end gap-2 border-t border-border pt-3">
                <Button type="button" size="sm" variant="outline" onclick={closeDetail}>
                    Tutup
                </Button>
                {#if detailUser}
                    <Button
                        type="button"
                        size="sm"
                        class="bg-primary text-primary-foreground hover:bg-[#4E2E17]"
                        onclick={() => {
                            const id = detailUser?.id ?? null;
                            closeDetail();
                            editUserId = id;
                        }}
                    >
                        <Pencil class="mr-1.5 size-3.5" />
                        Edit Karyawan
                    </Button>
                {/if}
            </div>
        </div>
    </div>
{/if}

<EmployeeWizardModal
    bind:open={wizardOpen}
    {offices}
    {divisions}
    {options}
/>

<EmployeeEditModal
    bind:userId={editUserId}
    {currentUserId}
    {offices}
    patterns={shiftPatterns}
    {divisions}
    {options}
/>

{#if resetConfirmTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Reset Kata Sandi Karyawan?</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Kata sandi sementara baru akan dibuat untuk <span class="font-semibold text-foreground">{resetConfirmTarget.name}</span> ({resetConfirmTarget.nik}). Karyawan wajib mengganti kata sandi saat masuk berikutnya.
            </p>
            {#if modalError}
                <div role="alert" class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button size="sm" variant="outline" onclick={() => { resetConfirmTarget = null; modalError = null; }}>
                    Batal
                </Button>
                <Button size="sm" disabled={actionBusy} class="bg-primary text-primary-foreground hover:bg-[#4E2E17]" onclick={confirmResetPassword}>
                    {actionBusy ? 'Memproses…' : 'Reset Kata Sandi'}
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if tempPasswordModal}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Kata Sandi Sementara</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Berikan kata sandi sementara ini kepada <span class="font-semibold text-foreground">{tempPasswordModal.user.name}</span> ({tempPasswordModal.user.nik}).
            </p>
            <div class="mt-3 flex items-center justify-between gap-2 rounded-xl border border-border bg-muted/50 px-3 py-2.5">
                <code class="font-mono text-sm font-semibold tracking-wide text-foreground select-all">
                    {tempPasswordModal.password}
                </code>
                <Button size="sm" variant="outline" class="h-7 px-2 text-xs" onclick={copyTempPassword}>
                    {#if tempPasswordCopied}
                        <Check class="mr-1 size-3 text-emerald-600" /> Disalin
                    {:else}
                        <Copy class="mr-1 size-3" /> Salin
                    {/if}
                </Button>
            </div>
            <div class="mt-4 flex justify-end">
                <Button size="sm" class="bg-primary text-primary-foreground hover:bg-[#4E2E17]" onclick={() => { tempPasswordModal = null; }}>
                    Selesai
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if toggleActiveTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">
                {toggleActiveTarget.is_active ? 'Nonaktifkan Karyawan (Resign)?' : 'Aktifkan Kembali Karyawan?'}
            </h3>
            <p class="mt-1 text-xs text-muted-foreground">
                {#if toggleActiveTarget.is_active}
                    Akun <span class="font-semibold text-foreground">{toggleActiveTarget.name}</span> ({toggleActiveTarget.nik}) akan dinonaktifkan dan tidak dapat masuk ke sistem.
                {:else}
                    Akun <span class="font-semibold text-foreground">{toggleActiveTarget.name}</span> ({toggleActiveTarget.nik}) akan diaktifkan kembali.
                {/if}
            </p>
            {#if modalError}
                <div role="alert" class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button size="sm" variant="outline" onclick={() => { toggleActiveTarget = null; modalError = null; }}>
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={actionBusy}
                    class={toggleActiveTarget.is_active ? 'bg-amber-700 text-white hover:bg-amber-800' : 'bg-emerald-700 text-white hover:bg-emerald-800'}
                    onclick={confirmToggleActive}
                >
                    {actionBusy ? 'Memproses…' : toggleActiveTarget.is_active ? 'Ya, Nonaktifkan' : 'Ya, Aktifkan'}
                </Button>
            </div>
        </div>
    </div>
{/if}

{#if deleteTarget}
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" role="dialog" aria-modal="true">
        <div class="w-full max-w-sm rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-sm font-semibold">Hapus Akun Karyawan?</h3>
            <p class="mt-1 text-xs text-muted-foreground">
                Akun <span class="font-semibold text-foreground">{deleteTarget.name}</span> ({deleteTarget.nik}) akan dihapus permanen. Tindakan ini tidak dapat dibatalkan.
            </p>
            {#if modalError}
                <div role="alert" class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                    {modalError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button size="sm" variant="outline" onclick={() => { deleteTarget = null; modalError = null; }}>
                    Batal
                </Button>
                <Button size="sm" disabled={actionBusy} class="bg-red-700 text-white hover:bg-red-800" onclick={confirmDeleteUser}>
                    {actionBusy ? 'Menghapus…' : 'Hapus Akun'}
                </Button>
            </div>
        </div>
    </div>
{/if}
