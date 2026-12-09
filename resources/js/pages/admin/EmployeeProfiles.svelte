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
    import Pencil from '@lucide/svelte/icons/pencil';
    import Plus from '@lucide/svelte/icons/plus';
    import Search from '@lucide/svelte/icons/search';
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

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';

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
            class="h-9 cursor-pointer rounded-[10px] bg-primary px-3.5 text-xs font-medium text-primary-foreground hover:bg-primary/90"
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
            <p class="text-xs text-muted-foreground">Alert Kontrak (&le;30 hr)</p>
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

    <!-- Filter Bar -->
    <form
        class="flex flex-wrap items-end gap-2.5 rounded-2xl border border-border bg-card p-4"
        onsubmit={(e) => {
            e.preventDefault();
            applyFilters();
        }}
    >
        <label class="flex min-w-52 flex-1 flex-col gap-1 text-[11px] font-medium text-muted-foreground">
            <span>Cari Karyawan</span>
            <div class="relative">
                <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                <Input
                    bind:value={searchQuery}
                    placeholder="NIK, nama, atau email…"
                    class="h-9 rounded-[10px] bg-background pl-8 text-xs text-foreground"
                />
            </div>
        </label>

        <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
            <span>Cabang</span>
            <select
                bind:value={filterOffice}
                onchange={applyFilters}
                class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua cabang</option>
                {#each offices as o (o.id)}
                    <option value={String(o.id)}>{o.name}</option>
                {/each}
            </select>
        </label>

        <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
            <span>Status Kerja</span>
            <select
                bind:value={filterEmployment}
                onchange={applyFilters}
                class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua status kerja</option>
                {#each options.employment_status ?? [] as opt (opt)}
                    <option value={opt}>{employmentStatusLabel(opt)}</option>
                {/each}
            </select>
        </label>

        <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
            <span>Divisi</span>
            <select
                bind:value={filterDivision}
                onchange={applyFilters}
                class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua divisi</option>
                {#each divisions as div (div.id)}
                    <option value={String(div.id)}>{div.name}</option>
                {/each}
            </select>
        </label>

        <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
            <span>Status Akun</span>
            <select
                bind:value={filterActive}
                onchange={applyFilters}
                class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="">Semua status</option>
                <option value="1">Aktif</option>
                <option value="0">Nonaktif</option>
            </select>
        </label>

        <div class="flex items-center gap-2">
            <Button
                type="submit"
                size="sm"
                class="h-9 cursor-pointer rounded-[10px] bg-primary px-3.5 text-xs text-primary-foreground hover:bg-primary/90"
            >
                Terapkan
            </Button>
            {#if filterOffice || filterEmployment || filterDivision || filterActive !== '' || searchQuery}
                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    class="h-9 cursor-pointer rounded-[10px] px-3 text-xs"
                    onclick={resetFilters}
                >
                    Reset
                </Button>
            {/if}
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
                            <td class="px-3 py-2.5 text-right">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class="h-7 cursor-pointer px-2.5 text-[11px]"
                                    onclick={(e: MouseEvent) => {
                                        e.stopPropagation();
                                        editUserId = u.id;
                                    }}
                                >
                                    <Pencil class="mr-1 size-3" />
                                    Edit
                                </Button>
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
                        class="bg-primary text-primary-foreground hover:bg-primary/90"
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
