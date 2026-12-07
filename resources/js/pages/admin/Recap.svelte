<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Rekap Harian',
                href: '/admin/rekap-harian',
            },
        ],
    };
</script>

<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import { onDestroy } from 'svelte';
    import AttendanceDetailModal, {
        fetchRecapDetail,
        verificationLabel,
        type AttendanceDetailItem,
    } from '@/components/admin/AttendanceDetailModal.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import { Input } from '@/components/ui/input';

    type RecapRow = {
        user_id: number;
        nik: string;
        name: string;
        role: string;
        branch: string;
        shift: string;
        clock_in: string | null;
        clock_out: string | null;
        late_minutes: number;
        attendance_status: string;
        verification_status: string;
        flags: string[];
        source: string;
    };

    let {
        selectedDate,
        todayDate,
        dailyRecap,
    }: {
        selectedDate: string;
        todayDate: string;
        dailyRecap: RecapRow[];
    } = $props();

    let filterDate = $state('');
    let filterBranch = $state('');
    let filterRole = $state('');
    let filterStatus = $state('');
    let filterFlag = $state('');
    let filterSource = $state('');

    $effect(() => {
        if (!filterDate) filterDate = selectedDate;
    });

    const branches = $derived(
        Array.from(new Set(dailyRecap.map((r) => r.branch))).sort(),
    );

    const filteredRecap = $derived(
        dailyRecap.filter((r) => {
            if (filterBranch && r.branch !== filterBranch) return false;
            if (filterRole && r.role !== filterRole) return false;
            if (filterStatus && !r.attendance_status.includes(filterStatus))
                return false;
            if (filterFlag && !(r.flags ?? []).includes(filterFlag))
                return false;
            if (filterSource && r.source !== filterSource) return false;
            return true;
        }),
    );

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-medium border whitespace-nowrap';

    function statusBadgeClass(status: string): string {
        if (
            status === 'Hadir' ||
            status === 'AUTO_APPROVED' ||
            status === 'APPROVED'
        ) {
            return `${badgeBase} text-emerald-800 bg-emerald-50 border-emerald-200 dark:text-emerald-300 dark:bg-emerald-950/50 dark:border-emerald-800/60`;
        }
        if (
            status === 'Dinas Luar' ||
            status === 'MANUAL_HR' ||
            status === 'PARTIALLY_CANCELLED'
        ) {
            return `${badgeBase} text-primary bg-muted border-primary/25`;
        }
        if (status.startsWith('Alpa') || status === 'REJECTED') {
            return `${badgeBase} text-red-700 bg-red-50 border-red-200 dark:text-red-300 dark:bg-red-950/50 dark:border-red-800/60`;
        }
        if (
            status === 'Terlambat' ||
            status.startsWith('Belum Absen') ||
            status === 'PENDING_REVIEW'
        ) {
            return `${badgeBase} text-amber-800 bg-amber-50 border-amber-200 dark:text-amber-300 dark:bg-amber-950/50 dark:border-amber-800/60`;
        }
        return `${badgeBase} text-muted-foreground bg-muted border-border`;
    }

    function applyDateFilter() {
        if (filterDate && filterDate !== selectedDate) {
            router.get('/admin/rekap-harian', { date: filterDate });
        }
    }

    let detailItem = $state<AttendanceDetailItem | null>(null);
    let detailLoading = $state(false);
    let detailNotFound = $state<string | null>(null);
    let detailError = $state<string | null>(null);
    let detailSubject = $state<string | null>(null);
    let detailController: AbortController | null = null;

    function closeDetailModal() {
        detailController?.abort();
        detailController = null;
        detailLoading = false;
        detailItem = null;
        detailNotFound = null;
        detailError = null;
        detailSubject = null;
    }

    async function openRecapDetail(row: RecapRow) {
        detailController?.abort();
        const controller = new AbortController();
        detailController = controller;

        detailItem = null;
        detailNotFound = null;
        detailError = null;
        detailSubject = `${row.nik} — ${row.name} (${selectedDate})`;
        detailLoading = true;

        try {
            const result = await fetchRecapDetail(
                row.user_id,
                selectedDate,
                controller.signal,
            );
            if (controller.signal.aborted) return;

            if (result.status === 'found') {
                detailItem = result.item;
            } else if (result.status === 'not_found') {
                detailNotFound = result.message;
            } else {
                detailError = result.message;
            }
        } catch (err) {
            if ((err as { name?: string })?.name === 'AbortError') return;
            detailError = 'Gagal memuat detail absensi.';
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

<AppHead title="Rekap Harian" />

<div class="flex flex-1 flex-col gap-5 p-6 text-foreground">
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Rekap kehadiran harian
            </h1>
            <p class="mt-1.5 text-xs text-muted-foreground">
                Periode: <span class="tabular-nums">{selectedDate}</span> ·
                Menampilkan semua {filteredRecap.length} karyawan
            </p>
        </div>
        <Link
            href={`/admin/dashboard?date=${selectedDate}`}
            class="inline-flex h-10 items-center rounded-[10px] border border-border bg-card px-4 text-xs font-medium text-foreground transition-colors hover:border-primary/40"
        >
            Kembali ke dashboard
        </Link>
    </div>

    <section class="rounded-2xl border border-border bg-card">
        <div class="space-y-3 border-b border-border p-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <p class="text-xs font-medium text-foreground">Filter rekap</p>
                {#if filterBranch || filterRole || filterStatus || filterFlag || filterSource}
                    <button
                        type="button"
                        class="cursor-pointer text-xs font-medium text-primary underline-offset-2 hover:underline"
                        onclick={() => {
                            filterBranch = '';
                            filterRole = '';
                            filterStatus = '';
                            filterFlag = '';
                            filterSource = '';
                        }}
                    >
                        Reset filter
                    </button>
                {/if}
            </div>

            <div class="flex flex-wrap items-end gap-2.5">
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Tanggal rekap</span>
                    <Input
                        type="date"
                        bind:value={filterDate}
                        max={todayDate}
                        onchange={applyDateFilter}
                        class="h-9 w-40 rounded-[10px] bg-background text-xs tabular-nums"
                    />
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Cabang</span>
                    <select
                        bind:value={filterBranch}
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua cabang</option>
                        {#each branches as b (b)}
                            <option value={b}>{b}</option>
                        {/each}
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Peran</span>
                    <select
                        bind:value={filterRole}
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua peran</option>
                        <option value="EMPLOYEE_OFFICE">Staf Kantor</option>
                        <option value="EMPLOYEE_SALES">Tim Sales</option>
                        <option value="HR_ADMIN">HR Admin</option>
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Status</span>
                    <select
                        bind:value={filterStatus}
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua status</option>
                        <option value="Hadir">Hadir</option>
                        <option value="Terlambat">Terlambat</option>
                        <option value="Dinas Luar">Dinas Luar</option>
                        <option value="Belum Absen">Belum Absen</option>
                        <option value="Alpa">Alpa</option>
                        <option value="Cuti">Cuti</option>
                        <option value="Izin">Izin</option>
                        <option value="Sakit">Sakit</option>
                        <option value="Libur">Libur</option>
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Anomali</span>
                    <select
                        bind:value={filterFlag}
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua catatan anomali</option>
                        <option value="OUT_OF_RADIUS">Di luar radius</option>
                        <option value="UNCERTAIN_ACCURACY">Akurasi GPS meragukan</option>
                        <option value="LOW_ACCURACY">Sinyal GPS lemah</option>
                        <option value="SHARED_DEVICE">Perangkat dipakai bersama</option>
                        <option value="IMPOSSIBLE_TRAVEL">Perpindahan lokasi terlalu cepat</option>
                        <option value="REPEATED_COORDS">Titik GPS berulang</option>
                        <option value="CONSTANT_ACCURACY">Akurasi GPS selalu sama</option>
                        <option value="STALE_TIMESTAMP">Data GPS kedaluwarsa</option>
                        <option value="EARLY_LEAVE">Pulang lebih awal</option>
                        <option value="MISSED_CLOCK_OUT">Belum Clock-Out</option>
                        <option value="MISSED_VISIT_OUT">Belum Visit Out</option>
                        <option value="UNVERIFIED_OUTLET">Toko baru belum diverifikasi</option>
                        <option value="SHORT_DURATION">Kunjungan terlalu singkat</option>
                        <option value="OFFSITE_DUTY">Dinas luar</option>
                        <option value="OFF_DAY_ATTENDANCE">Hadir di hari libur</option>
                    </select>
                </label>
                <label class="flex flex-col gap-1 text-[11px] font-medium text-muted-foreground">
                    <span>Sumber</span>
                    <select
                        bind:value={filterSource}
                        aria-label="Filter sumber kehadiran"
                        class="h-9 rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
                    >
                        <option value="">Semua sumber</option>
                        <option value="APP">Aplikasi</option>
                        <option value="MANUAL_HR">Manual HR</option>
                    </select>
                </label>
            </div>
        </div>

        <div class="overflow-x-auto">
            <div class="border-b border-border px-4 py-3">
                <h2 class="text-base font-medium text-foreground">
                    Rekap kehadiran harian ({filteredRecap.length})
                </h2>
            </div>
            <table class="w-full text-left">
                <thead>
                    <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                        <th class="sticky left-0 bg-background px-3 font-medium">NIK / Nama</th>
                        <th class="px-3 font-medium">Cabang</th>
                        <th class="px-3 font-medium">Shift</th>
                        <th class="px-3 font-medium">Masuk</th>
                        <th class="px-3 font-medium">Pulang</th>
                        <th class="px-3 font-medium">Status</th>
                        <th class="px-3 font-medium">Verifikasi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border text-[13px] text-foreground">
                    {#each filteredRecap as row (row.user_id)}
                        <tr
                            class="group cursor-pointer transition-colors hover:bg-muted"
                            tabindex="0"
                            onclick={() => openRecapDetail(row)}
                            onkeydown={(e) => {
                                if (e.key === 'Enter' || e.key === ' ') {
                                    e.preventDefault();
                                    void openRecapDetail(row);
                                }
                            }}
                        >
                            <td class="sticky left-0 bg-card px-3 py-2.5 whitespace-nowrap transition-colors group-hover:bg-muted">
                                <span class="text-xs tabular-nums text-muted-foreground">
                                    {row.nik}
                                </span>
                                <span class="ml-1.5 font-medium text-foreground">
                                    {row.name}
                                </span>
                            </td>
                            <td class="px-2.5 py-1.5 text-xs text-muted-foreground">
                                {row.branch}
                            </td>
                            <td class="px-2.5 py-1.5 font-mono text-xs tabular-nums">
                                {row.shift}
                            </td>
                            <td class="px-2.5 py-1.5 font-mono tabular-nums">
                                {row.clock_in ?? '-'}
                            </td>
                            <td class="px-2.5 py-1.5 font-mono tabular-nums">
                                {row.clock_out ?? '-'}
                            </td>
                            <td class="px-2.5 py-1.5">
                                <span class={statusBadgeClass(row.attendance_status)}>
                                    {row.attendance_status}
                                </span>
                            </td>
                            <td class="px-2.5 py-1.5">
                                <span class={statusBadgeClass(row.verification_status)}>
                                    {verificationLabel(row.verification_status)}
                                </span>
                            </td>
                        </tr>
                    {:else}
                        <tr>
                            <td colspan="7" class="px-4 py-6 text-center text-xs text-muted-foreground">
                                Tidak ada karyawan yang cocok dengan filter.
                            </td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </div>

        {#if filteredRecap.length > 0}
            <div class="border-t border-border px-4 py-3 text-xs text-muted-foreground">
                <span class="tabular-nums">
                    Menampilkan semua {filteredRecap.length} karyawan
                </span>
            </div>
        {/if}
    </section>
</div>

<AttendanceDetailModal
    item={detailItem}
    readonly={true}
    loading={detailLoading}
    notFoundMessage={detailNotFound}
    errorMessage={detailError}
    subjectLabel={detailSubject}
    onClose={closeDetailModal}
/>
