<script module lang="ts">
    export const layout = {
        breadcrumbs: [
            {
                title: 'Persetujuan Cuti/Izin',
                href: '/admin/leaves',
            },
        ],
    };
</script>

<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import CalendarX from '@lucide/svelte/icons/calendar-x';
    import Check from '@lucide/svelte/icons/check';
    import FileText from '@lucide/svelte/icons/file-text';
    import RotateCcw from '@lucide/svelte/icons/rotate-ccw';
    import Search from '@lucide/svelte/icons/search';
    import X from '@lucide/svelte/icons/x';
    import RowActionMenu, { type RowActionItem } from '@/components/admin/RowActionMenu.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import InfoTooltip from '@/components/InfoTooltip.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { readXsrfToken } from '@/lib/gpsClient';
    import { getStatusHint } from '@/lib/statusHints';

    type LeaveDayItem = {
        id: number;
        leave_date: string;
        day_value: string | number;
        status: string;
    };

    type LeaveItem = {
        id: number;
        user_id: number;
        type: string;
        start_date: string;
        end_date: string;
        total_days: string | number;
        reason: string;
        status: string;
        attachment_url?: string | null;
        attachment_urls?: string[];
        reject_reason?: string | null;
        hr_conflict_warning?: boolean;
        monthly_limit_warning?: boolean;
        is_backdate?: boolean;
        backdate_label?: string | null;
        backdate_day_status?: string | null;
        rejected_attendance_dates?: string[];
        rejected_attendance_warning?: boolean;
        user: {
            id: number;
            nik: string;
            name: string;
            office_location?: { name: string } | null;
        };
        days?: LeaveDayItem[];
        reviewer?: { id: number; name: string } | null;
    };

    type AttendanceRequestType = 'BOTH' | 'CLOCK_OUT' | 'CLOCK_IN';

    type AdminAttendanceRequestItem = {
        id: number;
        user_id: number;
        work_date: string;
        request_type: AttendanceRequestType;
        clock_in_time: string | null;
        clock_out_time: string | null;
        reason: string;
        status: string;
        reject_reason: string | null;
        reviewed_at: string | null;
        attachment_url: string | null;
        attachment_urls?: string[];
        reviewer?: { id?: number; name: string } | null;
        user: {
            id: number;
            nik: string;
            name: string;
            office_location?: { name: string } | null;
        };
    };

    let {
        requests,
        attendanceRequests = [],
        todayDate = '',
    }: {
        requests: LeaveItem[];
        attendanceRequests?: AdminAttendanceRequestItem[];
        todayDate?: string;
    } = $props();

    const resolvedTodayDate = $derived(
        todayDate ? todayDate.slice(0, 10) : '',
    );

    const currentUserId = $derived(page.props.auth.user?.id ?? 0);

    let activeTab = $state<'cuti' | 'absensi'>(
        new URL(page.url, 'http://localhost').searchParams.get('tab') ===
            'absensi'
            ? 'absensi'
            : 'cuti',
    );
    let search = $state('');
    let filterStatus = $state('');
    let filterType = $state('');
    let attSearch = $state('');
    let attFilterStatus = $state('');
    let busy = $state(false);
    let feedback = $state<string | null>(null);

    let attRejectTarget = $state<AdminAttendanceRequestItem | null>(null);
    let attRejectError = $state<string | null>(null);
    let attRejectReason = $state('');

    let overrideTarget = $state<{ id: number; message: string } | null>(null);
    let overrideError = $state<string | null>(null);
    let rejectTarget = $state<LeaveItem | null>(null);
    let rejectError = $state<string | null>(null);
    let rejectReason = $state('');
    let cancelTarget = $state<LeaveItem | null>(null);
    let cancelError = $state<string | null>(null);
    let cancelDayIds = $state<number[]>([]);
    let cancelReason = $state('');

    const badgeBase =
        'inline-flex items-center gap-1 rounded px-1.5 py-0.5 text-[11px] font-medium border whitespace-nowrap';

    function attachmentLinksOf(item: {
        attachment_url?: string | null;
        attachment_urls?: string[];
    }): string[] {
        if (item.attachment_urls && item.attachment_urls.length > 0) {
            return item.attachment_urls;
        }
        return item.attachment_url ? [item.attachment_url] : [];
    }

    const filteredRequests = $derived(
        requests.filter((r) => {
            if (filterStatus && r.status !== filterStatus) return false;
            if (filterType && r.type !== filterType) return false;
            if (search.trim()) {
                const q = search.trim().toLowerCase();
                const hit =
                    r.user.nik.toLowerCase().includes(q) ||
                    r.user.name.toLowerCase().includes(q);
                if (!hit) return false;
            }
            return true;
        }),
    );

    const activeLeaveFilterCount = $derived(
        [
            search.trim() !== '',
            filterStatus !== '',
            filterType !== '',
        ].filter(Boolean).length,
    );

    const activeAttFilterCount = $derived(
        [
            attSearch.trim() !== '',
            attFilterStatus !== '',
        ].filter(Boolean).length,
    );

    const summary = $derived({
        pending: requests.filter((r) => r.status === 'PENDING').length,
        approved: requests.filter((r) => r.status === 'APPROVED').length,
        partial: requests.filter((r) => r.status === 'PARTIALLY_CANCELLED')
            .length,
    });

    const filteredAttendanceRequests = $derived(
        attendanceRequests.filter((r) => {
            if (attFilterStatus && r.status !== attFilterStatus) return false;
            if (attSearch.trim()) {
                const q = attSearch.trim().toLowerCase();
                const hit =
                    r.user.nik.toLowerCase().includes(q) ||
                    r.user.name.toLowerCase().includes(q);
                if (!hit) return false;
            }
            return true;
        }),
    );

    const attSummary = $derived({
        pending: attendanceRequests.filter((r) => r.status === 'PENDING')
            .length,
        approved: attendanceRequests.filter((r) => r.status === 'APPROVED')
            .length,
        rejected: attendanceRequests.filter((r) => r.status === 'REJECTED')
            .length,
    });

    function attendanceTypeLabel(type: AttendanceRequestType): string {
        switch (type) {
            case 'CLOCK_IN':
                return 'Clock-In';
            case 'CLOCK_OUT':
                return 'Clock-Out';
            case 'BOTH':
                return 'Clock-In & Out';
            default:
                return type;
        }
    }

    function formatDate(value: string): string {
        return value.slice(0, 10);
    }

    const statusLabels: Record<string, string> = {
        PENDING: 'Menunggu',
        APPROVED: 'Disetujui',
        PARTIALLY_CANCELLED: 'Sebagian dibatalkan',
        REJECTED: 'Ditolak',
        CANCELLED: 'Dibatalkan',
    };

    const typeLabels: Record<string, string> = {
        CUTI: 'Cuti',
        IZIN: 'Izin',
        SAKIT: 'Sakit',
    };

    function statusLabel(status: string): string {
        return statusLabels[status] ?? status;
    }

    function typeLabel(type: string): string {
        return typeLabels[type] ?? type;
    }

    function statusBadgeClass(status: string): string {
        if (status === 'APPROVED') {
            return `${badgeBase} border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300`;
        }
        if (status === 'PENDING') {
            return `${badgeBase} border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300`;
        }
        if (status === 'REJECTED') {
            return `${badgeBase} border-red-300 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300`;
        }
        if (status === 'PARTIALLY_CANCELLED') {
            return `${badgeBase} border-blue-300 bg-blue-50 text-blue-700 dark:border-blue-800/60 dark:bg-blue-950/50 dark:text-blue-300`;
        }
        return `${badgeBase} border-border bg-muted text-muted-foreground`;
    }

    function typeBadgeClass(type: string): string {
        if (type === 'SAKIT') {
            return `${badgeBase} border-rose-300 bg-rose-50 text-rose-800 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300`;
        }
        return `${badgeBase} border-border bg-muted text-muted-foreground`;
    }

    function extractError(
        data: { message?: string; errors?: Record<string, string[]> },
        fallback: string,
    ): string {
        const firstErr = data.errors
            ? Object.values(data.errors).flat()[0]
            : undefined;
        return firstErr ?? data.message ?? fallback;
    }

    async function approve(id: number, override = false) {
        busy = true;
        if (override) {
            overrideError = null;
        } else {
            feedback = null;
        }
        try {
            const res = await fetch(`/admin/leaves/${id}/approve`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({ override_monthly_limit: override }),
            });

            const data = (await res.json().catch(() => ({}))) as {
                requires_override_confirmation?: boolean;
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (res.status === 409 && data.requires_override_confirmation) {
                overrideError = null;
                overrideTarget = {
                    id,
                    message:
                        data.message ??
                        'Cuti 2 hari/bulan sudah terpakai. Tetap setujui pengajuan ini?',
                };
                return;
            }

            if (!res.ok) {
                const errMsg = extractError(data, 'Gagal menyetujui pengajuan.');
                if (override) {
                    overrideError = errMsg;
                } else {
                    feedback = errMsg;
                }
                return;
            }

            overrideTarget = null;
            overrideError = null;
            router.reload();
        } catch {
            const errMsg = 'Koneksi bermasalah. Gagal menyetujui pengajuan.';
            if (override) {
                overrideError = errMsg;
            } else {
                feedback = errMsg;
            }
        } finally {
            busy = false;
        }
    }

    async function submitReject() {
        if (!rejectTarget) return;
        if (rejectReason.trim().length < 3) {
            rejectError = 'Alasan penolakan minimal 3 karakter.';
            return;
        }

        busy = true;
        rejectError = null;
        try {
            const res = await fetch(`/admin/leaves/${rejectTarget.id}/reject`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({ reject_reason: rejectReason.trim() }),
            });

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                rejectError = extractError(data, 'Gagal menolak pengajuan.');
                return;
            }

            rejectTarget = null;
            rejectError = null;
            rejectReason = '';
            router.reload();
        } catch {
            rejectError = 'Koneksi bermasalah. Gagal menolak pengajuan.';
        } finally {
            busy = false;
        }
    }

    function buildLeaveActions(req: LeaveItem): RowActionItem[] {
        if (
            (req.status === 'APPROVED' || req.status === 'PARTIALLY_CANCELLED') &&
            req.days &&
            req.days.some((d) => d.status === 'APPROVED')
        ) {
            return [
                {
                    label: 'Batalkan Tanggal',
                    icon: CalendarX,
                    variant: 'warning',
                    disabled: busy,
                    onclick: () => openCancelModal(req),
                },
            ];
        }
        return [];
    }

    function openCancelModal(item: LeaveItem) {
        cancelTarget = item;
        cancelError = null;
        cancelDayIds = [];
        cancelReason = '';
        feedback = null;
    }

    async function submitPartialCancel() {
        if (!cancelTarget) return;
        if (cancelDayIds.length === 0) {
            cancelError = 'Pilih minimal 1 tanggal yang ingin dibatalkan.';
            return;
        }
        if (cancelReason.trim().length < 3) {
            cancelError = 'Alasan pembatalan minimal 3 karakter.';
            return;
        }

        busy = true;
        cancelError = null;
        try {
            const res = await fetch(
                `/admin/leaves/${cancelTarget.id}/partial-cancel`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({
                        day_ids: cancelDayIds,
                        cancel_reason: cancelReason.trim(),
                    }),
                },
            );

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                cancelError = extractError(data, 'Gagal membatalkan tanggal cuti.');
                return;
            }

            cancelTarget = null;
            cancelError = null;
            cancelDayIds = [];
            cancelReason = '';
            router.reload();
        } catch {
            cancelError = 'Koneksi bermasalah. Gagal membatalkan tanggal cuti.';
        } finally {
            busy = false;
        }
    }

    async function approveAttendanceRequest(id: number) {
        busy = true;
        feedback = null;
        try {
            const res = await fetch(
                `/admin/attendance-requests/${id}/approve`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                },
            );

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                feedback = extractError(
                    data,
                    'Gagal menyetujui pengajuan absensi.',
                );
                return;
            }

            router.reload();
        } catch {
            feedback = 'Koneksi bermasalah. Gagal menyetujui pengajuan absensi.';
        } finally {
            busy = false;
        }
    }

    async function submitAttendanceReject() {
        if (!attRejectTarget) return;
        if (attRejectReason.trim().length < 5) {
            attRejectError = 'Alasan penolakan minimal 5 karakter.';
            return;
        }

        busy = true;
        attRejectError = null;
        try {
            const res = await fetch(
                `/admin/attendance-requests/${attRejectTarget.id}/reject`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({
                        reject_reason: attRejectReason.trim(),
                    }),
                },
            );

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                attRejectError = extractError(
                    data,
                    'Gagal menolak pengajuan absensi.',
                );
                return;
            }

            attRejectTarget = null;
            attRejectError = null;
            attRejectReason = '';
            router.reload();
        } catch {
            attRejectError =
                'Koneksi bermasalah. Gagal menolak pengajuan absensi.';
        } finally {
            busy = false;
        }
    }
</script>

<AppHead title="Persetujuan Cuti & Izin" />

<div class="space-y-4 p-4 text-foreground lg:p-5">
    <div
        class="flex flex-wrap items-center justify-between gap-3 rounded-xl bg-primary p-4 text-white shadow-sm"
    >
        <div>
            <h1
                class="text-lg font-semibold tracking-tight text-white md:text-xl"
            >
                Persetujuan Cuti, Izin &amp; Absensi
            </h1>
            <p class="text-xs text-white/80">
                Verifikasi pengajuan cuti/izin, pembatalan parsial HR, dan pengajuan absensi
            </p>
        </div>
    </div>

    <div
        class="inline-flex rounded-lg border border-border bg-muted p-1"
        role="tablist"
        aria-label="Jenis persetujuan"
    >
        <button
            type="button"
            role="tab"
            aria-selected={activeTab === 'cuti'}
            class="inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-md px-3 text-xs font-medium transition-colors {activeTab ===
            'cuti'
                ? 'bg-background text-foreground shadow-xs'
                : 'text-muted-foreground hover:text-foreground'}"
            onclick={() => {
                activeTab = 'cuti';
                feedback = null;
            }}
        >
            Cuti / Izin / Sakit
            {#if summary.pending > 0}
                <span
                    class="rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums text-amber-800 dark:bg-amber-950 dark:text-amber-300"
                >
                    {summary.pending}
                </span>
            {/if}
        </button>
        <button
            type="button"
            role="tab"
            aria-selected={activeTab === 'absensi'}
            class="inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-md px-3 text-xs font-medium transition-colors {activeTab ===
            'absensi'
                ? 'bg-background text-foreground shadow-xs'
                : 'text-muted-foreground hover:text-foreground'}"
            onclick={() => {
                activeTab = 'absensi';
                feedback = null;
            }}
        >
            Pengajuan Absensi
            {#if attSummary.pending > 0}
                <span
                    class="rounded-full bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold tabular-nums text-amber-800 dark:bg-amber-950 dark:text-amber-300"
                >
                    {attSummary.pending}
                </span>
            {/if}
        </button>
    </div>

            {#if feedback}
                <div
                    class="rounded-md border border-red-300 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {feedback}
                </div>
            {/if}

            {#if activeTab === 'cuti'}

            <div class="grid grid-cols-3 gap-3">
                <div
                    class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
                >
                    <p class="text-xs text-muted-foreground">Menunggu Persetujuan</p>
                    <p
                        class="mt-1 font-mono text-xl font-semibold text-amber-800 tabular-nums dark:text-amber-300"
                    >
                        {summary.pending}
                    </p>
                </div>
                <div
                    class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
                >
                    <p class="text-xs text-muted-foreground">Disetujui</p>
                    <p
                        class="mt-1 font-mono text-xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-400"
                    >
                        {summary.approved}
                    </p>
                </div>
                <div
                    class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
                >
                    <p class="text-xs text-muted-foreground">Sebagian Dibatalkan</p>
                    <p
                        class="mt-1 font-mono text-xl font-semibold text-blue-700 tabular-nums dark:text-blue-400"
                    >
                        {summary.partial}
                    </p>
                </div>
            </div>

            <div
                class="flex flex-wrap items-center gap-2 rounded-2xl border border-border bg-card p-3"
            >
                <div class="relative min-w-48 flex-1">
                    <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        bind:value={search}
                        placeholder="Cari NIK atau nama…"
                        class="h-8 rounded-lg border-input bg-background pl-8 text-xs text-foreground"
                    />
                </div>

                <select
                    bind:value={filterStatus}
                    aria-label="Filter status pengajuan"
                    class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                >
                    <option value="">Semua Status</option>
                    <option value="PENDING">Menunggu</option>
                    <option value="APPROVED">Disetujui</option>
                    <option value="PARTIALLY_CANCELLED">
                        Sebagian dibatalkan
                    </option>
                </select>
                <select
                    bind:value={filterType}
                    aria-label="Filter jenis pengajuan"
                    class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                >
                    <option value="">Semua Jenis</option>
                    <option value="CUTI">Cuti</option>
                    <option value="IZIN">Izin</option>
                    <option value="SAKIT">Sakit</option>
                </select>

                <div class="ml-auto flex items-center">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={activeLeaveFilterCount === 0}
                        class="h-8 cursor-pointer rounded-lg px-2.5 text-xs disabled:cursor-not-allowed disabled:opacity-45"
                        onclick={() => {
                            search = '';
                            filterStatus = '';
                            filterType = '';
                        }}
                    >
                        <RotateCcw class="mr-1 size-3" />
                        Reset Filter
                    </Button>
                </div>
            </div>

            <section
                class="overflow-x-auto rounded-lg border border-border bg-card shadow-xs"
            >
                <div class="border-b border-border px-3 py-2.5">
                    <h2 class="text-sm font-semibold text-foreground">
                        Daftar Pengajuan ({filteredRequests.length})
                    </h2>
                </div>

                {#if filteredRequests.length === 0}
                    <p class="p-4 text-xs text-muted-foreground">
                        Tidak ada pengajuan yang sesuai filter.
                    </p>
                {:else}
                    <table class="w-full text-left">
                        <thead>
                            <tr
                                class="h-8 bg-muted text-[11px] tracking-wide text-muted-foreground uppercase"
                            >
                                <th class="px-2.5">Karyawan</th>
                                <th class="px-2.5">Jenis</th>
                                <th class="px-2.5">Tanggal &amp; Durasi</th>
                                <th class="px-2.5">Alasan &amp; Bukti</th>
                                <th class="px-2.5">Status</th>
                                <th class="px-2.5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody
                            class="divide-y divide-border text-[13px] text-foreground"
                        >
                            {#each filteredRequests as req (req.id)}
                                {@const isSelf = req.user_id === currentUserId}
                                {@const leaveStatusHint = getStatusHint(req.status)}
                                <tr class="align-top hover:bg-muted/40">
                                    <td class="px-2.5 py-2 whitespace-nowrap">
                                        <span
                                            class="font-mono text-xs tabular-nums text-muted-foreground"
                                        >
                                            {req.user.nik}
                                        </span>
                                        <span
                                            class="ml-1 font-medium text-foreground"
                                        >
                                            {req.user.name}
                                        </span>
                                        {#if req.user.office_location}
                                            <p class="text-[11px] text-muted-foreground">
                                                {req.user.office_location.name}
                                            </p>
                                        {/if}
                                    </td>
                                    <td class="px-2.5 py-2">
                                        <span class={typeBadgeClass(req.type)}>
                                            {typeLabel(req.type)}
                                        </span>
                                        {#if req.hr_conflict_warning}
                                            <div class="mt-1 flex max-w-60 items-start gap-1 rounded bg-amber-50 px-1.5 py-1 text-[11px] leading-snug text-amber-800 dark:bg-amber-950/50 dark:text-amber-300">
                                                <span>
                                                    HR Admin yang masuk kerja kurang dari 2 orang pada tanggal ini.
                                                </span>
                                                <InfoTooltip
                                                    text="Peringatan operasional: sistem mendeteksi HR Admin yang bertugas pada tanggal ini kurang dari 2 orang. Pengajuan tetap dapat disetujui, namun pastikan ada HR lain untuk memantau persetujuan."
                                                    label="Info peringatan jumlah HR Admin"
                                                />
                                            </div>
                                        {/if}
                                    </td>
                                    <td
                                        class="px-2.5 py-2 font-mono text-xs whitespace-nowrap tabular-nums"
                                    >
                                        <div>
                                            {formatDate(req.start_date)} s/d
                                            {formatDate(req.end_date)}
                                        </div>
                                        <div class="text-[11px] text-muted-foreground">
                                            {req.total_days} hari kerja
                                        </div>
                                        {#if req.backdate_label}
                                            <div class="mt-1 flex flex-wrap items-center gap-1">
                                                <span
                                                    class="{badgeBase} border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
                                                >
                                                    {req.backdate_label}
                                                </span>
                                                {#if req.backdate_day_status}
                                                    <span
                                                        class="{badgeBase} border-rose-300 bg-rose-50 text-rose-700 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300"
                                                    >
                                                        Hari itu: {req.backdate_day_status}
                                                    </span>
                                                {/if}
                                            </div>
                                        {/if}
                                        {#if req.rejected_attendance_warning}
                                            <p
                                                class="mt-1 max-w-56 rounded bg-rose-50 px-1.5 py-1 text-[11px] leading-snug text-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                            >
                                                Ada absen/kunjungan REJECTED pada tanggal ini
                                            </p>
                                        {/if}
                                        {#if req.monthly_limit_warning}
                                            <p
                                                class="mt-1 max-w-56 rounded bg-amber-50 px-1.5 py-1 text-[11px] leading-snug text-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                            >
                                                CUTI &gt; 2 hari/bulan
                                            </p>
                                        {/if}
                                    </td>
                                    <td class="max-w-xs px-2.5 py-2 text-xs">
                                        <p class="text-foreground">{req.reason}</p>
                                        {#if attachmentLinksOf(req).length > 0}
                                            <div class="mt-1 flex flex-wrap gap-2">
                                                {#each attachmentLinksOf(req) as url, idx (url)}
                                                    <a
                                                        href={url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        class="inline-flex items-center gap-1 text-[11px] font-medium text-primary hover:underline"
                                                    >
                                                        <FileText class="size-3" />
                                                        {attachmentLinksOf(req).length > 1
                                                            ? `Lampiran ${idx + 1}`
                                                            : 'Lihat Lampiran'}
                                                    </a>
                                                {/each}
                                            </div>
                                        {/if}
                                    </td>
                                    <td class="px-2.5 py-2">
                                        <span
                                            class={statusBadgeClass(req.status)}
                                        >
                                            <span>{statusLabel(req.status)}</span>
                                            {#if leaveStatusHint}
                                                <InfoTooltip
                                                    text={leaveStatusHint}
                                                    label="Info {statusLabel(req.status)}"
                                                />
                                            {/if}
                                        </span>
                                        {#if req.reviewer}
                                            <p
                                                class="mt-1 text-[11px] text-muted-foreground"
                                            >
                                                Oleh: {req.reviewer.name}
                                            </p>
                                        {/if}
                                    </td>
                                    <td
                                        class="px-2.5 py-2 text-right whitespace-nowrap"
                                    >
                                        {#if isSelf}
                                            <span
                                                class="text-[11px] text-muted-foreground"
                                            >
                                                Akun sendiri
                                            </span>
                                        {:else if req.status === 'PENDING'}
                                            <div class="inline-flex items-center justify-end gap-1.5">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    disabled={busy}
                                                    class="h-7 cursor-pointer bg-emerald-700 px-2.5 text-xs text-white hover:bg-emerald-800"
                                                    onclick={() => void approve(req.id)}
                                                >
                                                    <Check class="mr-1 size-3.5" />
                                                    Setujui
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={busy}
                                                    class="h-7 cursor-pointer border-red-300 px-2.5 text-xs text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-300 dark:hover:bg-red-950/50"
                                                    onclick={() => {
                                                        rejectTarget = req;
                                                        rejectError = null;
                                                        rejectReason = '';
                                                        feedback = null;
                                                    }}
                                                >
                                                    <X class="mr-1 size-3.5" />
                                                    Tolak
                                                </Button>
                                            </div>
                                        {:else}
                                            {@const actions = buildLeaveActions(req)}
                                            {#if actions.length > 0}
                                                <RowActionMenu items={actions} />
                                            {:else}
                                                <span class="text-xs text-muted-foreground">—</span>
                                            {/if}
                                        {/if}
                                    </td>
                                </tr>
                            {/each}
                        </tbody>
                    </table>
                {/if}
            </section>
            {:else}
            <div class="grid grid-cols-3 gap-3">
                <div
                    class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
                >
                    <p class="text-xs text-muted-foreground">Menunggu Persetujuan</p>
                    <p
                        class="mt-1 font-mono text-xl font-semibold text-amber-800 tabular-nums dark:text-amber-300"
                    >
                        {attSummary.pending}
                    </p>
                </div>
                <div
                    class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
                >
                    <p class="text-xs text-muted-foreground">Disetujui</p>
                    <p
                        class="mt-1 font-mono text-xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-400"
                    >
                        {attSummary.approved}
                    </p>
                </div>
                <div
                    class="rounded-lg border border-border border-t-2 border-t-primary bg-card p-3 shadow-xs"
                >
                    <p class="text-xs text-muted-foreground">Ditolak</p>
                    <p
                        class="mt-1 font-mono text-xl font-semibold text-red-700 tabular-nums dark:text-red-400"
                    >
                        {attSummary.rejected}
                    </p>
                </div>
            </div>

            <div
                class="flex flex-wrap items-center gap-2 rounded-2xl border border-border bg-card p-3"
            >
                <div class="relative min-w-48 flex-1">
                    <Search class="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-muted-foreground" />
                    <Input
                        bind:value={attSearch}
                        placeholder="Cari NIK atau nama…"
                        class="h-8 rounded-lg border-input bg-background pl-8 text-xs text-foreground"
                    />
                </div>

                <select
                    bind:value={attFilterStatus}
                    aria-label="Filter status pengajuan absensi"
                    class="h-8 rounded-lg border border-input bg-background px-2.5 text-xs text-foreground"
                >
                    <option value="">Semua Status</option>
                    <option value="PENDING">Menunggu</option>
                    <option value="APPROVED">Disetujui</option>
                    <option value="REJECTED">Ditolak</option>
                    <option value="CANCELLED">Dibatalkan</option>
                </select>

                <div class="ml-auto flex items-center">
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={activeAttFilterCount === 0}
                        class="h-8 cursor-pointer rounded-lg px-2.5 text-xs disabled:cursor-not-allowed disabled:opacity-45"
                        onclick={() => {
                            attSearch = '';
                            attFilterStatus = '';
                        }}
                    >
                        <RotateCcw class="mr-1 size-3" />
                        Reset Filter
                    </Button>
                </div>
            </div>

            <section
                class="overflow-x-auto rounded-lg border border-border bg-card shadow-xs"
            >
                <div class="border-b border-border px-3 py-2.5">
                    <h2 class="text-sm font-semibold text-foreground">
                        Daftar Pengajuan Absensi ({filteredAttendanceRequests.length})
                    </h2>
                </div>

                {#if filteredAttendanceRequests.length === 0}
                    <p class="p-4 text-xs text-muted-foreground">
                        Tidak ada pengajuan absensi yang sesuai filter.
                    </p>
                {:else}
                    <table class="w-full text-left">
                        <thead>
                            <tr
                                class="h-8 bg-muted text-[11px] tracking-wide text-muted-foreground uppercase"
                            >
                                <th class="px-2.5">Karyawan</th>
                                <th class="px-2.5">Tanggal &amp; Tipe</th>
                                <th class="px-2.5">Jam</th>
                                <th class="px-2.5">Alasan &amp; Bukti</th>
                                <th class="px-2.5">Status</th>
                                <th class="px-2.5 text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody
                            class="divide-y divide-border text-[13px] text-foreground"
                        >
                            {#each filteredAttendanceRequests as req (req.id)}
                                {@const isSelf = req.user_id === currentUserId}
                                {@const attReqStatusHint = getStatusHint(req.status)}
                                <tr class="align-top hover:bg-muted/40">
                                    <td class="px-2.5 py-2 whitespace-nowrap">
                                        <span
                                            class="font-mono text-xs tabular-nums text-muted-foreground"
                                        >
                                            {req.user.nik}
                                        </span>
                                        <span
                                            class="ml-1 font-medium text-foreground"
                                        >
                                            {req.user.name}
                                        </span>
                                        {#if req.user.office_location}
                                            <p class="text-[11px] text-muted-foreground">
                                                {req.user.office_location.name}
                                            </p>
                                        {/if}
                                    </td>
                                    <td class="px-2.5 py-2 whitespace-nowrap">
                                        <div class="font-mono text-xs tabular-nums">
                                            {formatDate(req.work_date)}
                                        </div>
                                        <span
                                            class="mt-1 {badgeBase} border-border bg-muted text-muted-foreground"
                                        >
                                            {attendanceTypeLabel(req.request_type)}
                                        </span>
                                    </td>
                                    <td
                                        class="px-2.5 py-2 font-mono text-xs whitespace-nowrap tabular-nums"
                                    >
                                        {#if req.clock_in_time}
                                            <div>Masuk: {req.clock_in_time}</div>
                                        {/if}
                                        {#if req.clock_out_time}
                                            <div>Pulang: {req.clock_out_time}</div>
                                        {/if}
                                    </td>
                                    <td class="max-w-xs px-2.5 py-2 text-xs">
                                        <p class="text-foreground">{req.reason}</p>
                                        {#if req.reject_reason}
                                            <p
                                                class="mt-1 rounded bg-red-50 px-1.5 py-1 text-[11px] text-red-700 dark:bg-red-950/50 dark:text-red-300"
                                            >
                                                Ditolak: {req.reject_reason}
                                            </p>
                                        {/if}
                                        {#if attachmentLinksOf(req).length > 0}
                                            <div class="mt-1 flex flex-wrap gap-2">
                                                {#each attachmentLinksOf(req) as url, idx (url)}
                                                    <a
                                                        href={url}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        class="inline-flex items-center gap-1 text-[11px] font-medium text-primary hover:underline"
                                                    >
                                                        <FileText class="size-3" />
                                                        {attachmentLinksOf(req).length > 1
                                                            ? `Lampiran ${idx + 1}`
                                                            : 'Lihat Lampiran'}
                                                    </a>
                                                {/each}
                                            </div>
                                        {/if}
                                    </td>
                                    <td class="px-2.5 py-2">
                                        <span
                                            class={statusBadgeClass(req.status)}
                                        >
                                            <span>{statusLabel(req.status)}</span>
                                            {#if attReqStatusHint}
                                                <InfoTooltip
                                                    text={attReqStatusHint}
                                                    label="Info {statusLabel(req.status)}"
                                                />
                                            {/if}
                                        </span>
                                        {#if req.reviewer}
                                            <p
                                                class="mt-1 text-[11px] text-muted-foreground"
                                            >
                                                Oleh: {req.reviewer.name}
                                            </p>
                                        {/if}
                                    </td>
                                    <td
                                        class="px-2.5 py-2 text-right whitespace-nowrap"
                                    >
                                        {#if isSelf}
                                            <span
                                                class="text-[11px] text-muted-foreground"
                                            >
                                                Akun sendiri
                                            </span>
                                        {:else if req.status === 'PENDING'}
                                            <div class="inline-flex items-center justify-end gap-1.5">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    disabled={busy}
                                                    class="h-7 cursor-pointer bg-emerald-700 px-2.5 text-xs text-white hover:bg-emerald-800"
                                                    onclick={() => void approveAttendanceRequest(req.id)}
                                                >
                                                    <Check class="mr-1 size-3.5" />
                                                    Setujui
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={busy}
                                                    class="h-7 cursor-pointer border-red-300 px-2.5 text-xs text-red-700 hover:bg-red-50 dark:border-red-800/60 dark:text-red-300 dark:hover:bg-red-950/50"
                                                    onclick={() => {
                                                        attRejectTarget = req;
                                                        attRejectError = null;
                                                        attRejectReason = '';
                                                        feedback = null;
                                                    }}
                                                >
                                                    <X class="mr-1 size-3.5" />
                                                    Tolak
                                                </Button>
                                            </div>
                                        {:else}
                                            <span class="text-xs text-muted-foreground">—</span>
                                        {/if}
                                    </td>
                                </tr>
                            {/each}
                        </tbody>
                    </table>
                {/if}
            </section>
            {/if}
        </div>

<!-- Dialog Override Batas Cuti 2 Hari/Bulan -->
{#if overrideTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg"
        >
            <h3 class="text-sm font-semibold text-foreground">
                Konfirmasi Persetujuan Lewat Batas Cuti
            </h3>
            <p class="mt-2 text-xs text-muted-foreground">{overrideTarget.message}</p>
            {#if overrideError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {overrideError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        overrideTarget = null;
                        overrideError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={() =>
                        overrideTarget && approve(overrideTarget.id, true)}
                >
                    Lanjutkan
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Dialog Reject Pengajuan -->
{#if rejectTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg"
        >
            <div
                class="flex items-center justify-between border-b border-border pb-2"
            >
                <h3 class="text-sm font-semibold text-foreground">
                    Tolak Pengajuan {rejectTarget.user.name}
                </h3>
                <button
                    type="button"
                    class="cursor-pointer"
                    aria-label="Tutup"
                    onclick={() => {
                        rejectTarget = null;
                        rejectError = null;
                    }}
                >
                    <X class="size-4 text-muted-foreground" />
                </button>
            </div>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Penolakan
                <textarea
                    bind:value={rejectReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Tulis alasan penolakan (min. 3 karakter)..."
                ></textarea>
            </label>
            {#if rejectError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {rejectError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        rejectTarget = null;
                        rejectError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-red-700 px-3 text-xs text-white hover:bg-red-800"
                    onclick={submitReject}
                >
                    Tolak Pengajuan
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Dialog Pembatalan Parsial HR -->
{#if cancelTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg"
        >
            <div
                class="flex items-center justify-between border-b border-border pb-2"
            >
                <h3 class="text-sm font-semibold text-foreground">
                    Batalkan Sebagian Tanggal: {cancelTarget.user.name}
                </h3>
                <button
                    type="button"
                    class="cursor-pointer"
                    aria-label="Tutup"
                    onclick={() => {
                        cancelTarget = null;
                        cancelError = null;
                    }}
                >
                    <X class="size-4 text-muted-foreground" />
                </button>
            </div>
            <div class="mt-3 max-h-48 space-y-1.5 overflow-y-auto">
                <p class="text-xs font-medium text-foreground">
                    Pilih tanggal yang ingin dibatalkan:
                </p>
                {#each (cancelTarget.days ?? []).filter((d) => d.status === 'APPROVED') as day (day.id)}
                    {@const isPastDay =
                        Boolean(resolvedTodayDate) &&
                        day.leave_date.slice(0, 10) < resolvedTodayDate}
                    <label
                        class="flex items-center justify-between rounded border border-border px-2.5 py-1.5 text-xs {isPastDay
                            ? 'cursor-not-allowed bg-muted/50 text-muted-foreground opacity-60'
                            : 'cursor-pointer hover:bg-muted/50'}"
                    >
                        <span class="flex items-center gap-2 font-mono tabular-nums">
                            <input
                                type="checkbox"
                                disabled={isPastDay}
                                checked={cancelDayIds.includes(day.id)}
                                onchange={(e) => {
                                    if (isPastDay) return;
                                    const checked = (
                                        e.currentTarget as HTMLInputElement
                                    ).checked;
                                    cancelDayIds = checked
                                        ? [...cancelDayIds, day.id]
                                        : cancelDayIds.filter(
                                              (id) => id !== day.id,
                                          );
                                }}
                            />
                            {formatDate(day.leave_date)}
                            {#if isPastDay}
                                <span class="font-sans text-[10px] text-muted-foreground">
                                    (sudah lewat)
                                </span>
                            {/if}
                        </span>
                        <span class="font-mono tabular-nums text-muted-foreground">
                            {day.day_value} hari
                        </span>
                    </label>
                {/each}
            </div>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Pembatalan
                <textarea
                    bind:value={cancelReason}
                    rows="2"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Tulis alasan pembatalan..."
                ></textarea>
            </label>
            {#if cancelError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {cancelError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        cancelTarget = null;
                        cancelError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-primary px-3 text-xs text-primary-foreground hover:bg-[#4E2E17]"
                    onclick={submitPartialCancel}
                >
                    Batalkan Tanggal Terpilih
                </Button>
            </div>
        </div>
    </div>
{/if}

<!-- Dialog Reject Pengajuan Absensi -->
{#if attRejectTarget}
    <div
        class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4"
        role="dialog"
        aria-modal="true"
    >
        <div
            class="w-full max-w-md rounded-lg border border-border bg-card p-4 shadow-lg"
        >
            <div
                class="flex items-center justify-between border-b border-border pb-2"
            >
                <h3 class="text-sm font-semibold text-foreground">
                    Tolak Pengajuan Absensi {attRejectTarget.user.name}
                </h3>
                <button
                    type="button"
                    class="cursor-pointer"
                    aria-label="Tutup"
                    onclick={() => {
                        attRejectTarget = null;
                        attRejectError = null;
                    }}
                >
                    <X class="size-4 text-muted-foreground" />
                </button>
            </div>
            <label class="mt-3 block text-xs font-medium text-foreground">
                Alasan Penolakan
                <textarea
                    bind:value={attRejectReason}
                    rows="3"
                    class="mt-1 w-full rounded-md border border-input bg-background p-2 text-xs text-foreground"
                    placeholder="Tulis alasan penolakan (min. 5 karakter)..."
                ></textarea>
            </label>
            {#if attRejectError}
                <div
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    {attRejectError}
                </div>
            {/if}
            <div class="mt-4 flex justify-end gap-2">
                <Button
                    size="sm"
                    variant="outline"
                    class="h-8 cursor-pointer px-3 text-xs"
                    onclick={() => {
                        attRejectTarget = null;
                        attRejectError = null;
                    }}
                >
                    Batal
                </Button>
                <Button
                    size="sm"
                    disabled={busy}
                    class="h-8 cursor-pointer bg-red-700 px-3 text-xs text-white hover:bg-red-800"
                    onclick={submitAttendanceReject}
                >
                    Tolak Pengajuan
                </Button>
            </div>
        </div>
    </div>
{/if}
