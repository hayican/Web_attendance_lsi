<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Dashboard Rekap',
                href: '/admin/dashboard',
            },
        ],
    };
</script>

<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import Calendar from '@lucide/svelte/icons/calendar';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import Database from '@lucide/svelte/icons/database';
    import Download from '@lucide/svelte/icons/download';
    import FileCheck from '@lucide/svelte/icons/file-check';
    import History from '@lucide/svelte/icons/history';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import Store from '@lucide/svelte/icons/store';
    import X from '@lucide/svelte/icons/x';
    import AppHead from '@/components/AppHead.svelte';
    import VerificationMap from '@/components/VerificationMap.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken, requestFreshGps, type FreshGpsResult } from '@/lib/gpsClient';

    type QueueItem = {
        kind: 'attendance' | 'visit';
        id: number;
        phase: 'clock_in' | 'clock_out' | 'visit';
        user_id: number;
        nik: string;
        name: string;
        date: string;
        location_name: string;
        target_lat: number;
        target_lng: number;
        radius_m: number;
        user_lat: number | null;
        user_lng: number | null;
        accuracy_m: number | null;
        flags: string[];
        notes: string | null;
        photo_url: string | null;
        reference_photo_url: string | null;
        bulk_eligible: boolean;
        review_locked: boolean;
        visit_status?: 'IN_PROGRESS' | 'COMPLETED' | 'AUTO_CLOSED' | 'CANCELLED';
        default_out_time?: string | null;
        dinas_info?: {
            destination_location: string;
            scheduled_start_time: string | null;
            status: string;
        } | null;
        is_collective_leave_date?: boolean;
        shared_device_peers?: { nik: string; name: string; time: string | null }[];
    };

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
        visit_count: number;
        attendance_status: string;
        verification_status: string;
        flags: string[];
        source: string;
        rejected_log_id: number | null;
        rejected_phase: 'clock_in' | 'clock_out' | null;
    };

    type ActiveHoliday = {
        id: number;
        holiday_type: 'NATIONAL' | 'LOCAL' | 'COLLECTIVE_LEAVE';
        description: string;
        location_name: string;
    };

    type SalesVisitRow = {
        id: number;
        user_id?: number;
        nik: string;
        name: string;
        outlet_name: string;
        outlet_code: string;
        activity_category: string;
        visit_in: string | null;
        visit_out: string | null;
        duration_minutes: number | null;
        visit_status: string;
        verification_status: string;
        anomaly_flags: string[];
        notes: string | null;
    };

    type RecentManualEntry = {
        id: number;
        actor_nik: string;
        actor_name: string;
        entity: string;
        record_id: number;
        target_name: string;
        date: string;
        reason: string | null;
        created_at: string;
    };

    type DashboardProps = {
        selectedDate: string;
        todayDate: string;
        showSingleHrBanner: boolean;
        pendingLeaveCount: number;
        pendingNooCount: number;
        activeHolidays: ActiveHoliday[];
        dailyRecap: RecapRow[];
        salesVisits: SalesVisitRow[];
        pendingQueue: QueueItem[];
        queuePage: number;
        queueHasMore: boolean;
        employees: { id: number; nik: string; name: string; role: string }[];
        shifts: { id: number; code: string; name: string }[];
        recentManualEntries?: RecentManualEntry[];
        outlets?: { id: number; code: string; name: string }[];
        categories?: { id: number; name: string }[];
    };

    let {
        selectedDate,
        todayDate,
        showSingleHrBanner,
        pendingLeaveCount,
        pendingNooCount,
        activeHolidays,
        dailyRecap,
        salesVisits,
        pendingQueue,
        queuePage,
        queueHasMore,
        employees,
        shifts,
        recentManualEntries = [],
        outlets = [],
        categories = [],
    }: DashboardProps = $props();

    const currentUserId = $derived(page.props.auth.user?.id ?? 0);

    let filterDate = $state('');
    let filterBranch = $state('');
    let filterRole = $state('');
    let filterStatus = $state('');
    let filterFlag = $state('');
    let filterSource = $state('');

    let activeReview = $state<QueueItem | null>(null);
    let rejectReason = $state('');
    let manualOutTime = $state('');
    let selectedKeys = $state<string[]>([]);

    let manualUserId = $state<number | ''>('');
    let manualDate = $state('');
    let manualShiftId = $state<number | ''>('');
    let manualOutletId = $state<number | ''>('');
    let manualCategoryId = $state<number | ''>('');
    let manualIn = $state('08:00');
    let manualOut = $state('');
    let manualReason = $state('');

    let exportStart = $state('');
    let exportEnd = $state('');
    let includeUnverifiedSales = $state(false);
    let exportFormat = $state<'xlsx' | 'csv'>('xlsx');
    let correctTarget = $state<RecapRow | null>(null);
    let correctReason = $state('');
    let correctClockIn = $state('');
    let correctClockOut = $state('');
    let correctVisitTarget = $state<SalesVisitRow | null>(null);
    let correctVisitReason = $state('');
    let exportConfirm = $state<{ url: string; message: string } | null>(null);
    let exporting = $state<'office' | 'sales' | 'audit' | null>(null);
    let exportStatus = $state<string | null>(null);
    let gpsState = $state<FreshGpsResult | null>(null);
    let gpsLoading = $state(false);
    let feedback = $state<string | null>(null);
    let busy = $state(false);

    async function refreshAdminGps() {
        gpsLoading = true;
        try {
            gpsState = await requestFreshGps(100, { issueToken: false });
        } finally {
            gpsLoading = false;
        }
    }

    $effect(() => {
        if (!filterDate) {
            filterDate = selectedDate;
            manualDate = selectedDate;
            exportStart = selectedDate;
            exportEnd = selectedDate;
        }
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
            if (filterFlag && !r.flags.includes(filterFlag)) return false;
            if (filterSource && r.source !== filterSource) return false;
            return true;
        }),
    );

    const selectedManualUser = $derived(
        employees.find((e) => e.id === Number(manualUserId)) ?? null,
    );
    const isManualSales = $derived(
        selectedManualUser?.role === 'EMPLOYEE_SALES',
    );

    const filteredQueue = $derived(pendingQueue);

    const kpi = $derived({
        total: dailyRecap.length,
        hadir: dailyRecap.filter(
            (r) =>
                r.attendance_status === 'Hadir' ||
                r.attendance_status === 'Dinas Luar',
        ).length,
        terlambat: dailyRecap.filter((r) => r.attendance_status === 'Terlambat')
            .length,
        absen: dailyRecap.filter(
            (r) =>
                r.attendance_status.startsWith('Belum Absen') ||
                r.attendance_status.startsWith('Alpa'),
        ).length,
        review: pendingQueue.length,
    });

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

    function flagBadgeClass(flag: string): string {
        const critical = [
            'SHARED_DEVICE',
            'IMPOSSIBLE_TRAVEL',
            'REPEATED_COORDS',
            'CONSTANT_ACCURACY',
            'STALE_TIMESTAMP',
        ];
        if (critical.includes(flag)) {
            return `${badgeBase} text-rose-800 bg-rose-50 border-rose-300 dark:text-rose-300 dark:bg-rose-950/50 dark:border-rose-800/60`;
        }
        return `${badgeBase} text-amber-800 bg-amber-50 border-amber-300 dark:text-amber-300 dark:bg-amber-950/50 dark:border-amber-800/60`;
    }

    const flagLabels: Record<string, string> = {
        OUT_OF_RADIUS: 'Di luar radius',
        UNCERTAIN_ACCURACY: 'Akurasi GPS meragukan',
        LOW_ACCURACY: 'Sinyal GPS lemah',
        SHARED_DEVICE: 'Perangkat dipakai bersama',
        IMPOSSIBLE_TRAVEL: 'Perpindahan lokasi terlalu cepat',
        REPEATED_COORDS: 'Titik GPS berulang',
        CONSTANT_ACCURACY: 'Akurasi GPS selalu sama',
        STALE_TIMESTAMP: 'Data GPS kedaluwarsa',
        EARLY_LEAVE: 'Pulang lebih awal',
        LATE_PERMISSION: 'Izin masuk siang',
        MISSED_CLOCK_OUT: 'Belum Clock-Out',
        MISSED_VISIT_OUT: 'Belum Visit Out',
        OFFSITE_DUTY: 'Dinas luar',
        OFF_DAY_ATTENDANCE: 'Hadir di hari libur',
        UNVERIFIED_OUTLET: 'Toko baru belum diverifikasi',
        SHORT_DURATION: 'Kunjungan terlalu singkat',
    };

    const verificationLabels: Record<string, string> = {
        AUTO_APPROVED: 'Otomatis disetujui',
        APPROVED: 'Disetujui',
        PENDING_REVIEW: 'Perlu dicek',
        REJECTED: 'Ditolak',
    };

    const visitStatusLabels: Record<string, string> = {
        IN_PROGRESS: 'Sedang berkunjung',
        COMPLETED: 'Selesai',
        AUTO_CLOSED: 'Ditutup otomatis',
        CANCELLED: 'Dibatalkan',
    };

    const phaseLabels: Record<string, string> = {
        clock_in: 'Masuk',
        clock_out: 'Pulang',
        visit: 'Kunjungan',
    };

    const holidayTypeLabels: Record<string, string> = {
        NATIONAL: 'Nasional',
        LOCAL: 'Lokal',
        COLLECTIVE_LEAVE: 'Cuti Bersama',
    };

    function flagLabel(flag: string): string {
        return flagLabels[flag] ?? flag;
    }

    function verificationLabel(status: string): string {
        return verificationLabels[status] ?? status;
    }

    function visitStatusLabel(status: string): string {
        return visitStatusLabels[status] ?? status;
    }

    function phaseLabel(phase: string): string {
        return phaseLabels[phase] ?? phase;
    }

    function holidayTypeLabel(type: string): string {
        return holidayTypeLabels[type] ?? type;
    }

    function itemKey(item: QueueItem): string {
        return `${item.kind}:${item.id}:${item.phase}`;
    }

    function applyDateFilter() {
        if (filterDate && filterDate !== selectedDate) {
            router.get('/admin/dashboard', { date: filterDate });
        }
    }

    function openReviewModal(item: QueueItem) {
        activeReview = item;
        rejectReason = '';
        manualOutTime = item.default_out_time ?? '';
    }

    async function reviewOne(item: QueueItem, decision: 'APPROVED' | 'REJECTED') {
        if (decision === 'REJECTED' && !rejectReason.trim()) {
            feedback = 'Alasan penolakan wajib diisi.';
            return;
        }

        busy = true;
        feedback = null;

        try {
            const url =
                item.kind === 'attendance'
                    ? `/admin/attendance/${item.id}/review`
                    : `/admin/visits/${item.id}/review`;

            const payload: Record<string, string | null> = {
                phase: item.phase,
                decision,
                reject_reason:
                    decision === 'REJECTED' ? rejectReason.trim() : null,
            };

            if (
                decision === 'APPROVED' &&
                manualOutTime &&
                item.flags.includes('MISSED_CLOCK_OUT')
            ) {
                payload.clock_out_at = `${item.date} ${manualOutTime}:00`;
            }
            if (
                decision === 'APPROVED' &&
                manualOutTime &&
                item.flags.includes('MISSED_VISIT_OUT')
            ) {
                payload.visit_out_at = `${item.date} ${manualOutTime}:00`;
            }

            const res = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(payload),
            });

            if (!res.ok) {
                const err = (await res.json()) as { message?: string };
                feedback = err.message ?? 'Gagal memproses verifikasi.';
                return;
            }

            activeReview = null;
            router.reload();
        } finally {
            busy = false;
        }
    }

    async function runBulkApprove() {
        const items = filteredQueue
            .filter(
                (q) =>
                    selectedKeys.includes(itemKey(q)) &&
                    q.bulk_eligible &&
                    q.user_id !== currentUserId,
            )
            .map((q) => ({ kind: q.kind, id: q.id, phase: q.phase }));

        if (items.length === 0) return;

        busy = true;
        try {
            const res = await fetch('/admin/reviews/bulk-approve', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({ items }),
            });

            if (res.ok) {
                selectedKeys = [];
                router.reload();
            }
        } finally {
            busy = false;
        }
    }

    async function submitManual() {
        busy = true;
        feedback = null;
        try {
            const res = await fetch('/admin/attendance/manual', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify(
                    isManualSales
                        ? {
                              user_id: manualUserId,
                              work_date: manualDate,
                              outlet_location_id: manualOutletId || null,
                              visit_in_time: manualIn,
                              visit_out_time: manualOut || null,
                              activity_category_id: manualCategoryId || null,
                              reason: manualReason,
                          }
                        : {
                              user_id: manualUserId,
                              work_date: manualDate,
                              shift_id: manualShiftId || null,
                              clock_in_time: manualIn,
                              clock_out_time: manualOut || null,
                              reason: manualReason,
                          },
                ),
            });

            const data = (await res.json()) as { message?: string };
            if (!res.ok) {
                feedback = data.message ?? 'Input manual gagal.';
                return;
            }

            manualReason = '';
            router.reload();
        } finally {
            busy = false;
        }
    }

    async function saveResponse(res: Response) {
        if (!res.ok) {
            feedback = 'Unduhan gagal. Coba lagi.';
            return;
        }

        const disposition = res.headers.get('Content-Disposition') ?? '';
        const filename =
            /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(disposition)?.[1] ??
            `export.${exportFormat}`;
        const link = document.createElement('a');
        link.href = URL.createObjectURL(await res.blob());
        link.download = filename;
        link.click();
        URL.revokeObjectURL(link.href);
    }

    const exportLabels: Record<'office' | 'sales' | 'audit', string> = {
        office: 'Absensi Kantor',
        sales: 'Sales',
        audit: 'Audit',
    };

    function exportKind(path: string): 'office' | 'sales' | 'audit' {
        if (path.includes('sales-visits')) return 'sales';
        if (path.includes('audit')) return 'audit';
        return 'office';
    }

    async function exportFile(path: string) {
        const kind = exportKind(path);
        const label = exportLabels[kind];
        let url = `${path}?start_date=${exportStart}&end_date=${exportEnd}&format=${exportFormat}`;
        if (kind === 'sales' && includeUnverifiedSales) {
            url += '&include_unverified=1';
        }

        exporting = kind;
        exportStatus = `Menyiapkan ekspor ${label}…`;
        try {
            const res = await fetch(url, { credentials: 'same-origin' });
            if (res.status === 409) {
                const data = (await res.json()) as { message: string };
                exportConfirm = { url, message: data.message };
                exportStatus = null;
                return;
            }
            // Reuse this single response: re-requesting the URL would generate the file twice.
            await saveResponse(res);
            exportStatus = res.ok ? `Ekspor ${label} selesai diunduh.` : null;
        } catch {
            feedback = 'Ekspor gagal. Periksa koneksi lalu coba lagi.';
            exportStatus = null;
        } finally {
            exporting = null;
        }
    }

    async function confirmExport() {
        if (!exportConfirm) return;
        const targetUrl = `${exportConfirm.url}&confirm_pending=1`;
        const kind = exportKind(targetUrl);
        const label = exportLabels[kind];
        exportConfirm = null;
        busy = true;
        exporting = kind;
        exportStatus = `Menyiapkan ekspor ${label}…`;
        try {
            const res = await fetch(targetUrl, { credentials: 'same-origin' });
            await saveResponse(res);
            exportStatus = res.ok ? `Ekspor ${label} selesai diunduh.` : null;
        } finally {
            busy = false;
            exporting = null;
        }
    }

    async function submitCorrection() {
        if (!correctTarget || !correctTarget.rejected_log_id || !correctTarget.rejected_phase) return;
        if (correctReason.trim().length < 3) {
            feedback = 'Alasan koreksi status minimal 3 karakter.';
            return;
        }
        busy = true;
        feedback = null;
        try {
            const res = await fetch(`/admin/attendance/${correctTarget.rejected_log_id}/correct`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    phase: correctTarget.rejected_phase,
                    reason: correctReason.trim(),
                    ...(correctClockIn ? { clock_in_time: correctClockIn } : {}),
                    ...(correctClockOut ? { clock_out_time: correctClockOut } : {}),
                }),
            });
            const data = (await res.json()) as { message?: string };
            if (!res.ok) {
                feedback = data.message ?? 'Koreksi status gagal.';
                return;
            }
            correctTarget = null;
            correctReason = '';
            correctClockIn = '';
            correctClockOut = '';
            router.reload();
        } finally {
            busy = false;
        }
    }

    async function submitVisitCorrection() {
        if (!correctVisitTarget) return;
        if (correctVisitReason.trim().length < 3) {
            feedback = 'Alasan koreksi kunjungan minimal 3 karakter.';
            return;
        }
        busy = true;
        feedback = null;
        try {
            const res = await fetch(`/admin/visits/${correctVisitTarget.id}/correct`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    reason: correctVisitReason.trim(),
                }),
            });
            const data = (await res.json()) as { message?: string };
            if (!res.ok) {
                feedback = data.message ?? 'Koreksi kunjungan gagal.';
                return;
            }
            correctVisitTarget = null;
            correctVisitReason = '';
            router.reload();
        } finally {
            busy = false;
        }
    }
</script>

<AppHead title="Dashboard HR Admin" />

<div class="flex-1 space-y-5 p-6 text-foreground">
    {#if showSingleHrBanner}
        <div
            class="flex items-center gap-2.5 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
        >
            <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
            <span>
                Perhatian: Baru terdapat 1 HR Admin aktif. Segera tambahkan
                minimal 1 HR Admin kedua agar saling verifikasi tetap berjalan.
            </span>
        </div>
    {/if}

    {#if activeHolidays.length > 0}
        <div class="flex flex-wrap items-center justify-between gap-2 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200">
            <div class="flex flex-wrap items-center gap-2">
                <Calendar class="size-4 shrink-0 text-amber-700 dark:text-amber-400" strokeWidth={1.5} />
                <span class="font-medium">Hari libur / cuti bersama ({selectedDate}):</span>
                {#each activeHolidays as h (h.id)}
                    <span class="inline-flex items-center gap-1.5 rounded-full border border-amber-200 bg-card px-2.5 py-0.5 text-[11px] font-medium text-amber-900 dark:border-amber-800/60 dark:text-amber-200">
                        <span class="text-[11px] text-amber-700 dark:text-amber-400">{holidayTypeLabel(h.holiday_type)}</span>
                        {h.description} ({h.location_name})
                    </span>
                {/each}
            </div>
            <Link href="/admin/master-data" class="text-xs font-medium text-primary underline-offset-2 hover:underline">
                Kelola hari libur
            </Link>
        </div>
    {/if}

    <!-- Clean Page Header -->
    <div class="flex flex-wrap items-end justify-between gap-4">
        <div>
            <h1 class="text-2xl leading-8 font-medium text-foreground">
                Dashboard kehadiran HR
            </h1>
            <div class="mt-1.5 flex flex-wrap items-center gap-2 text-xs text-muted-foreground">
                <span class="tabular-nums">Periode: {selectedDate}</span>
                <span class="inline-flex items-center gap-1.5 rounded-full border border-border bg-card px-2.5 py-0.5 text-xs text-foreground">
                    <MapPin class="size-3.5 text-primary" strokeWidth={1.5} />
                    {#if gpsLoading}
                        Mengambil GPS…
                    {:else if gpsState?.lat !== null && gpsState?.lng !== null && gpsState}
                        <span class="tabular-nums">
                            {gpsState.lat.toFixed(5)}, {gpsState.lng.toFixed(5)} (±{Math.round(gpsState.accuracyM ?? 0)} m)
                        </span>
                    {:else}
                        {gpsState?.message ?? 'GPS belum aktif'}
                    {/if}
                    <button
                        type="button"
                        title="Muat ulang GPS"
                        class="ml-0.5 cursor-pointer text-muted-foreground transition-colors hover:text-primary"
                        disabled={gpsLoading}
                        onclick={refreshAdminGps}
                    >
                        <RefreshCw class="size-3.5 {gpsLoading ? 'animate-spin' : ''}" strokeWidth={1.5} />
                    </button>
                </span>
            </div>
        </div>

        <Link
            href="/admin/absen-saya"
            class="inline-flex h-10 items-center gap-2 rounded-[10px] bg-primary px-4 text-xs font-medium text-white transition-colors hover:bg-[#4E2E17]"
        >
            <MapPin class="size-4" strokeWidth={1.5} />
            Absen saya
        </Link>
    </div>

    <!-- Export Panel -->
    <div class="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-border bg-card p-4">
        <div class="flex flex-wrap items-center gap-2">
            <span class="text-xs font-medium text-foreground">Ekspor laporan</span>
            <Input
                type="date"
                bind:value={exportStart}
                class="h-9 w-36 rounded-[10px] bg-background text-xs tabular-nums"
            />
            <span class="text-xs text-muted-foreground">–</span>
            <Input
                type="date"
                bind:value={exportEnd}
                class="h-9 w-36 rounded-[10px] bg-background text-xs tabular-nums"
            />
            <select
                bind:value={exportFormat}
                aria-label="Format ekspor"
                class="h-9 cursor-pointer rounded-[10px] border border-input bg-background px-2.5 text-xs text-foreground"
            >
                <option value="xlsx">Excel (.xlsx)</option>
                <option value="csv">CSV (.csv)</option>
            </select>
            <label class="ml-1 flex cursor-pointer items-center gap-1.5 text-xs text-muted-foreground">
                <input type="checkbox" bind:checked={includeUnverifiedSales} class="rounded border-input" />
                <span>Sertakan sales perlu cek / ditolak</span>
            </label>
        </div>

        <div class="flex flex-wrap items-center gap-2">
            <Button
                size="sm"
                disabled={busy || exporting !== null}
                aria-busy={exporting === 'office'}
                class="h-9 cursor-pointer rounded-[10px] bg-primary px-3 text-xs font-medium text-white hover:bg-[#4E2E17] disabled:cursor-wait"
                onclick={() => exportFile('/admin/exports/office-attendance')}
            >
                {#if exporting === 'office'}
                    <RefreshCw class="mr-1.5 size-3.5 animate-spin" strokeWidth={1.5} />
                {:else}
                    <Download class="mr-1.5 size-3.5" strokeWidth={1.5} />
                {/if}
                Kantor
            </Button>
            <Button
                size="sm"
                variant="outline"
                disabled={busy || exporting !== null}
                aria-busy={exporting === 'sales'}
                class="h-9 cursor-pointer rounded-[10px] px-3 text-xs font-medium disabled:cursor-wait"
                onclick={() => exportFile('/admin/exports/sales-visits')}
            >
                {#if exporting === 'sales'}
                    <RefreshCw class="mr-1.5 size-3.5 animate-spin" strokeWidth={1.5} />
                {:else}
                    <Download class="mr-1.5 size-3.5" strokeWidth={1.5} />
                {/if}
                Sales
            </Button>
            <Button
                size="sm"
                variant="outline"
                disabled={busy || exporting !== null}
                aria-busy={exporting === 'audit'}
                class="h-9 cursor-pointer rounded-[10px] px-3 text-xs font-medium disabled:cursor-wait"
                onclick={() => exportFile('/admin/exports/audit')}
            >
                {#if exporting === 'audit'}
                    <RefreshCw class="mr-1.5 size-3.5 animate-spin" strokeWidth={1.5} />
                {:else}
                    <Download class="mr-1.5 size-3.5" strokeWidth={1.5} />
                {/if}
                Audit
            </Button>
        </div>

        {#if exportStatus}
            <p
                class="w-full text-[11px] font-medium text-muted-foreground"
                role="status"
                aria-live="polite"
            >
                {exportStatus}
            </p>
        {/if}
    </div>

    <!-- Quick Links & Operational Queue Strip -->
    <div class="grid grid-cols-2 gap-3 md:grid-cols-4">
        <Link
            href="/admin/leaves"
            class="flex items-center justify-between rounded-2xl border border-border bg-card px-4 py-3 text-xs transition-colors hover:border-primary/40"
        >
            <span class="flex items-center gap-2.5 font-medium text-foreground">
                <CalendarCheck class="size-4 text-primary" strokeWidth={1.5} />
                Persetujuan cuti/izin
            </span>
            <span
                class="rounded-full px-2 py-0.5 text-xs font-medium tabular-nums {pendingLeaveCount > 0
                    ? 'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300'
                    : 'bg-muted text-muted-foreground'}"
            >
                {pendingLeaveCount}
            </span>
        </Link>
        <Link
            href="/admin/master-data"
            class="flex items-center justify-between rounded-2xl border border-border bg-card px-4 py-3 text-xs transition-colors hover:border-primary/40"
        >
            <span class="flex items-center gap-2.5 font-medium text-foreground">
                <Store class="size-4 text-primary" strokeWidth={1.5} />
                Data master &amp; toko
            </span>
            <span
                class="rounded-full px-2 py-0.5 text-xs font-medium tabular-nums {pendingNooCount > 0
                    ? 'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300'
                    : 'bg-muted text-muted-foreground'}"
            >
                {pendingNooCount} baru
            </span>
        </Link>
        <Link
            href="/admin/export-mapping"
            class="flex items-center justify-between rounded-2xl border border-border bg-card px-4 py-3 text-xs transition-colors hover:border-primary/40"
        >
            <span class="flex items-center gap-2.5 font-medium text-foreground">
                <FileCheck class="size-4 text-primary" strokeWidth={1.5} />
                Mapping Kode Ekspor
            </span>
            <Database class="size-4 text-muted-foreground" strokeWidth={1.5} />
        </Link>
        <Link
            href="/admin/audit-logs"
            class="flex items-center justify-between rounded-2xl border border-border bg-card px-4 py-3 text-xs transition-colors hover:border-primary/40"
        >
            <span class="flex items-center gap-2.5 font-medium text-foreground">
                <History class="size-4 text-primary" strokeWidth={1.5} />
                Riwayat audit
            </span>
            <span class="text-xs text-muted-foreground">Terverifikasi</span>
        </Link>
    </div>

    {#if feedback}
        <div
            class="rounded-2xl border border-red-200 bg-red-50 px-4 py-3 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            {feedback}
        </div>
    {/if}

    <!-- 5 KPI Cards + Proportion Bar -->
    <div class="space-y-3">
        <div class="grid grid-cols-2 gap-3 md:grid-cols-5">
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Total aktif</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-foreground">
                    {kpi.total}
                </p>
            </div>
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Hadir</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-success">
                    {kpi.hadir}
                </p>
            </div>
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Terlambat</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-amber-700 dark:text-amber-400">
                    {kpi.terlambat}
                </p>
            </div>
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Belum / alpa</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-danger">
                    {kpi.absen}
                </p>
            </div>
            <div class="rounded-2xl border border-border bg-card p-4">
                <p class="text-xs text-muted-foreground">Antrean review</p>
                <p class="mt-2 text-2xl leading-none font-medium tabular-nums text-primary">
                    {kpi.review}
                </p>
            </div>
        </div>

        {#if kpi.total > 0}
            {@const pctHadir = Math.round((kpi.hadir / kpi.total) * 100)}
            {@const pctTelat = Math.round((kpi.terlambat / kpi.total) * 100)}
            {@const pctAbsen = Math.round((kpi.absen / kpi.total) * 100)}
            <div class="rounded-2xl border border-border bg-card p-4">
                <div class="flex flex-wrap items-center justify-between gap-2 text-xs">
                    <span class="font-medium text-foreground">Proporsi kehadiran hari ini</span>
                    <div class="flex flex-wrap items-center gap-4 text-muted-foreground tabular-nums">
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-success"></span>
                            Hadir {pctHadir}%
                        </span>
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-warning"></span>
                            Terlambat {pctTelat}%
                        </span>
                        <span class="flex items-center gap-1.5">
                            <span class="size-2 rounded-full bg-danger"></span>
                            Belum / alpa {pctAbsen}%
                        </span>
                    </div>
                </div>
                <div class="mt-3 flex h-2.5 w-full overflow-hidden rounded-full bg-muted">
                    {#if pctHadir > 0}
                        <div class="h-full bg-success" style={`width: ${pctHadir}%`}></div>
                    {/if}
                    {#if pctTelat > 0}
                        <div class="h-full bg-warning" style={`width: ${pctTelat}%`}></div>
                    {/if}
                    {#if pctAbsen > 0}
                        <div class="h-full bg-danger" style={`width: ${pctAbsen}%`}></div>
                    {/if}
                </div>
            </div>
        {/if}
    </div>

    <!-- Antrean Review & Bulk Approve Bar -->
    <section class="rounded-2xl border border-border bg-card p-4">
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-base font-medium text-foreground">
                Antrean review ({filteredQueue.length})
            </h2>
            {#if selectedKeys.length > 0}
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-9 cursor-pointer rounded-[10px] bg-success px-3.5 text-xs font-medium text-white hover:bg-emerald-700"
                    onclick={runBulkApprove}
                >
                    Setujui terpilih ({selectedKeys.length})
                </Button>
            {/if}
        </div>

        {#if filteredQueue.length === 0}
            <p class="py-3 text-xs text-muted-foreground">
                Tidak ada item menunggu tinjauan.
            </p>
        {:else}
            <div class="space-y-2">
                {#each filteredQueue as item (itemKey(item))}
                    {@const isSelf = item.user_id === currentUserId}
                    <div
                        class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-border px-3.5 py-2.5"
                    >
                        <div class="flex items-center gap-2.5">
                            <input
                                type="checkbox"
                                disabled={!item.bulk_eligible || isSelf}
                                checked={selectedKeys.includes(itemKey(item))}
                                aria-label="Pilih {item.name}"
                                onchange={(e) => {
                                    const checked = (
                                        e.currentTarget as HTMLInputElement
                                    ).checked;
                                    const k = itemKey(item);
                                    selectedKeys = checked
                                        ? [...selectedKeys, k]
                                        : selectedKeys.filter((x) => x !== k);
                                }}
                            />
                            <div>
                                <p class="text-[13px] font-medium text-foreground">
                                    <span class="text-xs tabular-nums text-muted-foreground">
                                        {item.nik}
                                    </span>
                                    {item.name}
                                    <span class="ml-1 text-xs tabular-nums text-muted-foreground">
                                        ({item.date})
                                    </span>
                                </p>
                                <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                    <span class="text-xs text-muted-foreground">
                                        {item.location_name}
                                    </span>
                                    {#each item.flags as fl (fl)}
                                        <span class={flagBadgeClass(fl)}>
                                            {flagLabel(fl)}
                                        </span>
                                    {/each}
                                </div>
                            </div>
                        </div>

                        <Button
                            size="sm"
                            variant="outline"
                            class="h-8 cursor-pointer rounded-[10px] px-3 text-xs"
                            onclick={() => openReviewModal(item)}
                        >
                            Tinjau
                        </Button>
                    </div>
                {/each}
            </div>
        {/if}

        {#if queuePage > 1 || queueHasMore}
            <div class="mt-3 flex items-center justify-end gap-2">
                {#if queuePage > 1}
                    <Button
                        size="sm"
                        variant="outline"
                        class="h-8 cursor-pointer rounded-[10px] text-xs"
                        onclick={() =>
                            router.get('/admin/dashboard', {
                                date: selectedDate,
                                queue_page: queuePage - 1,
                            })}
                    >
                        Halaman sebelumnya
                    </Button>
                {/if}
                {#if queueHasMore}
                    <Button
                        size="sm"
                        variant="outline"
                        class="h-8 cursor-pointer rounded-[10px] text-xs"
                        onclick={() =>
                            router.get('/admin/dashboard', {
                                date: selectedDate,
                                queue_page: queuePage + 1,
                            })}
                    >
                        Halaman berikutnya
                    </Button>
                {/if}
            </div>
        {/if}
    </section>

    <!-- Filter + rekap (satu kartu) -->
    <section class="rounded-2xl border border-border bg-card">
        <div class="space-y-3 border-b border-border p-4">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div>
                <p class="text-xs font-medium text-foreground">Filter rekap harian</p>
                <p class="text-[11px] text-muted-foreground">
                    Mengubah tanggal otomatis memuat ulang rekap kehadiran dan kunjungan hari tersebut.
                </p>
            </div>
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
                    onchange={applyDateFilter}
                    class="h-9 w-40 rounded-[10px] bg-background text-xs tabular-nums {!filterDate
                        ? 'border-red-300'
                        : ''}"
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
                    <option value="OFFSITE_DUTY">Dinas luar</option>
                    <option value="OFF_DAY_ATTENDANCE">Hadir di hari libur</option>
                    <option value="UNVERIFIED_OUTLET">Toko baru belum diverifikasi</option>
                    <option value="SHORT_DURATION">Kunjungan terlalu singkat</option>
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

        {#if !filterDate}
            <p class="text-xs font-medium text-red-700 dark:text-red-400">
                Tanggal rekap tidak boleh kosong. Pilih tanggal untuk memuat data.
            </p>
        {/if}
        </div>

        <div class="overflow-x-auto">
            <!-- Compact Daily Recap Table -->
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
                        {#each filteredRecap.slice(0, 15) as row (row.user_id)}
                            <tr class="hover:bg-background/60">
                                <td class="sticky left-0 bg-card px-3 py-2.5 whitespace-nowrap">
                                    <span class="text-xs tabular-nums text-muted-foreground">
                                        {row.nik}
                                    </span>
                                    <span class="ml-1.5 font-medium text-foreground">
                                        {row.name}
                                    </span>
                                    {#if row.source === 'MANUAL_HR'}
                                        <span class="{badgeBase} ml-1.5 border-primary/25 bg-muted text-primary">
                                            Input manual HR
                                        </span>
                                    {/if}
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
                                    <div class="flex flex-wrap items-center gap-1.5">
                                        <span class={statusBadgeClass(row.verification_status)}>
                                            {verificationLabel(row.verification_status)}
                                        </span>
                                        {#if row.rejected_log_id !== null && row.user_id !== currentUserId}
                                            <Button
                                                size="sm"
                                                variant="outline"
                                                class="h-6 border-amber-300 px-2 text-[11px] text-amber-800 hover:bg-amber-50 dark:border-amber-800/60 dark:text-amber-300 dark:hover:bg-amber-950/50"
                                                onclick={() => {
                                                    correctTarget = row;
                                                    correctReason = '';
                                                    correctClockIn = '';
                                                    correctClockOut = '';
                                                }}
                                            >
                                                Koreksi
                                            </Button>
                                        {/if}
                                    </div>
                                </td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
            {#if filteredRecap.length > 15}
                <div class="border-t border-border px-4 py-3 text-xs text-muted-foreground">
                    Menampilkan 15 dari {filteredRecap.length} karyawan.
                    <Link
                        href={`/admin/rekap-harian?date=${selectedDate}`}
                        class="ml-1 font-medium text-primary underline-offset-2 hover:underline"
                    >
                        Lihat selengkapnya di Rekap Harian
                    </Link>
                </div>
            {/if}
        </div>
    </section>

            <!-- Rincian Kunjungan Toko Sales -->
            <section class="overflow-x-auto rounded-2xl border border-border bg-card">
                <div class="border-b border-border px-4 py-3">
                    <h2 class="text-base font-medium text-foreground">
                        Rincian kunjungan toko sales ({salesVisits.length})
                    </h2>
                </div>
                {#if salesVisits.length === 0}
                    <p class="px-4 py-4 text-xs text-muted-foreground">
                        Belum ada kunjungan toko pada tanggal {selectedDate}.
                    </p>
                {:else}
                    <table class="w-full text-left">
                        <thead>
                            <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                                <th class="px-3 font-medium">Sales</th>
                                <th class="px-3 font-medium">Toko</th>
                                <th class="px-3 font-medium">Waktu (In - Out)</th>
                                <th class="px-3 font-medium">Durasi</th>
                                <th class="px-3 font-medium">Aktivitas</th>
                                <th class="px-3 font-medium">Status</th>
                                <th class="px-3 font-medium">Catatan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border text-[13px] text-foreground">
                            {#each salesVisits as v (v.id)}
                                <tr class="hover:bg-background/60">
                                    <td class="px-3 py-2.5 whitespace-nowrap">
                                        <span class="text-xs tabular-nums text-muted-foreground">{v.nik}</span>
                                        <span class="ml-1.5 font-medium">{v.name}</span>
                                    </td>
                                    <td class="px-3 py-2.5 text-xs">
                                        <span class="tabular-nums text-muted-foreground">{v.outlet_code}</span>
                                        {v.outlet_name}
                                    </td>
                                    <td class="px-3 py-2.5 text-xs tabular-nums">
                                        {v.visit_in ?? '-'} – {v.visit_out ?? '-'}
                                    </td>
                                    <td class="px-3 py-2.5 text-xs tabular-nums">
                                        {v.duration_minutes !== null ? `${v.duration_minutes} mnt` : '-'}
                                    </td>
                                    <td class="px-3 py-2.5 text-xs">{v.activity_category}</td>
                                    <td class="px-3 py-2.5">
                                        <div class="flex flex-wrap items-center gap-1.5">
                                            <span class={statusBadgeClass(v.verification_status)}>
                                                {visitStatusLabel(v.visit_status)}, {verificationLabel(v.verification_status)}
                                            </span>
                                            {#each v.anomaly_flags as fl (fl)}
                                                <span class={flagBadgeClass(fl)}>{flagLabel(fl)}</span>
                                            {/each}
                                            {#if v.verification_status === 'REJECTED' && (v.user_id ?? 0) !== currentUserId}
                                                <Button
                                                    size="sm"
                                                    variant="outline"
                                                    class="h-6 border-amber-300 px-2 text-[11px] text-amber-800 hover:bg-amber-50 dark:border-amber-800/60 dark:text-amber-300 dark:hover:bg-amber-950/50"
                                                    onclick={() => {
                                                        correctVisitTarget = v;
                                                        correctVisitReason = '';
                                                    }}
                                                >
                                                    Koreksi
                                                </Button>
                                            {/if}
                                        </div>
                                    </td>
                                    <td class="max-w-xs truncate px-2.5 py-1.5 text-xs text-muted-foreground">
                                        {v.notes ?? '-'}
                                    </td>
                                </tr>
                            {/each}
                        </tbody>
                    </table>
                {/if}
            </section>

            <!-- Input Absen Manual Darurat HR -->
            <section class="rounded-2xl border border-border bg-card p-4">
                <h2 class="mb-3 text-base font-medium text-foreground">
                    Input absen manual darurat (HR, 7 hari terakhir)
                </h2>
                <div class="grid gap-2 md:grid-cols-6">
                    <select
                        bind:value={manualUserId}
                        class="h-9 rounded-md border border-input bg-background px-2 text-xs text-foreground"
                    >
                        <option value="">Pilih Karyawan</option>
                        {#each employees as emp (emp.id)}
                            <option value={emp.id}>
                                {emp.nik} - {emp.name}
                            </option>
                        {/each}
                    </select>
                    <Input
                        type="date"
                        bind:value={manualDate}
                        max={todayDate}
                        class="h-9 border-input font-mono text-xs"
                    />
                    {#if isManualSales}
                        <select
                            bind:value={manualOutletId}
                            aria-label="Pilih Outlet"
                            class="h-9 rounded-md border border-input bg-background px-2 text-xs text-foreground"
                        >
                            <option value="">Pilih Outlet</option>
                            {#each outlets as outlet (outlet.id)}
                                <option value={outlet.id}>
                                    {outlet.code} - {outlet.name}
                                </option>
                            {/each}
                        </select>
                    {:else}
                        <select
                            bind:value={manualShiftId}
                            class="h-9 rounded-md border border-input bg-background px-2 text-xs text-foreground"
                        >
                            <option value="">Shift</option>
                            {#each shifts as sh (sh.id)}
                                <option value={sh.id}>{sh.code}</option>
                            {/each}
                        </select>
                    {/if}
                    <Input
                        type="time"
                        bind:value={manualIn}
                        class="h-9 border-input font-mono text-xs"
                    />
                    <Input
                        type="time"
                        bind:value={manualOut}
                        class="h-9 border-input font-mono text-xs"
                    />
                    <Button
                        disabled={busy}
                        class="h-9 bg-primary text-xs text-primary-foreground hover:bg-[#4E2E17]"
                        onclick={submitManual}
                    >
                        Simpan Manual
                    </Button>
                </div>
                {#if isManualSales}
                    <div class="mt-2">
                        <select
                            bind:value={manualCategoryId}
                            aria-label="Kategori Aktivitas"
                            class="h-9 w-full rounded-md border border-input bg-background px-2 text-xs text-foreground md:w-72"
                        >
                            <option value="">Kategori Aktivitas (opsional jika jam keluar kosong)</option>
                            {#each categories as cat (cat.id)}
                                <option value={cat.id}>{cat.name}</option>
                            {/each}
                        </select>
                    </div>
                {/if}
                <Input
                    bind:value={manualReason}
                    placeholder="Tulis alasan input manual (min. 10 karakter)"
                    class="mt-2 h-9 border-input text-xs"
                />
            </section>

            {#if recentManualEntries.length > 0}
                <section class="overflow-x-auto rounded-2xl border border-border bg-card">
                    <div class="border-b border-border px-4 py-3">
                        <h2 class="text-base font-medium text-foreground">
                            Input manual HR (7 hari terakhir) ({recentManualEntries.length})
                        </h2>
                    </div>
                    <table class="w-full text-left">
                        <thead>
                            <tr class="h-10 bg-background text-xs font-medium text-muted-foreground">
                                <th class="px-3 font-medium">Tanggal</th>
                                <th class="px-3 font-medium">Penginput HR</th>
                                <th class="px-3 font-medium">Target</th>
                                <th class="px-3 font-medium">Entitas</th>
                                <th class="px-3 font-medium">Alasan</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-border text-xs text-foreground">
                            {#each recentManualEntries as entry (entry.id)}
                                <tr class="hover:bg-muted/40">
                                    <td class="whitespace-nowrap px-2.5 py-1.5 font-mono text-[11px] tabular-nums text-muted-foreground">
                                        {entry.date}
                                    </td>
                                    <td class="whitespace-nowrap px-2.5 py-1.5">
                                        <span class="font-mono text-[11px] tabular-nums text-muted-foreground">{entry.actor_nik}</span>
                                        <span class="ml-1 font-medium">{entry.actor_name}</span>
                                    </td>
                                    <td class="whitespace-nowrap px-2.5 py-1.5 font-medium">
                                        {entry.target_name}
                                    </td>
                                    <td class="whitespace-nowrap px-2.5 py-1.5 font-mono text-[11px] tabular-nums text-muted-foreground">
                                        {entry.entity} #{entry.record_id}
                                    </td>
                                    <td class="max-w-sm truncate px-2.5 py-1.5 text-muted-foreground">
                                        {entry.reason ?? '-'}
                                    </td>
                                </tr>
                            {/each}
                        </tbody>
                    </table>
                </section>
            {/if}
        </div>

<!-- Verification Review Modal (max-w-5xl, 2-column desktop) -->
{#if activeReview}
    {@const isSelfReview = activeReview.user_id === currentUserId}
    {@const isMissed =
        activeReview.flags.includes('MISSED_CLOCK_OUT') ||
        activeReview.flags.includes('MISSED_VISIT_OUT')}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="max-h-[90vh] w-full max-w-5xl overflow-y-auto rounded-2xl border border-border bg-card p-5 shadow-lg">
            <div class="mb-3 flex items-center justify-between border-b border-border pb-2">
                <div>
                    <h3 class="text-sm font-semibold text-foreground">
                        Verifikasi: <span class="font-mono tabular-nums">{activeReview.nik}</span>
                        {activeReview.name}
                    </h3>
                    <p class="text-xs text-muted-foreground">
                        {activeReview.location_name} ({activeReview.date})
                    </p>
                </div>
                <button
                    type="button"
                    aria-label="Tutup modal"
                    onclick={() => {
                        activeReview = null;
                    }}
                >
                    <X class="size-4 text-muted-foreground" />
                </button>
            </div>

            <div class="grid gap-4 md:grid-cols-2">
                <!-- Left Panel: Side-by-side Photos & Metadata -->
                <div class="space-y-3">
                    <div class="grid grid-cols-2 gap-2">
                        <div class="rounded-md border border-border bg-muted/40 p-1.5">
                            <p class="mb-1 text-[11px] font-medium text-muted-foreground">
                                Foto Referensi
                            </p>
                            {#if activeReview.reference_photo_url}
                                <img
                                    src={activeReview.reference_photo_url}
                                    alt="Foto referensi"
                                    class="h-44 w-full rounded object-cover"
                                />
                            {:else}
                                <div class="flex h-44 items-center justify-center text-xs text-muted-foreground">
                                    Belum ada foto profil
                                </div>
                            {/if}
                        </div>
                        <div class="rounded-md border border-border bg-muted/40 p-1.5">
                            <p class="mb-1 text-[11px] font-medium text-muted-foreground">
                                Foto Bukti ({phaseLabel(activeReview.phase)})
                            </p>
                            {#if activeReview.photo_url}
                                <img
                                    src={activeReview.photo_url}
                                    alt="Foto bukti"
                                    class="h-44 w-full rounded object-cover"
                                />
                            {:else}
                                <div class="flex h-44 items-center justify-center text-xs text-muted-foreground">
                                    Tanpa foto
                                </div>
                            {/if}
                        </div>
                    </div>

                    <div class="rounded-md border border-border bg-muted/40 p-2.5 text-xs">
                        <p class="font-mono tabular-nums text-foreground">
                            Akurasi: {activeReview.accuracy_m ?? '-'}m | Radius: {activeReview.radius_m}m
                        </p>
                        <p class="mt-1 text-foreground">
                            Catatan: {activeReview.notes ?? '-'}
                        </p>
                        <div class="mt-1.5 flex flex-wrap gap-1">
                            {#each activeReview.flags as fl (fl)}
                                <span class={flagBadgeClass(fl)}>{flagLabel(fl)}</span>
                            {/each}
                        </div>
                    </div>

                    {#if activeReview.is_collective_leave_date && activeReview.flags.includes('OFF_DAY_ATTENDANCE')}
                        <div class="rounded-xl border border-primary/25 bg-background px-3 py-2.5 text-xs text-primary">
                            Kehadiran Cuti Bersama: saldo cuti dikembalikan (+1 hari) atau bebas potong gaji.
                        </div>
                    {/if}

                    {#if activeReview.dinas_info}
                        <div class="rounded-xl border border-primary/25 bg-background p-3 text-xs text-foreground">
                            <p class="font-medium text-primary">Info Dinas Luar ({verificationLabel(activeReview.dinas_info.status)})</p>
                            <p class="mt-0.5 text-muted-foreground">Tujuan: {activeReview.dinas_info.destination_location}</p>
                            <p class="mt-0.5 text-xs tabular-nums text-muted-foreground">
                                Jam mulai terjadwal: {activeReview.dinas_info.scheduled_start_time ?? '-'}
                            </p>
                        </div>
                    {/if}

                    {#if activeReview.shared_device_peers && activeReview.shared_device_peers.length > 0}
                        <div class="rounded-md border border-rose-300 bg-rose-50 p-2.5 text-xs text-rose-900 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-200">
                            <p class="font-semibold">Akun lain di perangkat yang sama</p>
                            <ul class="mt-1 list-disc space-y-0.5 pl-4 font-mono text-[11px] tabular-nums">
                                {#each activeReview.shared_device_peers as peer (`${peer.nik}-${peer.time ?? ''}`)}
                                    <li>
                                        {peer.nik} - {peer.name} ({peer.time ?? '-'})
                                    </li>
                                {/each}
                            </ul>
                        </div>
                    {/if}

                    {#if isMissed}
                        <div>
                            <label class="text-xs font-medium text-foreground">
                                Jam Pulang / Selesai (opsional ubah default)
                                <Input
                                    type="time"
                                    bind:value={manualOutTime}
                                    class="mt-1 h-8 border-input font-mono text-xs"
                                />
                            </label>
                        </div>
                    {/if}

                    <div>
                        <label class="text-xs font-medium text-foreground">
                            Alasan Penolakan (wajib jika ditolak)
                            <textarea
                                bind:value={rejectReason}
                                rows="2"
                                class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                                placeholder="Tulis alasan penolakan..."
                            ></textarea>
                        </label>
                    </div>
                </div>

                <!-- Right Panel: Leaflet Map -->
                <div>
                    {#key `${activeReview.kind}-${activeReview.id}-${activeReview.phase}-${activeReview.target_lat}-${activeReview.target_lng}-${activeReview.user_lat ?? 'null'}-${activeReview.user_lng ?? 'null'}`}
                        <VerificationMap
                            targetLat={activeReview.target_lat}
                            targetLng={activeReview.target_lng}
                            radiusM={activeReview.radius_m}
                            userLat={activeReview.user_lat}
                            userLng={activeReview.user_lng}
                            accuracyM={activeReview.accuracy_m}
                            label={activeReview.location_name}
                        />
                    {/key}
                </div>
            </div>

            <div class="mt-4 flex flex-wrap items-center justify-end gap-2 border-t border-border pt-3">
                {#if isSelfReview}
                    <span class="mr-auto text-xs text-red-700 dark:text-red-400">
                        Dilarang menyetujui atau menolak absensi milik sendiri.
                    </span>
                {:else if activeReview.review_locked}
                    <span class="mr-auto text-xs text-amber-700 dark:text-amber-400">
                        {activeReview.kind === 'visit'
                            ? 'Kunjungan masih berlangsung. Tunggu Visit Out sebelum diverifikasi.'
                            : 'Menunggu persetujuan Dinas Luar sebelum absensi ini dapat diverifikasi.'}
                    </span>
                {/if}
                <Button
                    size="sm"
                    disabled={busy || isSelfReview || activeReview.review_locked}
                    class="h-8 bg-green-700 px-3 text-xs text-white hover:bg-green-800"
                    onclick={() =>
                        activeReview && reviewOne(activeReview, 'APPROVED')}
                >
                    Setujui
                </Button>
                <Button
                    size="sm"
                    disabled={busy || isSelfReview || activeReview.review_locked}
                    class="h-8 bg-red-700 px-3 text-xs text-white hover:bg-red-800"
                    onclick={() =>
                        activeReview && reviewOne(activeReview, 'REJECTED')}
                >
                    Tolak
                </Button>
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 px-3 text-xs"
                    onclick={() => {
                        activeReview = null;
                    }}
                >
                    Tutup
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Modal Koreksi Status REJECTED -> APPROVED -->
{#if correctTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-base font-medium text-foreground">
                Ubah status jadi disetujui
            </h3>
            <p class="mt-1 text-xs text-muted-foreground">
                <span class="tabular-nums">{correctTarget.nik}</span> {correctTarget.name},
                fase <span class="font-medium text-foreground">{phaseLabel(correctTarget.rejected_phase ?? '')}</span> ({selectedDate})
            </p>
            <div class="mt-3 grid grid-cols-2 gap-2">
                <label class="text-xs font-medium text-foreground">
                    Jam Masuk (opsional)
                    <Input
                        type="time"
                        bind:value={correctClockIn}
                        class="mt-1 h-8 border-input font-mono text-xs"
                    />
                </label>
                <label class="text-xs font-medium text-foreground">
                    Jam Pulang (opsional)
                    <Input
                        type="time"
                        bind:value={correctClockOut}
                        class="mt-1 h-8 border-input font-mono text-xs"
                    />
                </label>
            </div>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Koreksi (wajib dicatat ke Audit Log)
                <textarea
                    bind:value={correctReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Contoh: Karyawan sudah menunjukkan bukti foto/izin..."
                ></textarea>
            </label>
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 px-3 text-xs"
                    onclick={() => {
                        correctTarget = null;
                        correctReason = '';
                        correctClockIn = '';
                        correctClockOut = '';
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={submitCorrection}
                >
                    Simpan Koreksi
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Modal Koreksi Kunjungan Sales REJECTED -> APPROVED -->
{#if correctVisitTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-md rounded-2xl border border-border bg-card p-5 shadow-lg">
            <h3 class="text-base font-medium text-foreground">
                Ubah status kunjungan jadi disetujui
            </h3>
            <p class="mt-1 text-xs text-muted-foreground">
                <span class="tabular-nums">{correctVisitTarget.nik}</span> {correctVisitTarget.name},
                {correctVisitTarget.outlet_name} ({selectedDate})
            </p>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Koreksi (wajib dicatat ke Audit Log)
                <textarea
                    bind:value={correctVisitReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Contoh: Kunjungan valid berdasarkan bukti lapangan..."
                ></textarea>
            </label>
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 px-3 text-xs"
                    onclick={() => {
                        correctVisitTarget = null;
                        correctVisitReason = '';
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={submitVisitCorrection}
                >
                    Simpan Koreksi
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Export Warning Confirmation Modal -->
{#if exportConfirm}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg">
            <div class="flex items-start gap-2.5">
                <AlertTriangle class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" />
                <div>
                    <h3 class="text-sm font-semibold text-foreground">
                        Konfirmasi Ekspor Data
                    </h3>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {exportConfirm.message}
                    </p>
                </div>
            </div>
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 px-3 text-xs"
                    onclick={() => {
                        exportConfirm = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={confirmExport}
                >
                    {#if busy}
                        <RefreshCw class="mr-1.5 size-3.5 animate-spin" strokeWidth={1.5} />
                        Mengunduh…
                    {:else}
                        Tetap Export
                    {/if}
                </Button>
            </div>
        </div>
    </div>
{/if}
