<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';

    type AuditLogItem = {
        id: number;
        actor: { nik: string; name: string } | null;
        entity: string;
        record_id: number;
        action: string;
        reason: string | null;
        old_values: Record<string, unknown> | null;
        new_values: Record<string, unknown> | null;
        prev_hash: string | null;
        row_hash: string | null;
        has_hash: boolean;
        hash_valid: boolean;
        chain_valid: boolean;
        created_at: string;
    };

    type AuditFilters = {
        entity?: string;
        action?: string;
        date_from?: string;
        date_to?: string;
    };

    let {
        logs,
        filters = {},
        availableEntities = [],
        availableActions = [],
    }: {
        logs: AuditLogItem[];
        filters?: AuditFilters;
        availableEntities?: string[];
        availableActions?: string[];
    } = $props();

    let openId = $state<number | null>(null);
    let filterEntity = $state('');
    let filterAction = $state('');
    let filterDateFrom = $state('');
    let filterDateTo = $state('');

    $effect(() => {
        filterEntity = filters.entity ?? '';
        filterAction = filters.action ?? '';
        filterDateFrom = filters.date_from ?? '';
        filterDateTo = filters.date_to ?? '';
    });

    function applyFilters() {
        const params: Record<string, string> = {};
        if (filterEntity) params.entity = filterEntity;
        if (filterAction) params.action = filterAction;
        if (filterDateFrom) params.date_from = filterDateFrom;
        if (filterDateTo) params.date_to = filterDateTo;
        router.get('/admin/audit-logs', params, { preserveState: true });
    }

    function resetFilters() {
        filterEntity = '';
        filterAction = '';
        filterDateFrom = '';
        filterDateTo = '';
        router.get('/admin/audit-logs', {}, { preserveState: true });
    }

    const timezone = $derived(
        (page.props.office as { timezone?: string } | undefined)?.timezone ??
            'Asia/Jakarta',
    );
    const invalidCount = $derived(
        logs.filter(
            (log) => log.has_hash && (!log.hash_valid || !log.chain_valid),
        ).length,
    );
    const legacyCount = $derived(
        logs.filter((log) => !log.has_hash).length,
    );

    function formatDateTime(value: string): string {
        return new Intl.DateTimeFormat('id-ID', {
            timeZone: timezone,
            day: '2-digit',
            month: '2-digit',
            year: 'numeric',
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        }).format(new Date(value));
    }

    function pretty(value: Record<string, unknown> | null): string {
        return value === null ? '-' : JSON.stringify(value, null, 2);
    }

    const entityLabels: Record<string, string> = {
        users: 'Karyawan',
        attendance_logs: 'Absensi Kantor',
        sales_visits: 'Kunjungan Sales',
        leave_requests: 'Pengajuan Cuti/Izin',
        leave_balances: 'Saldo Cuti',
        locations: 'Kantor & Toko',
        shifts: 'Jam Shift',
        shift_patterns: 'Pola Jadwal',
        user_shift_schedules: 'Jadwal Harian',
        holidays: 'Hari Libur',
        activity_categories: 'Kategori Aktivitas',
        export_mappings: 'Kode Ekspor',
    };

    const actionLabels: Record<string, string> = {
        CREATE: 'Tambah data',
        UPDATE: 'Ubah data',
        SOFT_DELETE: 'Nonaktifkan',
        RESET_PASSWORD: 'Reset password',
        UNLOCK_ACCOUNT: 'Buka kunci akun',
        CORRECT_STATUS: 'Koreksi status',
        MANUAL_ATTENDANCE: 'Input absen manual',
        BULK_IMPORT: 'Impor massal',
        CANCEL_LEAVE: 'Batalkan pengajuan',
        OVERRIDE_LIMIT: 'Setujui lewat batas',
        EXPORT_ATTENDANCE: 'Unduh laporan',
    };

    function entityLabel(entity: string): string {
        return entityLabels[entity] ?? entity.replaceAll('_', ' ');
    }

    function actionLabel(action: string): string {
        return actionLabels[action] ?? action.replaceAll('_', ' ');
    }

    function actionClass(action: string): string {
        const base =
            'inline-flex rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap';

        switch (action) {
            case 'CREATE':
                return `${base} border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300`;
            case 'UPDATE':
            case 'CORRECT_STATUS':
                return `${base} border-blue-300 bg-blue-50 text-blue-700 dark:border-blue-800/60 dark:bg-blue-950/50 dark:text-blue-300`;
            case 'SOFT_DELETE':
                return `${base} border-red-300 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300`;
            case 'RESET_PASSWORD':
            case 'UNLOCK_ACCOUNT':
            case 'OVERRIDE_LIMIT':
                return `${base} border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300`;
            case 'MANUAL_ATTENDANCE':
            case 'CANCEL_LEAVE':
            case 'BULK_IMPORT':
            case 'EXPORT_ATTENDANCE':
                return `${base} border-border bg-muted text-muted-foreground`;
            default:
                return `${base} border-border bg-muted text-muted-foreground`;
        }
    }
</script>

<AppHead title="Riwayat Audit Sistem" />

<div class="mx-auto flex w-full max-w-7xl flex-col gap-3 p-4 lg:p-5">
    <div>
        <h1 class="text-lg font-semibold tracking-tight text-foreground md:text-xl">
            Riwayat Audit Sistem
        </h1>
        <p class="mt-0.5 text-[11px] text-muted-foreground">
            Catatan terkunci dan diverifikasi otomatis. Setiap perubahan data dan
            tindakan HR terekam di sini.
        </p>
        <p class="mt-1 text-[11px] text-muted-foreground">
            Menampilkan {logs.length} catatan terbaru ·
            {logs.length - invalidCount - legacyCount} terverifikasi
            {#if legacyCount > 0}
                · {legacyCount} catatan lama
            {/if}
            {#if invalidCount > 0}
                <span class="font-medium text-red-700 dark:text-red-400">
                    · {invalidCount} tidak valid
                </span>
            {/if}
        </p>
    </div>

    <div class="flex flex-wrap items-center gap-2 rounded-lg border border-border bg-card p-3 shadow-xs">
        <select
            bind:value={filterEntity}
            aria-label="Filter entitas"
            class="h-8 rounded-md border border-input bg-background px-2 text-xs text-foreground"
        >
            <option value="">Semua Entitas</option>
            {#each availableEntities as ent (ent)}
                <option value={ent}>{entityLabel(ent)}</option>
            {/each}
        </select>
        <select
            bind:value={filterAction}
            aria-label="Filter aksi"
            class="h-8 rounded-md border border-input bg-background px-2 text-xs text-foreground"
        >
            <option value="">Semua Aksi</option>
            {#each availableActions as act (act)}
                <option value={act}>{actionLabel(act)}</option>
            {/each}
        </select>
        <Input
            type="date"
            bind:value={filterDateFrom}
            aria-label="Dari tanggal"
            class="h-8 w-36 border-input font-mono text-xs tabular-nums"
        />
        <Input
            type="date"
            bind:value={filterDateTo}
            aria-label="Sampai tanggal"
            class="h-8 w-36 border-input font-mono text-xs tabular-nums"
        />
        <Button
            size="sm"
            class="h-8 bg-primary px-3 text-xs text-primary-foreground hover:bg-primary/90"
            onclick={applyFilters}
        >
            Filter
        </Button>
        <Button
            size="sm"
            variant="outline"
            class="h-8 px-3 text-xs"
            onclick={resetFilters}
        >
            Reset
        </Button>
    </div>

    {#if logs.length === 0}
        <div
            class="rounded-xl border border-dashed border-border bg-card p-6 text-center"
        >
            <p class="text-sm font-medium text-foreground">Belum ada audit log</p>
            <p class="mt-0.5 text-[11px] text-muted-foreground">
                Perubahan data dan tindakan HR akan tercatat di sini.
            </p>
        </div>
    {:else}
        <div
            class="overflow-x-auto rounded-xl border border-border bg-card shadow-xs"
        >
            <table class="min-w-full text-[13px]">
                <thead
                    class="bg-muted text-[11px] uppercase tracking-wide text-muted-foreground"
                >
                    <tr>
                        <th class="px-2.5 py-2 text-left font-medium">Waktu</th>
                        <th class="px-2.5 py-2 text-left font-medium">Aktor</th>
                        <th class="px-2.5 py-2 text-left font-medium">Aksi</th>
                        <th class="px-2.5 py-2 text-left font-medium">Entitas</th>
                        <th class="px-2.5 py-2 text-left font-medium">Alasan</th>
                        <th class="px-2.5 py-2 text-left font-medium">Verifikasi</th>
                        <th class="px-2.5 py-2 text-right font-medium"></th>
                    </tr>
                </thead>
                <tbody>
                    {#each logs as log (log.id)}
                        {@const valid =
                            log.has_hash && log.hash_valid && log.chain_valid}
                        <tr class="border-t border-border align-top">
                            <td
                                class="whitespace-nowrap px-2.5 py-2 font-mono text-[11px] tabular-nums text-muted-foreground"
                            >
                                {formatDateTime(log.created_at)}
                            </td>
                            <td class="px-2.5 py-2">
                                {#if log.actor}
                                    <p class="font-medium text-foreground">
                                        {log.actor.name}
                                    </p>
                                    <p class="font-mono text-[10px] tabular-nums text-muted-foreground">
                                        {log.actor.nik}
                                    </p>
                                {:else}
                                    -
                                {/if}
                            </td>
                            <td class="px-2.5 py-2">
                                <span class={actionClass(log.action)}>
                                    {actionLabel(log.action)}
                                </span>
                            </td>
                            <td class="px-2.5 py-2">
                                <p class="font-medium text-foreground">
                                    {entityLabel(log.entity)}
                                </p>
                                <p class="font-mono text-[10px] tabular-nums text-muted-foreground">
                                    #{log.record_id}
                                </p>
                            </td>
                            <td
                                class="max-w-56 px-2.5 py-2 text-[12px] text-muted-foreground"
                            >
                                {log.reason ?? '-'}
                            </td>
                            <td class="px-2.5 py-2">
                                {#if !log.has_hash}
                                    <span
                                        class="inline-flex rounded border border-border bg-muted px-1.5 py-0.5 text-[11px] font-medium text-muted-foreground"
                                    >
                                        Catatan lama
                                    </span>
                                {:else}
                                    <span
                                        class="inline-flex rounded border px-1.5 py-0.5 text-[11px] font-medium {valid
                                            ? 'border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300'
                                            : 'border-red-300 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300'}"
                                    >
                                        {valid
                                            ? 'Terverifikasi'
                                            : 'Tidak valid'}
                                    </span>
                                    {#if log.row_hash}
                                        <p
                                            class="mt-0.5 max-w-36 truncate font-mono text-[10px] tabular-nums text-muted-foreground"
                                            title={log.row_hash}
                                        >
                                            {log.row_hash.slice(0, 16)}…
                                        </p>
                                    {/if}
                                {/if}
                            </td>
                            <td class="px-2.5 py-2 text-right">
                                <button
                                    type="button"
                                    class="min-h-9 rounded-md border border-border px-2 text-[11px] font-medium text-foreground hover:bg-muted"
                                    aria-expanded={openId === log.id}
                                    onclick={() => {
                                        openId =
                                            openId === log.id ? null : log.id;
                                    }}
                                >
                                    {openId === log.id ? 'Tutup' : 'Detail'}
                                </button>
                            </td>
                        </tr>

                        {#if openId === log.id}
                            <tr class="border-t border-border bg-muted/40">
                                <td colspan="7" class="p-3">
                                    <div class="grid gap-3 lg:grid-cols-2">
                                        <div>
                                            <p
                                                class="text-[10px] font-medium uppercase tracking-wide text-muted-foreground"
                                            >
                                                Nilai lama
                                            </p>
                                            <pre
                                                class="mt-1 max-h-64 overflow-auto rounded-md border border-border bg-card p-2 font-mono text-[11px] leading-snug text-foreground">{pretty(
                                                    log.old_values,
                                                )}</pre>
                                        </div>
                                        <div>
                                            <p
                                                class="text-[10px] font-medium uppercase tracking-wide text-muted-foreground"
                                            >
                                                Nilai baru
                                            </p>
                                            <pre
                                                class="mt-1 max-h-64 overflow-auto rounded-md border border-border bg-card p-2 font-mono text-[11px] leading-snug text-foreground">{pretty(
                                                    log.new_values,
                                                )}</pre>
                                        </div>
                                    </div>

                                    {#if log.reason}
                                        <p class="mt-2 text-[12px] text-foreground">
                                            <span class="font-medium">Alasan:</span>
                                            {log.reason}
                                        </p>
                                    {/if}

                                    <div
                                        class="mt-2 grid gap-2 font-mono text-[10px] tabular-nums text-muted-foreground lg:grid-cols-2"
                                    >
                                        <p class="break-all">
                                            Hash sebelumnya: {log.prev_hash ?? '-'}
                                        </p>
                                        <p class="break-all">
                                            Hash baris: {log.row_hash ?? '-'}
                                        </p>
                                    </div>

                                    {#if log.has_hash}
                                        <p class="mt-1 text-[10px] text-muted-foreground">
                                            Verifikasi baris:
                                            {log.hash_valid ? 'valid' : 'tidak valid'} ·
                                            Urutan catatan:
                                            {log.chain_valid ? 'valid' : 'tidak valid'}
                                        </p>
                                    {:else}
                                        <p class="mt-1 text-[10px] text-muted-foreground">
                                            Catatan lama sebelum verifikasi otomatis aktif.
                                        </p>
                                    {/if}

                                    {#if log.has_hash && !valid}
                                        <p
                                            class="mt-1 text-[11px] font-medium text-red-700 dark:text-red-400"
                                        >
                                            Verifikasi tidak cocok. Data audit mungkin
                                            berubah di luar aplikasi.
                                        </p>
                                    {/if}
                                </td>
                            </tr>
                        {/if}
                    {/each}
                </tbody>
            </table>
        </div>
    {/if}
</div>
