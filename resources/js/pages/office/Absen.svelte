<script lang="ts">
    import { onDestroy, onMount } from 'svelte';
    import { router } from '@inertiajs/svelte';
    import { Link } from '@inertiajs/svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import Clock from '@lucide/svelte/icons/clock';
    import LogIn from '@lucide/svelte/icons/log-in';
    import LogOut from '@lucide/svelte/icons/log-out';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import AppHead from '@/components/AppHead.svelte';
    import LiveCameraCapture from '@/components/LiveCameraCapture.svelte';
    import StatusNotificationCard from '@/components/StatusNotificationCard.svelte';
    import { Button } from '@/components/ui/button';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import {
        isInAppBrowser,
        recommendedExternalBrowserInstruction,
    } from '@/lib/deviceCheck';
    import {
        checkDevicePermissions,
        PERMISSIONS_GRANTED_EVENT,
        requestLocationPermission,
    } from '@/lib/devicePermissions';
    import {
        type FreshGpsResult,
        haversineDistanceMeters,
        readXsrfToken,
        requestFreshGps,
    } from '@/lib/gpsClient';
    import { notify } from '@/lib/statusNotify.svelte';

    type VerificationStatus =
        | 'AUTO_APPROVED'
        | 'PENDING_REVIEW'
        | 'APPROVED'
        | 'REJECTED';

    type AttendanceSummary = {
        id: number;
        attempt_no: number;
        clock_in_at: string | null;
        clock_out_at: string | null;
        clock_in_status: VerificationStatus;
        clock_out_status: VerificationStatus | null;
        clock_in_anomaly_flags: string[];
        clock_out_anomaly_flags: string[];
        clock_in_reject_reason: string | null;
        clock_out_reject_reason: string | null;
        clock_in_notes: string | null;
        clock_out_notes: string | null;
        late_minutes: number;
        early_leave_minutes: number;
        schedule_start_time: string | null;
        schedule_end_time: string | null;
        auto_close_hours: number | null;
    };

    type OfficeProps = {
        office: {
            name: string;
            radius_m: number;
            timezone: string;
            latitude: number;
            longitude: number;
        };
        serverTimeIso: string;
        workDate: string;
        shift: {
            code: string;
            name: string;
            start_time: string;
            end_time: string;
            grace_period_minutes: number;
        } | null;
        isDayOff: boolean;
        hasApprovedTimeOff: boolean;
        dinasLuar: {
            id: number;
            destination_location: string;
            scheduled_start_time: string;
            status: string;
        } | null;
        effectiveStartIso: string | null;
        effectiveEndIso: string | null;
        closeDeadlineIso: string | null;
        retryDeadlineIso?: string | null;
        activeLog: AttendanceSummary | null;
        rejectedLog: AttendanceSummary | null;
        canRetryRejected: boolean;
        recentLogs: {
            id: number;
            date: string;
            attempt_no: number;
            shift: string | null;
            clock_in_at: string | null;
            clock_out_at: string | null;
            clock_in_status: VerificationStatus;
            clock_out_status: VerificationStatus | null;
            clock_in_flags: string[];
            clock_out_flags: string[];
        }[];
    };

    let {
        office,
        serverTimeIso,
        workDate,
        shift,
        isDayOff,
        hasApprovedTimeOff,
        dinasLuar,
        effectiveStartIso,
        effectiveEndIso,
        closeDeadlineIso,
        retryDeadlineIso = null,
        activeLog,
        rejectedLog,
        canRetryRejected,
        recentLogs,
    }: OfficeProps = $props();

    const badgeBase =
        'inline-flex items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap';
    const toneSuccess = 'border-green-300 bg-green-50 text-green-700';
    const toneWarning = 'border-yellow-300 bg-yellow-50 text-yellow-800';
    const toneError = 'border-red-300 bg-red-50 text-red-700';
    const toneFraud = 'border-rose-300 bg-rose-50 text-rose-800';
    const toneInfo = 'border-blue-300 bg-blue-50 text-blue-700';
    const toneNeutral = 'border-stone-300 bg-stone-100 text-stone-700';

    const flagLabels: Record<string, string> = {
        OUT_OF_RADIUS: 'Di luar radius',
        UNCERTAIN_ACCURACY: 'Akurasi GPS meragukan',
        LOW_ACCURACY: 'Sinyal GPS lemah',
        SHARED_DEVICE: 'Perangkat dipakai bersama',
        EARLY_LEAVE: 'Pulang lebih awal',
        LATE_PERMISSION: 'Izin masuk siang',
        MISSED_CLOCK_OUT: 'Belum Clock-Out',
        OFFSITE_DUTY: 'Dinas luar',
        OFF_DAY_ATTENDANCE: 'Hadir di hari libur',
        IMPOSSIBLE_TRAVEL: 'Perpindahan lokasi terlalu cepat',
        REPEATED_COORDS: 'Titik GPS berulang',
        CONSTANT_ACCURACY: 'Akurasi GPS selalu sama',
        STALE_TIMESTAMP: 'Data GPS kedaluwarsa',
    };

    function verificationMeta(status: VerificationStatus | null): {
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
                return { label: 'Belum absen', className: `${badgeBase} ${toneWarning}` };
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

        if (
            ['OFFSITE_DUTY', 'OFF_DAY_ATTENDANCE'].includes(flag)
        ) {
            return `${badgeBase} ${toneInfo}`;
        }

        if (
            ['OUT_OF_RADIUS', 'UNCERTAIN_ACCURACY', 'LOW_ACCURACY', 'EARLY_LEAVE', 'LATE_PERMISSION', 'MISSED_CLOCK_OUT'].includes(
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

    function timezoneLabel(timezone: string): string {
        return timezone === 'Asia/Makassar' ? 'WITA' : 'WIB';
    }

    function toMs(iso: string | null): number | null {
        if (iso === null) {
            return null;
        }

        const parsed = Date.parse(iso);

        return Number.isNaN(parsed) ? null : parsed;
    }

    function formatTime(iso: string | null): string {
        const ms = toMs(iso);

        if (ms === null) {
            return '-';
        }

        return new Intl.DateTimeFormat('id-ID', {
            timeZone: office.timezone,
            hour: '2-digit',
            minute: '2-digit',
            hourCycle: 'h23',
        }).format(new Date(ms));
    }

    function shortDateParts(value: string): { day: string; month: string } {
        const [, , day = '--'] = value.split('-');
        const month = new Intl.DateTimeFormat('id-ID', {
            timeZone: office.timezone,
            month: 'short',
        }).format(new Date(`${value}T12:00:00Z`));

        return { day, month };
    }

    function recentFlags(log: OfficeProps['recentLogs'][number]): string[] {
        return [...new Set([...log.clock_in_flags, ...log.clock_out_flags])];
    }

    const dateLabel = $derived.by(
        () =>
            new Intl.DateTimeFormat('id-ID', {
                timeZone: office.timezone,
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric',
            }).format(new Date(`${workDate}T12:00:00Z`)),
    );

    let inAppWarning = $state(false);
    let gps = $state<FreshGpsResult | null>(null);
    let refreshingGps = $state(false);
    let holdingGps = $state(false);
    let gpsRefreshNotice = $state<{
        type: 'success' | 'error';
        text: string;
    } | null>(null);
    let lastGpsUpdatedAt = $state<string | null>(null);
    let gpsNoticeTimer: ReturnType<typeof setTimeout> | null = null;
    let holdTimer: ReturnType<typeof setTimeout> | null = null;
    let holdTriggered = false;
    let destroyed = false;
    let capturedPhoto = $state<{ blob: Blob; cameraToken: string } | null>(
        null,
    );
    let notes = $state('');
    let latePermission = $state(false);
    let submitting = $state(false);
    let pendingIdempotencyKey = $state<string | null>(null);
    let cameraKey = $state(0);
    let sheetOpen = $state(false);
    let feedback = $state<{
        type: 'error' | 'success';
        message: string;
    } | null>(null);
    let clockOffsetMs = 0;
    let clockTickMs = $state(0);
    let timer: ReturnType<typeof setInterval> | null = null;

    const nowMs = $derived(
        clockTickMs !== 0
            ? clockTickMs
            : serverTimeIso !== null
              ? Date.parse(serverTimeIso)
              : Date.now(),
    );

    const liveClockText = $derived(
        new Intl.DateTimeFormat('id-ID', {
            timeZone: office.timezone,
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        }).format(new Date(nowMs)),
    );

    function handlePermissionsGranted() {
        void refreshGps(true);
    }

    onMount(() => {
        clockOffsetMs =
            (serverTimeIso !== null ? Date.parse(serverTimeIso) : Date.now()) -
            Date.now();
        clockTickMs = Date.now() + clockOffsetMs;
        timer = setInterval(() => {
            clockTickMs = Date.now() + clockOffsetMs;
        }, 1000);
        inAppWarning = isInAppBrowser();
        window.addEventListener(
            PERMISSIONS_GRANTED_EVENT,
            handlePermissionsGranted,
        );
        void refreshGps(false);
    });

    onDestroy(() => {
        destroyed = true;
        clearHoldTimer();
        if (timer) {
            clearInterval(timer);
        }
        if (gpsNoticeTimer) {
            clearTimeout(gpsNoticeTimer);
        }
        if (typeof window !== 'undefined') {
            window.removeEventListener(
                PERMISSIONS_GRANTED_EVENT,
                handlePermissionsGranted,
            );
        }
    });

    function clearHoldTimer() {
        if (holdTimer !== null) {
            clearTimeout(holdTimer);
            holdTimer = null;
        }
        holdingGps = false;
    }

    function startGpsHold(event: PointerEvent) {
        if (event.button !== 0 || refreshingGps || submitting) {
            return;
        }

        clearHoldTimer();
        holdTriggered = false;
        holdingGps = true;
        holdTimer = setTimeout(() => {
            holdTimer = null;
            holdingGps = false;
            holdTriggered = true;
            void handleHoldGpsPermission();
        }, 3000);
    }

    function handleReloadButtonClick() {
        if (holdTriggered) {
            holdTriggered = false;
            return;
        }

        void refreshGps(true);
    }

    async function handleHoldGpsPermission() {
        const snapshot = await checkDevicePermissions();
        if (destroyed) {
            return;
        }

        if (snapshot.geolocation === 'granted') {
            notify.success(
                'GPS Sudah Diizinkan',
                'Perangkat dan browser ini sudah mengizinkan akses lokasi GPS.',
            );
            if (
                gps === null ||
                gps.status === 'PERMISSION_DENIED' ||
                gps.lat === null
            ) {
                void refreshGps(false);
            }
            return;
        }

        if (snapshot.geolocation === 'unsupported') {
            notify.error(
                'GPS Tidak Didukung',
                'Browser atau perangkat ini tidak mendukung layanan lokasi GPS.',
            );
            return;
        }

        notify.error(
            'Izin GPS Diperlukan',
            snapshot.geolocation === 'denied'
                ? 'Akses lokasi GPS masih diblokir browser. Aktifkan izin lokasi di setelan situs, lalu tekan tombol di bawah.'
                : 'Browser belum mengizinkan akses lokasi GPS. Ketuk tombol di bawah untuk meminta izin lokasi.',
            {
                actionLabel: 'Izinkan GPS',
                onAction: async () => {
                    const next = await requestLocationPermission();
                    if (next === 'granted') {
                        notify.success(
                            'Izin GPS Aktif',
                            'Lokasi GPS berhasil diizinkan dan sedang diperbarui.',
                        );
                        void refreshGps(false);
                        return;
                    }

                    notify.error(
                        'Izin GPS Ditolak',
                        'Izin lokasi belum diberikan. Buka ikon setelan di bilah alamat browser untuk mengaktifkan Lokasi.',
                    );
                },
            },
        );
    }

    function showGpsNotice(type: 'success' | 'error', text: string) {
        gpsRefreshNotice = { type, text };
        if (gpsNoticeTimer) {
            clearTimeout(gpsNoticeTimer);
        }
        gpsNoticeTimer = setTimeout(() => {
            gpsRefreshNotice = null;
        }, 2500);
    }

    async function refreshGps(showNotice = true) {
        if (refreshingGps) {
            return;
        }

        refreshingGps = true;
        const startedAt = Date.now();

        try {
            const result = await requestFreshGps(office.radius_m);
            const elapsed = Date.now() - startedAt;

            if (elapsed < 450) {
                await new Promise((resolve) =>
                    setTimeout(resolve, 450 - elapsed),
                );
            }

            if (destroyed) {
                return;
            }

            gps = result;

            if (result.status === 'OK' || result.status === 'POOR_ACCURACY') {
                lastGpsUpdatedAt = new Intl.DateTimeFormat('id-ID', {
                    timeZone: office.timezone,
                    hour: '2-digit',
                    minute: '2-digit',
                    second: '2-digit',
                    hourCycle: 'h23',
                }).format(new Date(Date.now() + clockOffsetMs));

                if (showNotice) {
                    showGpsNotice('success', 'Lokasi diperbarui');
                }
            } else if (showNotice) {
                showGpsNotice(
                    'error',
                    result.status === 'PERMISSION_DENIED'
                        ? 'Izin GPS ditolak'
                        : 'GPS gagal',
                );
            }
        } finally {
            refreshingGps = false;
        }
    }

    const isClockOutMode = $derived(
        activeLog !== null && activeLog.clock_out_at === null,
    );
    const isFinishedToday = $derived(
        activeLog !== null && activeLog.clock_out_at !== null,
    );
    const isMissedClockOut = $derived(
        activeLog !== null &&
            activeLog.clock_out_at === null &&
            activeLog.clock_out_anomaly_flags.includes('MISSED_CLOCK_OUT'),
    );
    const isClockInRejectedActive = $derived(
        activeLog !== null && activeLog.clock_in_status === 'REJECTED',
    );
    const isClockOutRejected = $derived(
        activeLog?.clock_out_status === 'REJECTED',
    );

    const effectiveStartMs = $derived(toMs(effectiveStartIso));
    const effectiveEndMs = $derived(toMs(effectiveEndIso));
    const shiftProgressPercent = $derived.by<number | null>(() => {
        if (
            effectiveStartMs === null ||
            effectiveEndMs === null ||
            effectiveEndMs <= effectiveStartMs
        ) {
            return null;
        }

        const ratio =
            (nowMs - effectiveStartMs) / (effectiveEndMs - effectiveStartMs);

        return Math.max(0, Math.min(100, Math.round(ratio * 100)));
    });
    const effectiveRetryDeadlineIso = $derived(
        retryDeadlineIso ?? effectiveEndIso ?? closeDeadlineIso,
    );
    const lateCutoffMs = $derived(
        effectiveStartMs !== null && shift !== null
            ? effectiveStartMs + shift.grace_period_minutes * 60000
            : null,
    );

    const isLateNow = $derived(
        !isClockOutMode &&
            !isDayOff &&
            dinasLuar === null &&
            lateCutoffMs !== null &&
            nowMs > lateCutoffMs,
    );

    const lateMinutesNow = $derived(
        isLateNow && effectiveStartMs !== null
            ? Math.max(1, Math.floor((nowMs - effectiveStartMs) / 60000))
            : 0,
    );

    const earlyLeaveMinutes = $derived.by(() => {
        if (!isClockOutMode || isDayOff || effectiveEndMs === null) {
            return 0;
        }

        const remaining = effectiveEndMs - nowMs;

        return remaining > 0 ? Math.max(1, Math.floor(remaining / 60000)) : 0;
    });

    const isEarlyLeave = $derived(earlyLeaveMinutes > 0);

    const isRetryAfterEnd = $derived(
        !isClockOutMode &&
            rejectedLog !== null &&
            effectiveEndMs !== null &&
            nowMs >= effectiveEndMs,
    );

    const clockOutRetryAfterEnd = $derived.by(() => {
        if (
            !isClockOutMode ||
            activeLog === null ||
            activeLog.attempt_no <= 1 ||
            effectiveEndMs === null
        ) {
            return false;
        }

        const clockInMs = toMs(activeLog.clock_in_at);

        return clockInMs !== null && clockInMs >= effectiveEndMs;
    });

    const distanceM = $derived.by(() => {
        if (gps === null || gps.lat === null || gps.lng === null) {
            return null;
        }

        return haversineDistanceMeters(
            gps.lat,
            gps.lng,
            office.latitude,
            office.longitude,
        );
    });

    const accuracyM = $derived(gps?.accuracyM ?? null);
    const hardBlockLimit = $derived(Math.max(200, office.radius_m));
    const isHardBlocked = $derived(
        !isClockOutMode &&
            dinasLuar === null &&
            distanceM !== null &&
            distanceM > hardBlockLimit,
    );
    const isOutsideRadius = $derived(
        distanceM !== null && distanceM > office.radius_m,
    );
    const isInsideRadius = $derived(
        distanceM !== null && distanceM <= office.radius_m,
    );
    const isAccuracyPoor = $derived(
        accuracyM !== null &&
            (accuracyM > 100 || accuracyM > office.radius_m),
    );

    const geoRequiresNotes = $derived.by(() => {
        if (!isClockOutMode && isInsideRadius) {
            return false;
        }

        if (dinasLuar !== null) {
            return accuracyM !== null && accuracyM > 100;
        }

        if (distanceM !== null && distanceM > office.radius_m) {
            return true;
        }

        if (accuracyM === null) {
            return false;
        }

        return accuracyM > office.radius_m || accuracyM > 100;
    });

    const gpsMeta = $derived.by<{ label: string; className: string }>(() => {
        if (gps === null) {
            return { label: 'Menunggu lokasi GPSÃ¢â‚¬Â¦', className: 'text-stone-500' };
        }

        if (gps.status === 'PERMISSION_DENIED') {
            return {
                label: 'Izin lokasi ditolak. Aktifkan izin GPS di browser.',
                className: 'font-medium text-red-700',
            };
        }

        if (gps.status === 'GPS_UNAVAILABLE') {
            return {
                label: 'GPS tidak tersedia. Pastikan GPS aktif lalu muat ulang.',
                className: 'font-medium text-red-700',
            };
        }

        if (gps.lat === null || gps.lng === null) {
            return { label: 'Menunggu lokasi GPSÃ¢â‚¬Â¦', className: 'text-stone-500' };
        }

        if (isHardBlocked) {
            return {
                label: `Terlalu jauh dari kantor (batas ${hardBlockLimit} m). Mendekat dulu untuk absen.`,
                className: 'font-medium text-red-700',
            };
        }

        if (dinasLuar !== null) {
            return {
                label: 'Mode dinas luar aktif. Absen Anda akan dicek HR.',
                className: 'font-medium text-blue-700',
            };
        }

        if (isOutsideRadius) {
            return {
                label: 'Anda di luar radius kantor. Wajib tulis alasan.',
                className: 'font-medium text-yellow-800',
            };
        }

        if (isAccuracyPoor) {
            return {
                label:
                    !isClockOutMode && !isOutsideRadius
                        ? 'Di dalam radius kantor (sinyal GPS lemah, catatan opsional).'
                        : 'Sinyal GPS lemah. Wajib tulis alasan.',
                className: 'font-medium text-yellow-800',
            };
        }

        return {
            label: 'Anda di dalam radius kantor.',
            className: 'font-medium text-green-700',
        };
    });

    const notesReasons = $derived.by<string[]>(() => {
        const reasons: string[] = [];

        if (geoRequiresNotes) {
            reasons.push('Lokasi di luar radius atau sinyal GPS lemah');
        }

        if (isDayOff && dinasLuar === null && (isClockOutMode || !isInsideRadius)) {
            reasons.push('Masuk di hari libur (lembur)');
        }

        if (isEarlyLeave) {
            reasons.push(`Pulang ${earlyLeaveMinutes} menit lebih awal`);
        }

        if (isRetryAfterEnd && !isInsideRadius) {
            reasons.push('Absen ulang setelah jam shift selesai');
        }

        if (clockOutRetryAfterEnd) {
            reasons.push('Clock-Out dari absen ulang');
        }

        if (latePermission) {
            reasons.push('Izin masuk siang (alasan minimal 10 karakter)');
        }

        return reasons;
    });

    const requiresNotes = $derived(notesReasons.length > 0);

    const notesPlaceholder = $derived.by(() => {
        if (!requiresNotes) {
            return 'Tulis catatan tambahan (opsional)...';
        }

        if (isEarlyLeave) {
            return 'Tulis alasan pulang lebih awal...';
        }

        if (geoRequiresNotes) {
            return 'Tulis alasan lokasi atau sinyal GPS...';
        }

        if (isDayOff && dinasLuar === null) {
            return 'Tulis alasan masuk di hari libur...';
        }

        if (latePermission) {
            return 'Tulis alasan izin masuk siang (min. 10 karakter)...';
        }

        return 'Tulis catatan tambahan (opsional)...';
    });

    const showForm = $derived(
        !hasApprovedTimeOff &&
            !isFinishedToday &&
            !isMissedClockOut &&
            !isClockInRejectedActive &&
            !(rejectedLog !== null && !canRetryRejected),
    );

    const canClockIn = $derived(showForm && !isClockOutMode && !inAppWarning);
    const canClockOut = $derived(showForm && isClockOutMode && !inAppWarning);

    const nextAttemptNo = $derived(
        isClockOutMode
            ? (activeLog?.attempt_no ?? 1)
            : rejectedLog !== null
              ? rejectedLog.attempt_no + 1
              : 1,
    );

    const submitDisabled = $derived(
        submitting ||
            inAppWarning ||
            gps?.status === 'PERMISSION_DENIED' ||
            gps?.status === 'GPS_UNAVAILABLE' ||
            isHardBlocked ||
            (rejectedLog !== null && !canRetryRejected),
    );

    const summaryMeta = $derived.by<{ label: string; className: string }>(() => {
        if (hasApprovedTimeOff) {
            return {
                label: 'Cuti / Izin',
                className: `${badgeBase} ${toneNeutral}`,
            };
        }

        if (rejectedLog !== null) {
            return verificationMeta('REJECTED');
        }

        if (activeLog === null) {
            return {
                label: 'Belum absen',
                className: `${badgeBase} ${toneWarning}`,
            };
        }

        if (isMissedClockOut) {
            return {
                label: 'Belum Clock-Out',
                className: `${badgeBase} ${toneWarning}`,
            };
        }

        return verificationMeta(
            activeLog.clock_out_status ?? activeLog.clock_in_status,
        );
    });

    const gpsConsoleState = $derived.by<{ label: string; dotClass: string }>(
        () => {
            if (gps === null || gps.lat === null || gps.lng === null) {
                if (
                    gps?.status === 'PERMISSION_DENIED' ||
                    gps?.status === 'GPS_UNAVAILABLE'
                ) {
                    return {
                        label: 'GPS tidak aktif',
                        dotClass: 'bg-red-400',
                    };
                }

                return {
                    label: 'Mencari sinyal GPSÃ¢â‚¬Â¦',
                    dotClass: 'bg-amber-300 animate-pulse',
                };
            }

            if (isHardBlocked) {
                return {
                    label: `Di luar batas (${Math.round(distanceM ?? 0)} m)`,
                    dotClass: 'bg-red-400',
                };
            }

            if (dinasLuar !== null) {
                return {
                    label: 'Dinas luar aktif',
                    dotClass: 'bg-sky-300',
                };
            }

            if (isOutsideRadius || isAccuracyPoor) {
                return {
                    label: isOutsideRadius
                        ? `Di luar radius (${Math.round(distanceM ?? 0)} m)`
                        : `Akurasi lemah (${Math.round(accuracyM ?? 0)} m)`,
                    dotClass: 'bg-amber-300',
                };
            }

            return {
                label: `Dalam radius (${Math.round(distanceM ?? 0)} m)`,
                dotClass: 'bg-emerald-400',
            };
        },
    );

    const formTitle = $derived(
        isClockOutMode
            ? 'Clock-Out'
            : rejectedLog !== null
              ? 'Absen Ulang (Clock-In)'
              : 'Clock-In',
    );

    const buttonLabel = $derived(
        isClockOutMode
            ? 'Clock-Out Sekarang'
            : rejectedLog !== null
              ? 'Absen Ulang Sekarang'
              : 'Clock-In Sekarang',
    );

    let lastModeClockOut: boolean | null = null;

    function openAttendance() {
        if (!canClockIn && !canClockOut) {
            return;
        }

        if (lastModeClockOut !== null && lastModeClockOut !== isClockOutMode) {
            pendingIdempotencyKey = null;
        }
        lastModeClockOut = isClockOutMode;
        feedback = null;
        sheetOpen = true;
    }

    async function submitAttendance() {
        if (submitting) {
            return;
        }

        feedback = null;

        if (rejectedLog !== null && !canRetryRejected) {
            feedback = {
                type: 'error',
                message:
                    'Waktu absen ulang sudah habis. Hubungi HR.',
            };
            return;
        }

        submitting = true;

        try {
            // PRD v8: token is issued on the initial fix or manual refresh only, so STALE_TIMESTAMP stays meaningful.
            const fresh = gps;

            if (
                fresh === null ||
                fresh.gpsSessionToken === null ||
                fresh.lat === null ||
                fresh.lng === null
            ) {
                feedback = {
                    type: 'error',
                    message: 'Lokasi GPS belum siap. Tekan Muat Ulang GPS.',
                };
                return;
            }

            if (capturedPhoto === null) {
                feedback = {
                    type: 'error',
                    message: 'Ambil foto selfie dulu pakai kamera.',
                };
                return;
            }

            const freshDistance = haversineDistanceMeters(
                fresh.lat,
                fresh.lng,
                office.latitude,
                office.longitude,
            );
            const freshAccuracy = fresh.accuracyM;
            const freshHardBlockLimit = Math.max(200, office.radius_m);

            if (
                !isClockOutMode &&
                dinasLuar === null &&
                freshDistance > freshHardBlockLimit
            ) {
                feedback = {
                    type: 'error',
                    message: `Jarak Anda ${Math.round(freshDistance)} m dari kantor (batas ${freshHardBlockLimit} m). Mendekat dulu.`,
                };
                return;
            }

            const freshClockInInsideRadius =
                !isClockOutMode && freshDistance <= office.radius_m;
            const freshGeoNotes = freshClockInInsideRadius
                ? false
                : dinasLuar !== null
                  ? freshAccuracy !== null && freshAccuracy > 100
                  : freshDistance > office.radius_m ||
                    (freshAccuracy !== null &&
                        (freshAccuracy > office.radius_m ||
                            freshAccuracy > 100));

            const now = Date.now() + clockOffsetMs;
            const freshEarlyLeave =
                isClockOutMode &&
                !isDayOff &&
                effectiveEndMs !== null &&
                now < effectiveEndMs;
            const freshRetryAfterEnd =
                !isClockOutMode &&
                rejectedLog !== null &&
                effectiveEndMs !== null &&
                now >= effectiveEndMs;
            const clockInMs = activeLog !== null ? toMs(activeLog.clock_in_at) : null;
            const freshClockOutRetry =
                isClockOutMode &&
                activeLog !== null &&
                activeLog.attempt_no > 1 &&
                effectiveEndMs !== null &&
                clockInMs !== null &&
                clockInMs >= effectiveEndMs;

            const trimmedNotes = notes.trim();
            const freshRequiresNotes = freshClockInInsideRadius
                ? latePermission
                : freshGeoNotes ||
                  (isDayOff && dinasLuar === null) ||
                  freshEarlyLeave ||
                  freshRetryAfterEnd ||
                  freshClockOutRetry ||
                  latePermission;

            if (freshRequiresNotes && trimmedNotes.length < 10) {
                feedback = {
                    type: 'error',
                    message: 'Tulis alasan minimal 10 karakter.',
                };
                return;
            }

            if (pendingIdempotencyKey === null) {
                pendingIdempotencyKey = crypto.randomUUID();
            }

            const form = new FormData();
            form.append('idempotency_key', pendingIdempotencyKey);
            form.append('lat', String(fresh.lat));
            form.append('lng', String(fresh.lng));
            form.append('accuracy_m', String(fresh.accuracyM ?? 0));
            form.append('gps_session_token', fresh.gpsSessionToken);
            form.append('camera_token', capturedPhoto.cameraToken);
            form.append('photo', capturedPhoto.blob, 'selfie.jpg');

            if (trimmedNotes !== '') {
                form.append('notes', trimmedNotes);
            }

            if (latePermission) {
                form.append('is_late_permission', '1');
            }

            const endpoint = isClockOutMode
                ? '/attendance/office/clock-out'
                : '/attendance/office/clock-in';

            const res = await fetch(endpoint, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: form,
            });

            const data = (await res.json()) as {
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!res.ok) {
                const firstErr = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                feedback = {
                    type: 'error',
                    message:
                        firstErr ??
                        data.message ??
                        'Gagal menyimpan absensi.',
                };
                return;
            }

            pendingIdempotencyKey = null;
            capturedPhoto = null;
            notes = '';
            latePermission = false;
            cameraKey += 1;
            sheetOpen = false;
            feedback = null;
            notify.success(
                isClockOutMode ? 'Clock-Out Berhasil' : 'Clock-In Berhasil',
                isClockOutMode
                    ? 'Clock-Out berhasil dicatat.'
                    : 'Clock-In berhasil dicatat.',
            );
            router.reload();
        } catch {
            feedback = {
                type: 'error',
                message: 'Koneksi bermasalah. Silakan coba lagi.',
            };
        } finally {
            submitting = false;
        }
    }
</script>

<AppHead title="Absensi Kantor" />

{#snippet phaseRow(
    label: string,
    at: string | null,
    status: VerificationStatus | null,
    flags: string[],
)}
    <div class="flex flex-wrap items-center gap-x-2 gap-y-1">
        <span class="w-11 text-[11px] text-stone-500">{label}</span>
        <span class="font-mono text-xs font-semibold tabular-nums text-stone-900">
            {formatTime(at)}
        </span>
        {#if status}
            {@const meta = verificationMeta(status)}
            <span class={meta.className}>{meta.label}</span>
        {/if}
        {#if flags.length > 0}
            <div class="flex w-full flex-wrap gap-1 pl-13">
                {#each flags as flag (flag)}
                    <span class={flagBadge(flag)}>{flagLabel(flag)}</span>
                {/each}
            </div>
        {/if}
    </div>
{/snippet}

<div class="flex flex-col gap-3.5">
    {#if inAppWarning}
        <div
            role="alert"
            class="animate-nudge-x rounded-xl border border-red-300 bg-red-50 p-3 text-[13px] text-red-800"
        >
            <p class="flex items-center gap-1.5 font-semibold">
                <AlertTriangle class="size-4 shrink-0" />
                Buka di browser utama
            </p>
            <p class="mt-1 leading-snug">
                {recommendedExternalBrowserInstruction()}
            </p>
        </div>
    {/if}

    <section
        class="relative overflow-hidden rounded-2xl border border-[#4E2E17]/80 bg-gradient-to-br from-[#8B5A2B] via-[#74481F] to-[#4E2E17] p-4 text-white shadow-sm"
    >
        <div
            class="pointer-events-none absolute -top-12 -right-10 size-36 rounded-full bg-[#C79367]/15 blur-2xl"
            aria-hidden="true"
        ></div>

        <div class="relative flex items-start justify-between gap-2">
            <div class="min-w-0">
                <p class="text-xs font-medium text-[#F0EFEC]/90">
                    {dateLabel}
                </p>
                <div class="mt-1.5 flex items-baseline gap-2">
                    <p
                        class="font-mono text-[32px] leading-none font-semibold tracking-tight tabular-nums text-white"
                        aria-label="Jam server saat ini"
                    >
                        {liveClockText}
                    </p>
                    <span
                        class="inline-flex items-center gap-1 text-[11px] font-medium text-[#F0EFEC]/80"
                    >
                        <span
                            class="size-1.5 rounded-full bg-emerald-400 animate-pulse"
                            aria-hidden="true"
                        ></span>
                        {timezoneLabel(office.timezone)}
                    </span>
                </div>
            </div>
            <span class={`${summaryMeta.className} shadow-2xs`}>
                {summaryMeta.label}
            </span>
        </div>

        <div
            class="relative mt-3.5 rounded-xl border border-white/12 bg-black/15 p-3"
        >
            <div class="flex items-center justify-between gap-2 text-xs">
                <span class="flex items-center gap-1.5 font-medium text-white">
                    <Clock class="size-3.5 text-[#F0EFEC]/80" />
                    {#if shift}
                        Shift {shift.code}
                    {:else}
                        Fleksibel / Libur
                    {/if}
                </span>
                <span class="text-[11px] text-[#F0EFEC]/75">
                    Toleransi
                    {shift !== null
                        ? `${shift.grace_period_minutes} mnt`
                        : dinasLuar !== null
                          ? '10 mnt'
                          : '-'}
                </span>
            </div>

            {#if shiftProgressPercent !== null}
                <div class="mt-2.5 flex items-center gap-2.5">
                    <div class="shrink-0">
                        <p class="text-[10px] text-[#F0EFEC]/65">
                            {dinasLuar !== null ? 'Mulai Dinas' : 'Masuk'}
                        </p>
                        <p
                            class="font-mono text-xs font-semibold tabular-nums text-white"
                        >
                            {formatTime(effectiveStartIso)}
                        </p>
                    </div>
                    <div class="relative flex-1 py-1">
                        <div class="h-1.5 w-full rounded-full bg-white/15">
                            <div
                                class="h-full rounded-full bg-[#F0EFEC] transition-all duration-500"
                                style={`width: ${shiftProgressPercent}%`}
                            ></div>
                        </div>
                        <span
                            class="absolute top-1/2 size-3 -translate-x-1/2 -translate-y-1/2 rounded-full border-2 border-[#8B5A2B] bg-white shadow-xs transition-all duration-500"
                            style={`left: ${shiftProgressPercent}%`}
                            aria-hidden="true"
                        ></span>
                    </div>
                    <div class="shrink-0 text-right">
                        <p class="text-[10px] text-[#F0EFEC]/65">Pulang</p>
                        <p
                            class="font-mono text-xs font-semibold tabular-nums text-white"
                        >
                            {formatTime(effectiveEndIso)}
                        </p>
                    </div>
                </div>
            {:else}
                <div
                    class="mt-2 flex items-center justify-between text-[11px] text-[#F0EFEC]/80"
                >
                    <span>Acuan masuk {formatTime(effectiveStartIso)}</span>
                    <span>Acuan pulang {formatTime(effectiveEndIso)}</span>
                </div>
            {/if}

            {#if activeLog !== null}
                <div
                    class="mt-2.5 space-y-1.5 border-t border-white/12 pt-2.5 text-white"
                >
                    <p class="text-[10px] text-[#F0EFEC]/70">
                        Catatan hari ini (Percobaan #{activeLog.attempt_no})
                    </p>
                    <div class="rounded-lg bg-white/95 p-2 text-stone-900">
                        <div class="space-y-1.5">
                            {@render phaseRow(
                                'Masuk',
                                activeLog.clock_in_at,
                                activeLog.clock_in_status,
                                activeLog.clock_in_anomaly_flags,
                            )}
                            {#if activeLog.clock_out_at !== null || activeLog.clock_out_status !== null}
                                {@render phaseRow(
                                    'Pulang',
                                    activeLog.clock_out_at,
                                    activeLog.clock_out_status,
                                    activeLog.clock_out_anomaly_flags,
                                )}
                            {/if}
                            {#if activeLog.late_minutes > 0 || activeLog.early_leave_minutes > 0}
                                <div class="flex flex-wrap gap-1 pt-0.5">
                                    {#if activeLog.late_minutes > 0}
                                        <span class={`${badgeBase} ${toneWarning}`}>
                                            Terlambat {activeLog.late_minutes} menit
                                        </span>
                                    {/if}
                                    {#if activeLog.early_leave_minutes > 0}
                                        <span class={`${badgeBase} ${toneWarning}`}>
                                            Pulang awal {activeLog.early_leave_minutes} menit
                                        </span>
                                    {/if}
                                </div>
                            {/if}
                        </div>
                    </div>
                </div>
            {:else if rejectedLog !== null}
                <div class="mt-2.5 border-t border-white/12 pt-2.5">
                    <div class="rounded-lg bg-white/95 p-2 text-stone-900">
                        <div class="space-y-1.5">
                            {@render phaseRow(
                                'Masuk',
                                rejectedLog.clock_in_at,
                                rejectedLog.clock_in_status,
                                rejectedLog.clock_in_anomaly_flags,
                            )}
                            {#if rejectedLog.clock_out_at !== null || rejectedLog.clock_out_status !== null}
                                {@render phaseRow(
                                    'Pulang',
                                    rejectedLog.clock_out_at,
                                    rejectedLog.clock_out_status,
                                    rejectedLog.clock_out_anomaly_flags,
                                )}
                            {/if}
                        </div>
                    </div>
                </div>
            {/if}
        </div>

        <div
            class="relative mt-2.5 flex items-center justify-between gap-2 rounded-xl border border-white/12 bg-white/8 px-3 py-2 text-[11px]"
        >
            <div class="flex min-w-0 items-center gap-2.5">
                {#if refreshingGps}
                    <span
                        class="relative flex size-2.5 shrink-0 items-center justify-center"
                        aria-hidden="true"
                    >
                        <span
                            class="animate-radar-pulse absolute inline-flex size-full rounded-full bg-amber-300"
                        ></span>
                        <span
                            class="relative inline-flex size-2 rounded-full bg-amber-300"
                        ></span>
                    </span>
                {:else}
                    <span
                        class="size-2 shrink-0 rounded-full {gpsConsoleState.dotClass}"
                        aria-hidden="true"
                    ></span>
                {/if}
                <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-1.5">
                        <p class="truncate font-medium text-white">
                            {refreshingGps
                                ? 'Memperbarui lokasi GPSÃ¢â‚¬Â¦'
                                : gpsConsoleState.label}
                        </p>
                        {#if !refreshingGps && gpsRefreshNotice}
                            <span
                                role="status"
                                class="inline-flex items-center gap-1 rounded-full px-1.5 py-0.5 text-[10px] font-medium whitespace-nowrap {gpsRefreshNotice.type ===
                                'success'
                                    ? 'animate-pop-in bg-emerald-400/20 text-emerald-200'
                                    : 'animate-nudge-x bg-red-400/20 text-red-200'}"
                            >
                                {#if gpsRefreshNotice.type === 'success'}
                                    <CircleCheck
                                        class="animate-check-pop size-2.5"
                                    />
                                {/if}
                                {gpsRefreshNotice.text}
                            </span>
                        {/if}
                    </div>
                    <p
                        class="font-mono text-[10px] tabular-nums text-[#F0EFEC]/70"
                    >
                        Akurasi {accuracyM !== null
                            ? `${Math.round(accuracyM)} m`
                            : '-'} / Radius {office.radius_m} m
                        {#if lastGpsUpdatedAt !== null}
                            Ã‚Â· Diperbarui {lastGpsUpdatedAt}
                        {/if}
                    </p>
                    {#if !refreshingGps && gps?.status === 'PERMISSION_DENIED'}
                        <p class="mt-0.5 text-[10px] leading-snug text-red-200">
                            Tahan tombol muat ulang 3 detik untuk cek &amp; atur
                            izin lokasi GPS.
                        </p>
                    {/if}
                </div>
            </div>
            <button
                type="button"
                class="relative flex min-h-11 shrink-0 cursor-pointer items-center justify-center gap-1.5 overflow-hidden rounded-lg border border-white/15 bg-white/10 text-[11px] font-medium text-[#F0EFEC] select-none touch-manipulation transition hover:bg-white/18 active:scale-95 disabled:opacity-60 {holdingGps
                    ? 'ring-2 ring-amber-300/70'
                    : ''} {refreshingGps ? 'px-2.5' : 'min-w-11'}"
                aria-label="Muat ulang GPS (tahan 3 detik untuk cek izin)"
                disabled={refreshingGps || submitting}
                onpointerdown={startGpsHold}
                onpointerup={clearHoldTimer}
                onpointercancel={clearHoldTimer}
                onpointerleave={clearHoldTimer}
                oncontextmenu={(e) => e.preventDefault()}
                onclick={handleReloadButtonClick}
            >
                <RefreshCw
                    class="size-3.5 {refreshingGps ? 'animate-spin' : ''}"
                />
                {#if refreshingGps}
                    <span>MemuatÃ¢â‚¬Â¦</span>
                {/if}
                {#if holdingGps}
                    <span
                        class="animate-hold-fill pointer-events-none absolute inset-x-1 bottom-1 h-0.5 origin-left rounded-full bg-amber-300"
                        aria-hidden="true"
                    ></span>
                {/if}
            </button>
        </div>

        <div class="relative mt-3 grid grid-cols-2 gap-2">
            <button
                type="button"
                class="flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-xl px-3 text-sm font-semibold transition active:scale-[0.98] disabled:cursor-not-allowed {canClockIn
                    ? 'bg-[#FFFDF9] text-[#4E2E17] shadow-xs hover:bg-[#F0EFEC]'
                    : 'border border-white/15 bg-white/8 text-white/45'}"
                disabled={!canClockIn}
                onclick={openAttendance}
            >
                <LogIn class="size-4 shrink-0" />
                <span>{rejectedLog !== null && !isClockOutMode ? 'Absen Ulang' : 'Clock-In'}</span>
            </button>
            <button
                type="button"
                class="flex min-h-12 cursor-pointer items-center justify-center gap-2 rounded-xl px-3 text-sm font-semibold transition active:scale-[0.98] disabled:cursor-not-allowed {canClockOut
                    ? 'bg-[#FFFDF9] text-[#4E2E17] shadow-xs hover:bg-[#F0EFEC]'
                    : 'border border-white/15 bg-white/8 text-white/45'}"
                disabled={!canClockOut}
                onclick={openAttendance}
            >
                <LogOut class="size-4 shrink-0" />
                <span>Clock-Out</span>
            </button>
        </div>
    </section>

    {#if feedback && !sheetOpen}
        <StatusNotificationCard
            status={feedback.type}
            title={feedback.type === 'success' ? 'Berhasil' : 'Absensi Gagal'}
            message={feedback.message}
            compact
            onDismiss={() => {
                feedback = null;
            }}
        />
    {/if}

    {#if dinasLuar !== null}
        <div
            class="animate-pop-in rounded-xl border border-blue-300 bg-blue-50 p-3 text-xs leading-snug text-blue-900"
        >
            <p class="font-semibold">
                {dinasLuar.status === 'PENDING'
                    ? 'Dinas luar menunggu persetujuan'
                    : 'Dinas luar disetujui'}
            </p>
            <p class="mt-0.5 text-blue-800">
                {dinasLuar.destination_location}, mulai
                <span class="font-mono font-semibold tabular-nums">
                    {dinasLuar.scheduled_start_time.slice(0, 5)}
                </span>
                {timezoneLabel(office.timezone)}. Batas radius kantor dibuka dan
                absen Anda akan dicek HR.
            </p>
        </div>
    {/if}

    {#if isDayOff}
        <div
            class="rounded-xl border border-stone-300 bg-stone-100 p-3 text-xs leading-snug text-stone-700"
        >
            Hari ini jadwal libur Anda. Anda tetap dapat absen lembur untuk
            dicek HR.
        </div>
    {/if}

    {#if rejectedLog !== null && !isFinishedToday}
        <section
            class="animate-nudge-x rounded-xl border border-red-300 bg-red-50 p-3"
        >
            <p
                class="flex items-center gap-1.5 text-sm font-semibold text-red-800"
            >
                <AlertTriangle class="size-4 shrink-0" />
                Clock-In Ditolak HR
            </p>
            <p class="mt-1 text-[13px] leading-snug text-red-800">
                Alasan: {rejectedLog.clock_in_reject_reason ?? '-'}
            </p>
            {#if rejectedLog.clock_out_reject_reason !== null}
                <p class="mt-1 text-[12px] leading-snug text-red-800">
                    Clock-Out: {rejectedLog.clock_out_reject_reason}
                </p>
            {/if}
            <p class="mt-1.5 text-[11px] leading-snug text-red-700">
                Percobaan #{rejectedLog.attempt_no}.
                {#if canRetryRejected}
                    Anda bisa absen ulang sampai pukul
                    <span class="font-mono font-semibold tabular-nums">
                        {formatTime(effectiveRetryDeadlineIso)}
                    </span>.
                {:else}
                    Waktu absen ulang sudah habis. Hubungi HR untuk koreksi.
                {/if}
            </p>
        </section>
    {/if}

    {#if hasApprovedTimeOff}
        <section
            class="rounded-xl border border-stone-300 bg-stone-100 p-3.5 text-sm text-stone-700"
        >
            <p class="font-semibold text-stone-900">Absen dikunci</p>
            <p class="mt-1 text-xs leading-snug">
                Anda sedang Cuti, Izin, atau Sakit hari ini, jadi absen tidak
                diperlukan.
            </p>
        </section>
    {:else if isMissedClockOut}
        <section
            class="rounded-xl border p-3 {isClockOutRejected
                ? 'animate-nudge-x border-red-300 bg-red-50'
                : 'border-yellow-300 bg-yellow-50'}"
        >
            <p
                class="flex items-center gap-1.5 text-sm font-semibold {isClockOutRejected
                    ? 'text-red-800'
                    : 'text-yellow-900'}"
            >
                <AlertTriangle class="size-4 shrink-0" />
                Sesi ditutup otomatis
            </p>
            <p
                class="mt-1 text-[13px] leading-snug {isClockOutRejected
                    ? 'text-red-800'
                    : 'text-yellow-800'}"
            >
                Anda belum Clock-Out sampai batas
                <span class="font-mono font-semibold tabular-nums">
                    {formatTime(closeDeadlineIso)}
                </span>. HR akan menetapkan jam pulang Anda.
            </p>
            {#if isClockOutRejected}
                <p class="mt-1 text-[12px] font-medium leading-snug text-red-800">
                    Clock-Out ditolak: {activeLog?.clock_out_reject_reason ?? '-'}
                </p>
            {/if}
        </section>
    {:else if isFinishedToday}
        <section
            class="rounded-xl border p-3 text-[13px] leading-snug {isClockOutRejected
                ? 'animate-nudge-x border-red-300 bg-red-50 text-red-800'
                : 'animate-pop-in border-green-300 bg-green-50 text-green-800'}"
        >
            {#if isClockOutRejected}
                <p class="flex items-center gap-1.5 font-semibold">
                    <AlertTriangle class="size-4 shrink-0" />
                    Clock-Out ditolak HR
                </p>
                <p class="mt-1">
                    Alasan: {activeLog?.clock_out_reject_reason ?? '-'}.
                    Hubungi HR untuk koreksi.
                </p>
            {:else}
                <p class="flex items-center gap-1.5 font-semibold">
                    <CircleCheck
                        class="animate-check-pop size-4 shrink-0 text-green-700"
                    />
                    Absensi hari ini sudah tercatat
                </p>
                <p class="mt-1 font-mono text-xs tabular-nums">
                    Masuk {formatTime(activeLog?.clock_in_at ?? null)} &rarr;
                    Pulang {formatTime(activeLog?.clock_out_at ?? null)}
                </p>
            {/if}
        </section>
    {:else if isClockInRejectedActive}
        <section
            class="animate-nudge-x rounded-xl border border-red-300 bg-red-50 p-3 text-[13px] leading-snug text-red-800"
        >
            <p class="flex items-center gap-1.5 font-semibold">
                <AlertTriangle class="size-4 shrink-0" />
                Clock-In ditolak HR
            </p>
            <p class="mt-1">
                Alasan: {activeLog?.clock_in_reject_reason ?? '-'}. Hubungi HR
                untuk koreksi.
            </p>
        </section>
    {:else if rejectedLog !== null && !canRetryRejected}
        <p
            class="rounded-xl border border-stone-300 bg-stone-100 p-3 text-[13px] leading-snug text-stone-700"
        >
            Waktu absen ulang sudah habis. Hubungi HR untuk koreksi.
        </p>
    {/if}

    <section
        class="rounded-2xl border border-stone-200/90 bg-white p-3.5 shadow-xs"
    >
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-sm font-semibold text-stone-900">
                Riwayat 7 Hari Terakhir
            </h2>
            <span
                class="rounded-full bg-stone-100 px-2 py-0.5 font-mono text-[11px] tabular-nums text-stone-600"
            >
                {recentLogs.length} catatan
            </span>
        </div>

        {#if recentLogs.length === 0}
            <p class="mt-2.5 text-xs text-stone-500">
                Belum ada absensi dalam 7 hari terakhir.
            </p>
        {:else}
            <div class="mt-2.5 divide-y divide-stone-100">
                {#each recentLogs as log (log.id)}
                    {@const inMeta = verificationMeta(log.clock_in_status)}
                    {@const outMeta =
                        log.clock_out_status !== null
                            ? verificationMeta(log.clock_out_status)
                            : null}
                    {@const dateParts = shortDateParts(log.date)}
                    <div class="flex items-start gap-3 py-2.5 first:pt-0 last:pb-0">
                        <div
                            class="w-11 shrink-0 rounded-lg bg-[#F0EFEC]/80 py-1.5 text-center"
                        >
                            <p
                                class="font-mono text-sm leading-none font-bold tabular-nums text-[#8B5A2B]"
                            >
                                {dateParts.day}
                            </p>
                            <p class="mt-0.5 text-[10px] font-medium text-[#8B5A2B]">
                                {dateParts.month}
                            </p>
                        </div>

                        <div class="min-w-0 flex-1">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p
                                        class="font-mono text-xs font-semibold tabular-nums text-stone-900"
                                    >
                                        {log.clock_in_at ?? '--:--'}
                                        <span class="mx-1 text-stone-400">&rarr;</span>
                                        {log.clock_out_at ?? '--:--'}
                                    </p>
                                    <p class="mt-0.5 text-[11px] text-stone-500">
                                        {log.shift ? `Shift ${log.shift}` : 'Hari Libur'}
                                        {#if log.attempt_no > 1}
                                            (Percobaan #{log.attempt_no})
                                        {/if}
                                    </p>
                                </div>
                                <div class="flex flex-wrap justify-end gap-1">
                                    <span class={inMeta.className}>
                                        {inMeta.label}
                                    </span>
                                    {#if outMeta}
                                        <span class={outMeta.className}>
                                            {outMeta.label}
                                        </span>
                                    {/if}
                                </div>
                            </div>
                            {#if recentFlags(log).length > 0}
                                <div class="mt-1.5 flex flex-wrap gap-1">
                                    {#each recentFlags(log) as flag (flag)}
                                        <span class={flagBadge(flag)}>
                                            {flagLabel(flag)}
                                        </span>
                                    {/each}
                                </div>
                            {/if}
                        </div>
                    </div>
                {/each}
            </div>
        {/if}

        <Link
            href="/attendance/history"
            class="mt-3 flex min-h-11 items-center justify-center gap-1 rounded-xl border border-stone-200 bg-stone-50 text-xs font-semibold text-stone-700 transition hover:border-[#8B5A2B]/40 hover:bg-[#F0EFEC]/50 hover:text-[#8B5A2B] active:scale-[0.99]"
        >
            <span>Lihat Semua Riwayat</span>
            <ChevronRight class="size-4" />
        </Link>
    </section>

    <Sheet bind:open={sheetOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-2xl p-4 pb-[calc(1rem_+_env(safe-area-inset-bottom))]"
        >
    {#if showForm}
        <section
            class="rounded-xl border border-stone-200 bg-white p-3.5 shadow-xs"
        >
            <div class="flex items-center justify-between gap-2 pr-8">
                <h2 class="text-sm font-semibold text-stone-900">
                    {formTitle}
                </h2>
                <span
                    class="rounded-full bg-stone-100 px-2 py-0.5 font-mono text-[11px] tabular-nums text-stone-600"
                >
                    Percobaan #{nextAttemptNo}
                </span>
            </div>

            <div class="mt-3 rounded-xl border border-stone-200 bg-stone-50 p-2.5">
                <div class="flex items-center justify-between gap-2">
                    <p
                        class="flex items-center gap-1 text-xs font-semibold text-stone-800"
                    >
                        <MapPin class="size-3.5 text-[#8B5A2B]" />
                        Lokasi GPS
                    </p>
                    <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        class="h-11 cursor-pointer active:scale-95"
                        disabled={refreshingGps || submitting}
                        onclick={() => void refreshGps(true)}
                    >
                        <RefreshCw
                            class="size-3.5 {refreshingGps
                                ? 'animate-spin'
                                : ''}"
                        />
                        Muat Ulang
                    </Button>
                </div>

                <div class="mt-2 grid grid-cols-3 gap-1.5 text-center">
                    <div class="rounded-lg border border-stone-200 bg-white p-1.5">
                        <p class="text-[10px] text-stone-500">Jarak</p>
                        <p
                            class="font-mono text-xs font-semibold tabular-nums text-stone-900"
                        >
                            {distanceM !== null
                                ? `${Math.round(distanceM)} m`
                                : '-'}
                        </p>
                    </div>
                    <div class="rounded-lg border border-stone-200 bg-white p-1.5">
                        <p class="text-[10px] text-stone-500">Akurasi</p>
                        <p
                            class="font-mono text-xs font-semibold tabular-nums text-stone-900"
                        >
                            {accuracyM !== null
                                ? `${Math.round(accuracyM)} m`
                                : '-'}
                        </p>
                    </div>
                    <div class="rounded-lg border border-stone-200 bg-white p-1.5">
                        <p class="text-[10px] text-stone-500">Radius</p>
                        <p
                            class="font-mono text-xs font-semibold tabular-nums text-stone-900"
                        >
                            {office.radius_m} m
                        </p>
                    </div>
                </div>

                <p class="mt-2 text-[11px] leading-snug {gpsMeta.className}">
                    {gpsMeta.label}
                </p>

                {#if gps?.message && gps.status === 'POOR_ACCURACY'}
                    <p class="mt-1 text-[11px] leading-snug text-yellow-800">
                        {gps.message}
                    </p>
                {/if}
            </div>

            <div class="mt-3">
                <div class="mb-1.5 flex items-center justify-between gap-2">
                    <p class="text-xs font-semibold text-stone-800">
                        Foto Selfie
                        <span class="font-normal text-stone-500">
                            (kamera langsung)
                        </span>
                    </p>
                    {#if capturedPhoto !== null}
                        <span
                            class="animate-pop-in inline-flex items-center gap-1 rounded-full bg-green-50 px-2 py-0.5 font-mono text-[11px] font-medium tabular-nums text-green-700"
                        >
                            <CircleCheck class="animate-check-pop size-3" />
                            {Math.round(capturedPhoto.blob.size / 1024)} KB
                        </span>
                    {/if}
                </div>

                {#key cameraKey}
                    <LiveCameraCapture
                        facingMode="user"
                        autoStart
                        disabled={submitting}
                        onCapture={(payload) => {
                            capturedPhoto = payload;
                            pendingIdempotencyKey = null;
                            feedback = null;
                        }}
                    />
                {/key}
            </div>

            {#if isLateNow}
                <label
                    class="mt-3 flex items-start gap-2 rounded-xl border border-yellow-300 bg-yellow-50 p-2.5 text-[12px] leading-snug text-yellow-900"
                >
                    <input
                        type="checkbox"
                        bind:checked={latePermission}
                        class="mt-0.5 size-4"
                    />
                    <span>
                        <span class="font-semibold">Izin Masuk Siang</span>
                        (terlambat {lateMinutesNow} menit). Tulis alasan minimal
                        10 karakter agar dicek HR.
                    </span>
                </label>
            {/if}

            <div class="mt-3">
                <div class="flex items-center justify-between gap-2">
                    <label
                        for="attendance-notes"
                        class="text-xs font-semibold text-stone-800"
                    >
                        Catatan
                    </label>
                    {#if requiresNotes}
                        <span
                            class="font-mono text-[11px] font-medium tabular-nums {notes.trim().length >= 10
                                ? 'text-green-700'
                                : 'text-red-600'}"
                        >
                            Wajib ({notes.trim().length}/10 karakter)
                        </span>
                    {:else}
                        <span class="text-[11px] text-stone-500">Opsional</span>
                    {/if}
                </div>
                <textarea
                    id="attendance-notes"
                    bind:value={notes}
                    rows="2"
                    maxlength="500"
                    placeholder={notesPlaceholder}
                    class="mt-1 w-full rounded-xl border border-stone-300 bg-white p-2.5 text-sm leading-snug text-stone-900 placeholder:text-stone-400 focus:border-primary focus:outline-none focus:ring-2 focus:ring-primary/20"
                ></textarea>
                {#if notesReasons.length > 0}
                    <ul
                        class="mt-1 list-disc space-y-0.5 pl-4 text-[11px] leading-snug text-yellow-800"
                    >
                        {#each notesReasons as reason (reason)}
                            <li>{reason}</li>
                        {/each}
                    </ul>
                {/if}
            </div>

            {#if feedback?.type === 'error'}
                <div class="mt-3">
                    <StatusNotificationCard
                        status="error"
                        title="Absensi Gagal"
                        message={feedback.message}
                        compact
                    />
                </div>
            {/if}

            <Button
                type="button"
                class="mt-3 min-h-12 w-full cursor-pointer rounded-xl active:scale-[0.98]"
                disabled={submitDisabled}
                onclick={submitAttendance}
            >
                {submitting ? 'MemprosesÃ¢â‚¬Â¦' : buttonLabel}
            </Button>
            <p class="mt-1.5 text-center text-[10px] text-stone-500">
                Waktu mengikuti jam server {timezoneLabel(office.timezone)},
                {office.name}
            </p>
        </section>
    {/if}
        </SheetContent>
    </Sheet>
</div>
