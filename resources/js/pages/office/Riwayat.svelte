<script lang="ts">
    import { page, router } from '@inertiajs/svelte';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import ChevronLeft from '@lucide/svelte/icons/chevron-left';
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import AppHead from '@/components/AppHead.svelte';
    import { Button } from '@/components/ui/button';

    type OfficeHistoryItem = {
        id: number;
        date: string;
        attempt_no: number;
        shift: string;
        source: string;
        clock_in_at: string | null;
        clock_out_at: string | null;
        clock_in_status: string;
        clock_out_status: string | null;
        clock_in_flags: string[];
        clock_out_flags: string[];
        clock_in_reject_reason: string | null;
        clock_out_reject_reason: string | null;
        late_minutes: number;
        early_leave_minutes: number;
        clock_in_notes: string | null;
        clock_out_notes: string | null;
        clock_in_photo_url: string | null;
        clock_out_photo_url: string | null;
        clock_in_photo_notice: string | null;
        clock_out_photo_notice: string | null;
    };

    type SalesVisitHistoryItem = {
        id: number;
        date: string;
        outlet_name: string;
        outlet_code: string | null;
        visit_in_at: string | null;
        visit_out_at: string | null;
        visit_status: string;
        verification_status: string;
        is_within_radius: boolean;
        radius_label: string;
    };

    type HistoryProps = {
        office: {
            timezone: string;
        };
        range: 'month' | '30d';
        month: string;
        todayDate: string;
        items?: OfficeHistoryItem[];
        attendanceLogs?: OfficeHistoryItem[];
        salesVisits?: SalesVisitHistoryItem[];
    };

    let {
        office,
        range,
        month,
        todayDate,
        items = [],
        attendanceLogs = undefined,
        salesVisits = [],
    }: HistoryProps = $props();

    let activeFilter = $state<'all' | 'attendance' | 'visits'>('all');

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';
    const toneSuccess =
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300';
    const toneWarning =
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    const toneError =
        'border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300';
    const toneFraud =
        'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800/60 dark:bg-rose-950/50 dark:text-rose-300';
    const toneInfo = 'border-primary/25 bg-muted text-primary';
    const toneNeutral = 'border-border bg-muted text-muted-foreground';

    const flagLabels: Record<string, string> = {
        OUT_OF_RADIUS: 'Di luar radius',
        OUT_OF_RADIUS_VISIT_OUT: 'Di luar radius',
        UNCERTAIN_ACCURACY: 'Akurasi GPS meragukan',
        LOW_ACCURACY: 'Sinyal GPS lemah',
        SHARED_DEVICE: 'Perangkat dipakai bersama',
        EARLY_LEAVE: 'Pulang lebih awal',
        LATE_PERMISSION: 'Izin masuk siang',
        MISSED_CLOCK_OUT: 'Belum Clock-Out',
        MISSED_VISIT_OUT: 'Belum Visit Out',
        OFF_DAY_ATTENDANCE: 'Hadir di hari libur',
        IMPOSSIBLE_TRAVEL: 'Perpindahan lokasi terlalu cepat',
        REPEATED_COORDS: 'Titik GPS berulang',
        CONSTANT_ACCURACY: 'Akurasi GPS selalu sama',
        STALE_TIMESTAMP: 'Data GPS kedaluwarsa',
        SHORT_DURATION: 'Kunjungan terlalu singkat',
        UNVERIFIED_OUTLET: 'Toko baru belum diverifikasi',
    };

    function verificationMeta(status: string | null): {
        label: string;
        className: string;
    } {
        switch (status) {
            case 'AUTO_APPROVED':
                return { label: 'Otomatis disetujui', className: `${badgeBase} ${toneSuccess}` };
            case 'APPROVED':
                return { label: 'Disetujui', className: `${badgeBase} ${toneSuccess}` };
            case 'PENDING_REVIEW':
                return { label: 'Menunggu cek HR', className: `${badgeBase} ${toneWarning}` };
            case 'REJECTED':
                return { label: 'Ditolak', className: `${badgeBase} ${toneError}` };
            default:
                return { label: '-', className: `${badgeBase} ${toneNeutral}` };
        }
    }

    function visitStatusMeta(status: string): {
        label: string;
        className: string;
    } {
        switch (status) {
            case 'IN_PROGRESS':
                return { label: 'Sedang berkunjung', className: `${badgeBase} ${toneInfo}` };
            case 'COMPLETED':
                return { label: 'Selesai', className: `${badgeBase} ${toneSuccess}` };
            case 'CANCELLED':
                return { label: 'Dibatalkan', className: `${badgeBase} ${toneNeutral}` };
            case 'AUTO_CLOSED':
                return { label: 'Ditutup otomatis', className: `${badgeBase} ${toneWarning}` };
            default:
                return { label: status, className: `${badgeBase} ${toneNeutral}` };
        }
    }

    function flagBadge(flag: string): string {
        if (
            ['SHARED_DEVICE', 'IMPOSSIBLE_TRAVEL', 'REPEATED_COORDS', 'CONSTANT_ACCURACY', 'STALE_TIMESTAMP'].includes(
                flag,
            )
        ) {
            return `${badgeBase} ${toneFraud}`;
        }

        if (flag === 'OFF_DAY_ATTENDANCE') {
            return `${badgeBase} ${toneInfo}`;
        }

        if (
            ['OUT_OF_RADIUS', 'OUT_OF_RADIUS_VISIT_OUT', 'UNCERTAIN_ACCURACY', 'LOW_ACCURACY', 'EARLY_LEAVE', 'LATE_PERMISSION', 'MISSED_CLOCK_OUT', 'MISSED_VISIT_OUT', 'SHORT_DURATION', 'UNVERIFIED_OUTLET'].includes(
                flag,
            )
        ) {
            return `${badgeBase} ${toneWarning}`;
        }

        return `${badgeBase} ${toneNeutral}`;
    }

    function flagLabel(flag: string): string {
        return flagLabels[flag] ?? flag.replaceAll('_', ' ');
    }

    function formatDate(value: string): string {
        const [year, month, day] = value.slice(0, 10).split('-');

        return year && month && day ? `${day}-${month}-${year}` : value;
    }

    function shortDateParts(value: string): { day: string; month: string } {
        const dateOnly = value.slice(0, 10);
        const [, , day = '--'] = dateOnly.split('-');
        const monthText = new Intl.DateTimeFormat('id-ID', {
            timeZone: office.timezone,
            month: 'short',
        }).format(new Date(`${dateOnly}T12:00:00Z`));

        return { day, month: monthText };
    }

    function monthLabel(value: string): string {
        return new Intl.DateTimeFormat('id-ID', {
            month: 'long',
            year: 'numeric',
            timeZone: office.timezone,
        }).format(new Date(`${value}-01T12:00:00Z`));
    }

    const isHrAdmin = $derived(
        (page.props.auth.user as { role?: string }).role === 'HR_ADMIN',
    );
    const currentMonth = $derived(todayDate.slice(0, 7));
    const canGoNextMonth = $derived(month < currentMonth);

    const resolvedAttendanceLogs = $derived(attendanceLogs ?? items);
    const resolvedSalesVisits = $derived(salesVisits ?? []);

    const summaryStats = $derived.by(() => {
        const attendanceApproved = resolvedAttendanceLogs.filter(
            (i) =>
                i.clock_in_status === 'AUTO_APPROVED' ||
                i.clock_in_status === 'APPROVED',
        ).length;
        const attendanceAttention = resolvedAttendanceLogs.filter(
            (i) =>
                i.clock_in_status === 'PENDING_REVIEW' ||
                i.clock_in_status === 'REJECTED' ||
                i.clock_out_status === 'PENDING_REVIEW' ||
                i.clock_out_status === 'REJECTED',
        ).length;

        const visitsApproved = resolvedSalesVisits.filter(
            (i) =>
                i.verification_status === 'AUTO_APPROVED' ||
                i.verification_status === 'APPROVED',
        ).length;
        const visitsAttention = resolvedSalesVisits.filter(
            (i) =>
                i.verification_status === 'PENDING_REVIEW' ||
                i.verification_status === 'REJECTED',
        ).length;

        return {
            total: resolvedAttendanceLogs.length + resolvedSalesVisits.length,
            approved: attendanceApproved + visitsApproved,
            attention: attendanceAttention + visitsAttention,
        };
    });

    type TimelineEntry =
        | { kind: 'attendance'; sortKey: string; item: OfficeHistoryItem }
        | { kind: 'visit'; sortKey: string; item: SalesVisitHistoryItem };

    const visibleEntries = $derived.by((): TimelineEntry[] => {
        const entries: TimelineEntry[] = [];

        if (activeFilter !== 'visits') {
            for (const item of resolvedAttendanceLogs) {
                entries.push({
                    kind: 'attendance',
                    sortKey: `${item.date}-${item.clock_in_at ?? '00:00'}-a-${String(item.id).padStart(8, '0')}`,
                    item,
                });
            }
        }

        if (activeFilter !== 'attendance') {
            for (const item of resolvedSalesVisits) {
                entries.push({
                    kind: 'visit',
                    sortKey: `${item.date}-${item.visit_in_at ?? '00:00'}-b-${String(item.id).padStart(8, '0')}`,
                    item,
                });
            }
        }

        return entries.sort((a, b) => b.sortKey.localeCompare(a.sortKey));
    });

    function applyRange(nextRange: 'month' | '30d') {
        router.get(
            '/attendance/history',
            { range: nextRange, month },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }

    function shiftMonth(delta: number) {
        const [year, monthNumber] = month.split('-').map(Number);
        const cursor = new Date(Date.UTC(year, (monthNumber ?? 1) - 1 + delta, 1));
        const nextMonth = `${cursor.getUTCFullYear()}-${String(
            cursor.getUTCMonth() + 1,
        ).padStart(2, '0')}`;

        if (delta > 0 && nextMonth > currentMonth) {
            return;
        }

        router.get(
            '/attendance/history',
            { range: 'month', month: nextMonth },
            {
                preserveState: true,
                preserveScroll: true,
                replace: true,
            },
        );
    }
</script>

{#snippet photo(
    url: string | null,
    notice: string | null,
    label: string,
)}
    {#if url}
        <a
            href={url}
            target="_blank"
            rel="noreferrer"
            class="inline-flex h-16 w-16 overflow-hidden rounded-md border border-border bg-muted"
            aria-label={label}
        >
            <img
                src={url}
                alt={label}
                loading="lazy"
                class="h-full w-full object-cover"
            />
        </a>
    {:else}
        <p class="text-[10px] leading-snug text-muted-foreground">
            {notice ?? 'Foto sudah dihapus (lewat 12 bulan)'}
        </p>
    {/if}
{/snippet}

<AppHead title="Riwayat Absensi" />

<div
    class="mx-auto flex w-full flex-col gap-4 {isHrAdmin
        ? 'max-w-3xl p-6'
        : ''}"
>
    <section class="relative overflow-hidden rounded-[20px] bg-primary p-5 text-white">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h1 class="text-lg leading-7 font-medium text-white">
                    Riwayat absensi &amp; kunjungan
                </h1>
                <p class="mt-0.5 text-xs text-white/80">
                    {range === 'month'
                        ? monthLabel(month)
                        : `30 hari terakhir sampai ${formatDate(todayDate)}`}
                </p>
            </div>
            <span
                class="rounded-full border border-white/15 bg-white/10 px-2.5 py-0.5 text-xs font-medium tabular-nums text-white/90"
            >
                {summaryStats.total} catatan
            </span>
        </div>

        <div
            class="mt-4 grid grid-cols-3 gap-2 rounded-2xl bg-black/15 p-3 text-center"
        >
            <div>
                <p class="text-[11px] text-white/70">Total</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                    {summaryStats.total}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Disetujui</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-emerald-200">
                    {summaryStats.approved}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Perlu cek</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-amber-200">
                    {summaryStats.attention}
                </p>
            </div>
        </div>

        <div
            class="mt-4 grid grid-cols-2 gap-1 rounded-xl bg-black/20 p-1"
            role="tablist"
            aria-label="Rentang riwayat"
        >
            <button
                type="button"
                role="tab"
                aria-selected={range === '30d'}
                class="h-11 cursor-pointer rounded-[10px] text-xs font-medium transition-colors active:scale-[0.98] {range ===
                '30d'
                    ? 'bg-white text-[#4E2E17]'
                    : 'text-white/80 hover:text-white'}"
                onclick={() => applyRange('30d')}
            >
                30 hari terakhir
            </button>
            <button
                type="button"
                role="tab"
                aria-selected={range === 'month'}
                class="h-11 cursor-pointer rounded-[10px] text-xs font-medium transition-colors active:scale-[0.98] {range ===
                'month'
                    ? 'bg-white text-[#4E2E17]'
                    : 'text-white/80 hover:text-white'}"
                onclick={() => applyRange('month')}
            >
                Per bulan
            </button>
        </div>

        {#if range === 'month'}
            <div
                class="mt-3 flex items-center justify-between gap-2 rounded-xl bg-white/10 p-1"
            >
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    class="size-11 cursor-pointer rounded-[10px] text-white hover:bg-white/15 hover:text-white active:scale-95"
                    aria-label="Bulan sebelumnya"
                    onclick={() => shiftMonth(-1)}
                >
                    <ChevronLeft class="size-4" strokeWidth={1.5} />
                </Button>
                <span class="text-sm font-medium text-white">
                    {monthLabel(month)}
                </span>
                <Button
                    type="button"
                    size="icon"
                    variant="ghost"
                    class="size-11 cursor-pointer rounded-[10px] text-white hover:bg-white/15 hover:text-white active:scale-95 disabled:opacity-40"
                    disabled={!canGoNextMonth}
                    aria-label="Bulan berikutnya"
                    onclick={() => shiftMonth(1)}
                >
                    <ChevronRight class="size-4" strokeWidth={1.5} />
                </Button>
            </div>
        {/if}
    </section>

    {#if resolvedAttendanceLogs.length > 0 || resolvedSalesVisits.length > 0}
        <div
            class="grid grid-cols-3 gap-1 rounded-xl border border-border bg-muted p-1"
            role="tablist"
            aria-label="Filter jenis riwayat"
        >
            <button
                type="button"
                role="tab"
                aria-selected={activeFilter === 'all'}
                class="h-9 cursor-pointer rounded-lg text-xs font-medium transition-colors {activeFilter ===
                'all'
                    ? 'bg-background text-foreground shadow-xs'
                    : 'text-muted-foreground hover:text-foreground'}"
                onclick={() => {
                    activeFilter = 'all';
                }}
            >
                Semua ({summaryStats.total})
            </button>
            <button
                type="button"
                role="tab"
                aria-selected={activeFilter === 'attendance'}
                class="h-9 cursor-pointer rounded-lg text-xs font-medium transition-colors {activeFilter ===
                'attendance'
                    ? 'bg-background text-foreground shadow-xs'
                    : 'text-muted-foreground hover:text-foreground'}"
                onclick={() => {
                    activeFilter = 'attendance';
                }}
            >
                Absensi ({resolvedAttendanceLogs.length})
            </button>
            <button
                type="button"
                role="tab"
                aria-selected={activeFilter === 'visits'}
                class="h-9 cursor-pointer rounded-lg text-xs font-medium transition-colors {activeFilter ===
                'visits'
                    ? 'bg-background text-foreground shadow-xs'
                    : 'text-muted-foreground hover:text-foreground'}"
                onclick={() => {
                    activeFilter = 'visits';
                }}
            >
                Kunjungan ({resolvedSalesVisits.length})
            </button>
        </div>
    {/if}

    {#if visibleEntries.length === 0}
        <div
            class="rounded-2xl border border-dashed border-border bg-card p-6 text-center"
        >
            <CalendarCheck
                class="mx-auto size-6 text-muted-foreground"
                strokeWidth={1.5}
            />
            <p class="mt-2 text-sm font-medium text-foreground">
                Belum ada riwayat
            </p>
            <p class="mt-1 text-xs text-muted-foreground">
                Belum ada absensi atau kunjungan pada periode ini.
            </p>
        </div>
    {:else}
        {#each visibleEntries as entry (`${entry.kind}-${entry.item.id}`)}
            {#if entry.kind === 'attendance'}
                {@const item = entry.item}
                {@const clockInMeta = verificationMeta(item.clock_in_status)}
                {@const clockOutMeta = verificationMeta(item.clock_out_status)}
                {@const dateParts = shortDateParts(item.date)}
                <article class="rounded-2xl border border-border bg-card p-4">
                    <div class="flex items-start justify-between gap-2.5">
                        <div class="flex items-center gap-3">
                            <div class="w-12 shrink-0 rounded-xl bg-muted py-2 text-center">
                                <p class="text-sm leading-none font-medium tabular-nums text-foreground">
                                    {dateParts.day}
                                </p>
                                <p class="mt-1 text-[11px] text-muted-foreground">
                                    {dateParts.month}
                                </p>
                            </div>
                            <div>
                                <p class="text-sm font-medium text-foreground">
                                    Shift {item.shift}
                                </p>
                                <p class="mt-0.5 text-xs tabular-nums text-muted-foreground">
                                    {formatDate(item.date)} (Percobaan #{item.attempt_no})
                                </p>
                            </div>
                        </div>
                        <div class="flex flex-wrap items-center justify-end gap-1.5">
                            <span class={`${badgeBase} ${toneNeutral}`}>Absensi</span>
                            {#if item.source === 'MANUAL_HR'}
                                <span class={`${badgeBase} ${toneInfo}`}>
                                    Input manual HR
                                </span>
                            {/if}
                        </div>
                    </div>

                    <div class="mt-3 grid grid-cols-2 gap-2.5">
                        <div class="rounded-xl border border-border bg-background p-3">
                            <p class="text-[11px] text-muted-foreground">Masuk</p>
                            <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                <span class="text-sm font-medium tabular-nums text-foreground">
                                    {item.clock_in_at ?? '-'}
                                </span>
                                <span class={clockInMeta.className}>
                                    {clockInMeta.label}
                                </span>
                            </div>
                        </div>
                        <div class="rounded-xl border border-border bg-background p-3">
                            <p class="text-[11px] text-muted-foreground">Pulang</p>
                            <div class="mt-1 flex flex-wrap items-center gap-1.5">
                                <span class="text-sm font-medium tabular-nums text-foreground">
                                    {item.clock_out_at ?? '-'}
                                </span>
                                {#if item.clock_out_status}
                                    <span class={clockOutMeta.className}>
                                        {clockOutMeta.label}
                                    </span>
                                {/if}
                            </div>
                        </div>
                    </div>

                    {#if item.late_minutes > 0 || item.early_leave_minutes > 0}
                        <div class="mt-2.5 flex flex-wrap gap-1.5">
                            {#if item.late_minutes > 0}
                                <span class={`${badgeBase} ${toneWarning}`}>
                                    Terlambat {item.late_minutes} menit
                                </span>
                            {/if}
                            {#if item.early_leave_minutes > 0}
                                <span class={`${badgeBase} ${toneWarning}`}>
                                    Pulang awal {item.early_leave_minutes} menit
                                </span>
                            {/if}
                        </div>
                    {/if}

                    {#if item.clock_in_flags.length > 0 || item.clock_out_flags.length > 0}
                        <div class="mt-2.5 flex flex-wrap gap-1.5">
                            {#each item.clock_in_flags as flag (flag)}
                                <span class={flagBadge(flag)}>{flagLabel(flag)}</span>
                            {/each}
                            {#each item.clock_out_flags as flag (flag)}
                                <span class={flagBadge(flag)}>{flagLabel(flag)}</span>
                            {/each}
                        </div>
                    {/if}

                    {#if item.clock_in_reject_reason || item.clock_out_reject_reason}
                        <div
                            class="mt-2.5 space-y-1 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                        >
                            {#if item.clock_in_reject_reason}
                                <p>Masuk ditolak: {item.clock_in_reject_reason}</p>
                            {/if}
                            {#if item.clock_out_reject_reason}
                                <p>Pulang ditolak: {item.clock_out_reject_reason}</p>
                            {/if}
                        </div>
                    {/if}

                    {#if item.clock_in_notes || item.clock_out_notes}
                        <div class="mt-2.5 space-y-0.5 text-xs text-muted-foreground">
                            {#if item.clock_in_notes}
                                <p>Catatan masuk: {item.clock_in_notes}</p>
                            {/if}
                            {#if item.clock_out_notes}
                                <p>Catatan pulang: {item.clock_out_notes}</p>
                            {/if}
                        </div>
                    {/if}

                    {#if item.clock_in_at || item.clock_out_at || item.clock_in_photo_url || item.clock_out_photo_url || item.clock_in_photo_notice || item.clock_out_photo_notice}
                        <div class="mt-3 flex items-end gap-3 border-t border-border pt-3">
                            {#if item.clock_in_at || item.clock_in_photo_url || item.clock_in_photo_notice}
                                <div class="space-y-1">
                                    <p class="text-[11px] text-muted-foreground">
                                        Foto masuk
                                    </p>
                                    {@render photo(
                                        item.clock_in_photo_url,
                                        item.clock_in_photo_notice,
                                        'Foto Clock-In',
                                    )}
                                </div>
                            {/if}
                            {#if item.clock_out_at || item.clock_out_photo_url || item.clock_out_photo_notice}
                                <div class="space-y-1">
                                    <p class="text-[11px] text-muted-foreground">
                                        Foto pulang
                                    </p>
                                    {@render photo(
                                        item.clock_out_photo_url,
                                        item.clock_out_photo_notice,
                                        'Foto Clock-Out',
                                    )}
                                </div>
                            {/if}
                        </div>
                    {/if}
                </article>
            {:else}
                {@const item = entry.item}
                {@const visitMeta = visitStatusMeta(item.visit_status)}
                {@const verification = verificationMeta(item.verification_status)}
                {@const dateParts = shortDateParts(item.date)}
                <article class="rounded-2xl border border-border bg-card p-4">
                    <div class="flex items-start justify-between gap-2.5">
                        <div class="flex items-start gap-3">
                            <div class="w-12 shrink-0 rounded-xl bg-muted py-2 text-center">
                                <p class="text-sm leading-none font-medium tabular-nums text-foreground">
                                    {dateParts.day}
                                </p>
                                <p class="mt-1 text-[11px] text-muted-foreground">
                                    {dateParts.month}
                                </p>
                            </div>
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium text-foreground">
                                    {item.outlet_name}
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    {item.outlet_code ?? 'Toko'} · {formatDate(item.date)}
                                </p>
                            </div>
                        </div>
                        <div class="flex shrink-0 flex-col items-end gap-1">
                            <span class={visitMeta.className}>
                                {visitMeta.label}
                            </span>
                            <span class={verification.className}>
                                {verification.label}
                            </span>
                            <span
                                class="{badgeBase} {item.is_within_radius
                                    ? toneSuccess
                                    : toneWarning}"
                            >
                                {item.radius_label}
                            </span>
                        </div>
                    </div>

                    <div class="mt-3 grid grid-cols-2 gap-2.5">
                        <div class="rounded-xl border border-border bg-background p-3">
                            <p class="text-[11px] text-muted-foreground">Visit In</p>
                            <p class="mt-1 text-sm font-medium tabular-nums text-foreground">
                                {item.visit_in_at ?? '-'}
                            </p>
                        </div>
                        <div class="rounded-xl border border-border bg-background p-3">
                            <p class="text-[11px] text-muted-foreground">Visit Out</p>
                            <p class="mt-1 text-sm font-medium tabular-nums text-foreground">
                                {item.visit_out_at ?? '-'}
                            </p>
                        </div>
                    </div>
                </article>
            {/if}
        {/each}
    {/if}
</div>
