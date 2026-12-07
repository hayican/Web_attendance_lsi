<script lang="ts">
    import { onDestroy, onMount, untrack } from 'svelte';
    import { SvelteURLSearchParams } from 'svelte/reactivity';
    import { Link, router } from '@inertiajs/svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import LogIn from '@lucide/svelte/icons/log-in';
    import LogOut from '@lucide/svelte/icons/log-out';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import Plus from '@lucide/svelte/icons/plus';
    import RefreshCw from '@lucide/svelte/icons/refresh-cw';
    import Store from '@lucide/svelte/icons/store';
    import AppHead from '@/components/AppHead.svelte';
    import LiveCameraCapture from '@/components/LiveCameraCapture.svelte';
    import { Button } from '@/components/ui/button';
    import { Input } from '@/components/ui/input';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import {
        isInAppBrowser,
        recommendedExternalBrowserInstruction,
    } from '@/lib/deviceCheck';
    import {
        type FreshGpsResult,
        readXsrfToken,
        requestFreshGps,
    } from '@/lib/gpsClient';
    import { timezoneLabel } from '@/lib/timezone';

    type VerificationStatus =
        | 'AUTO_APPROVED'
        | 'PENDING_REVIEW'
        | 'APPROVED'
        | 'REJECTED';

    type VisitStatus = 'IN_PROGRESS' | 'COMPLETED' | 'CANCELLED' | 'AUTO_CLOSED';

    type OutletItem = {
        id: number;
        code: string | null;
        name: string;
        address: string;
        radius_m: number;
        status: string;
        distance_m: number | null;
    };

    type ActiveVisit = {
        id: number;
        outlet_name: string;
        outlet_code: string | null;
        outlet_address: string;
        outlet_radius_m: number;
        outlet_timezone: string;
        visit_in_at: string | null;
        visit_in_time: string | null;
        verification_status: VerificationStatus;
        reject_reason: string | null;
        can_cancel: boolean;
        cancel_remaining_today: number;
    };

    type TodayVisit = {
        id: number;
        outlet_name: string;
        outlet_code: string | null;
        outlet_address: string;
        outlet_timezone: string;
        visit_in_time: string | null;
        visit_out_time: string | null;
        duration_minutes: number | null;
        activity_category_name: string | null;
        visit_notes: string | null;
        visit_in_notes: string | null;
        cancel_reason: string | null;
        visit_status: VisitStatus;
        verification_status: VerificationStatus;
        source: 'APP' | 'MANUAL_HR';
        reject_reason: string | null;
    };

    type RejectedOutlet = {
        id: number;
        name: string;
        address: string;
        reject_reason: string | null;
    };

    type SalesProps = {
        homeTimezone: string;
        todayDate: string;
        serverTimeIso: string;
        isDayOff?: boolean;
        hasApprovedTimeOff: boolean;
        rejectedOutlets: RejectedOutlet[];
        activeVisit: ActiveVisit | null;
        recentOutlets: OutletItem[];
        todayVisits: TodayVisit[];
        categories: {
            id: number;
            name: string;
            exempt_short_duration: boolean;
        }[];
    };

    let {
        homeTimezone,
        todayDate,
        serverTimeIso,
        isDayOff = false,
        hasApprovedTimeOff,
        rejectedOutlets,
        activeVisit,
        recentOutlets,
        todayVisits,
        categories,
    }: SalesProps = $props();

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';
    const toneSuccess =
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300';
    const toneWarning =
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    const toneError =
        'border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300';
    const toneInfo = 'border-primary/25 bg-muted text-primary';
    const toneNeutral = 'border-border bg-muted text-muted-foreground';

    let inAppWarning = $state(false);
    let gps = $state<FreshGpsResult | null>(null);
    let refreshingGps = $state(false);
    let outletsLoading = $state(true);
    let searchQuery = $state('');
    let searchResults = $state<OutletItem[]>([]);
    let selectedOutlet = $state<OutletItem | null>(null);
    let capturedPhoto = $state<{ blob: Blob; cameraToken: string } | null>(
        null,
    );
    let cameraKey = $state(0);
    let notes = $state('');
    let selectedCategoryId = $state<number | ''>('');
    let cancelReason = $state('');
    let visitInSheetOpen = $state(false);
    let visitOutSheetOpen = $state(false);
    let cancelSheetOpen = $state(false);
    let submitting = $state(false);
    let pendingVisitInKey = $state<string | null>(null);
    let pendingVisitOutKey = $state<string | null>(null);
    let feedback = $state<{ type: 'error' | 'success'; message: string } | null>(
        null,
    );
    let clockTickMs = $state(0);
    let clockOffsetMs = 0;
    let timer: ReturnType<typeof setInterval> | null = null;
    let nooOpen = $state(false);
    let nooName = $state('');
    let nooAddress = $state('');
    let nooTimezone = $state<string>('');
    let nooNearby = $state<OutletItem[] | null>(null);
    let wasAnySheetOpen = false;

    $effect(() => {
        const anyOpen =
            visitInSheetOpen || visitOutSheetOpen || cancelSheetOpen || nooOpen;
        if (wasAnySheetOpen && !anyOpen) {
            untrack(() => {
                if (feedback?.type === 'error') {
                    feedback = null;
                }
            });
        }
        wasAnySheetOpen = anyOpen;
    });

    const nowMs = $derived(
        clockTickMs !== 0
            ? clockTickMs
            : Number.isNaN(Date.parse(serverTimeIso))
              ? Date.now()
              : Date.parse(serverTimeIso),
    );

    const visitInStartMs = $derived(
        activeVisit?.visit_in_at ? Date.parse(activeVisit.visit_in_at) : null,
    );

    const elapsedLabel = $derived(
        visitInStartMs === null || Number.isNaN(visitInStartMs)
            ? '00:00:00'
            : formatElapsed(Math.max(0, nowMs - visitInStartMs)),
    );

    const canCancelNow = $derived(
        activeVisit !== null &&
            activeVisit.can_cancel &&
            activeVisit.cancel_remaining_today > 0 &&
            visitInStartMs !== null &&
            !Number.isNaN(visitInStartMs) &&
            nowMs - visitInStartMs <= 5 * 60 * 1000,
    );

    const gpsUnavailable = $derived(
        gps?.status === 'PERMISSION_DENIED' ||
            gps?.status === 'GPS_UNAVAILABLE',
    );

    const visitActionBlocked = $derived(inAppWarning || gpsUnavailable);

    const isOutletHardBlocked = $derived(
        selectedOutlet !== null &&
            selectedOutlet.distance_m !== null &&
            selectedOutlet.distance_m > Math.max(200, selectedOutlet.radius_m),
    );

    const rejectedTodayVisits = $derived(
        todayVisits.filter((visit) => visit.verification_status === 'REJECTED'),
    );

    const visitInNotesRequired = $derived.by(() => {
        if (selectedOutlet === null) {
            return false;
        }

        if (isDayOff || selectedOutlet.status !== 'ACTIVE') {
            return true;
        }

        if (
            selectedOutlet.distance_m !== null &&
            selectedOutlet.distance_m > selectedOutlet.radius_m
        ) {
            return true;
        }

        const accuracy = gps?.accuracyM ?? null;

        return accuracy !== null && (accuracy > selectedOutlet.radius_m || accuracy > 100);
    });

    const visitOutPoorAccuracy = $derived(
        activeVisit !== null &&
            gps?.accuracyM != null &&
            (gps.accuracyM > activeVisit.outlet_radius_m || gps.accuracyM > 100),
    );
    const activeVerification = $derived(
        activeVisit !== null ? verificationMeta(activeVisit.verification_status) : null,
    );

    const dateLabel = $derived.by(() =>
        new Intl.DateTimeFormat('id-ID', {
            timeZone: homeTimezone,
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
        }).format(new Date(`${todayDate}T12:00:00Z`)),
    );

    const canVisitIn = $derived(
        !hasApprovedTimeOff && activeVisit === null && !inAppWarning,
    );
    const canVisitOut = $derived(activeVisit !== null && !inAppWarning);

    const completedVisitsCount = $derived(
        todayVisits.filter((visit) => visit.visit_status !== 'CANCELLED').length,
    );

    const summaryMeta = $derived.by<{ label: string; className: string }>(() => {
        if (activeVisit !== null) {
            return {
                label: 'Sedang berkunjung',
                className: `${badgeBase} ${toneInfo}`,
            };
        }

        if (hasApprovedTimeOff) {
            return {
                label: 'Cuti / Izin',
                className: `${badgeBase} ${toneNeutral}`,
            };
        }

        if (completedVisitsCount > 0) {
            return {
                label: `Sudah ${completedVisitsCount} kunjungan`,
                className: `${badgeBase} ${toneSuccess}`,
            };
        }

        return {
            label: 'Belum ada kunjungan',
            className: `${badgeBase} ${toneWarning}`,
        };
    });

    const outletHardBlockLimit = $derived(
        selectedOutlet !== null ? Math.max(200, selectedOutlet.radius_m) : 200,
    );

    const outletLocationMeta = $derived.by<{ label: string; className: string }>(
        () => {
            if (gps === null) {
                return {
                    label: 'Menunggu lokasi GPS…',
                    className: 'text-muted-foreground',
                };
            }

            if (gps.status === 'PERMISSION_DENIED') {
                return {
                    label: 'Izin lokasi ditolak. Aktifkan izin GPS di browser.',
                    className: 'font-medium text-red-700 dark:text-red-400',
                };
            }

            if (gps.status === 'GPS_UNAVAILABLE') {
                return {
                    label: 'GPS tidak tersedia. Pastikan GPS aktif lalu muat ulang.',
                    className: 'font-medium text-red-700 dark:text-red-400',
                };
            }

            if (gps.lat === null || gps.lng === null) {
                return {
                    label: 'Menunggu lokasi GPS…',
                    className: 'text-muted-foreground',
                };
            }

            if (selectedOutlet === null) {
                return {
                    label: 'Pilih toko dulu untuk cek jarak lokasi.',
                    className: 'text-muted-foreground',
                };
            }

            if (isOutletHardBlocked) {
                return {
                    label: `Di luar jangkauan (maks ${outletHardBlockLimit} m). Mendekat ke toko dulu.`,
                    className: 'font-medium text-red-700 dark:text-red-400',
                };
            }

            if (selectedOutlet.status !== 'ACTIVE') {
                return {
                    label: 'Toko baru menunggu cek HR. Wajib isi alasan minimal 10 karakter.',
                    className: 'font-medium text-amber-800 dark:text-amber-300',
                };
            }

            if (
                selectedOutlet.distance_m !== null &&
                selectedOutlet.distance_m > selectedOutlet.radius_m
            ) {
                return {
                    label: 'Di luar radius toko. Wajib isi alasan minimal 10 karakter.',
                    className: 'font-medium text-amber-800 dark:text-amber-300',
                };
            }

            const accuracy = gps.accuracyM ?? null;
            if (
                accuracy !== null &&
                (accuracy > selectedOutlet.radius_m || accuracy > 100)
            ) {
                return {
                    label: 'Sinyal GPS lemah. Wajib isi alasan minimal 10 karakter.',
                    className: 'font-medium text-amber-800 dark:text-amber-300',
                };
            }

            return {
                label: 'Di dalam radius toko.',
                className: 'font-medium text-emerald-700 dark:text-emerald-400',
            };
        },
    );

    function formatElapsed(ms: number): string {
        const totalSeconds = Math.floor(ms / 1000);
        const hours = Math.floor(totalSeconds / 3600);
        const minutes = Math.floor((totalSeconds % 3600) / 60);
        const seconds = totalSeconds % 60;

        return [hours, minutes, seconds]
            .map((part) => String(part).padStart(2, '0'))
            .join(':');
    }

    function outletStatusLabel(status: string): string {
        switch (status) {
            case 'ACTIVE':
                return 'Aktif';
            case 'PENDING_VERIFICATION':
                return 'Menunggu verifikasi';
            case 'INACTIVE':
                return 'Nonaktif';
            default:
                return status;
        }
    }

    function durationLabel(visit: TodayVisit): string {
        if (visit.duration_minutes !== null) {
            return `${visit.duration_minutes} mnt`;
        }

        return visit.visit_status === 'IN_PROGRESS' ? 'Sedang berkunjung' : '-';
    }

    function verificationMeta(status: VerificationStatus | null): {
        label: string;
        className: string;
    } {
        switch (status) {
            case 'AUTO_APPROVED':
                return {
                    label: 'Otomatis disetujui',
                    className: `${badgeBase} ${toneSuccess}`,
                };
            case 'APPROVED':
                return {
                    label: 'Disetujui',
                    className: `${badgeBase} ${toneSuccess}`,
                };
            case 'PENDING_REVIEW':
                return {
                    label: 'Menunggu cek HR',
                    className: `${badgeBase} ${toneWarning}`,
                };
            case 'REJECTED':
                return {
                    label: 'Ditolak',
                    className: `${badgeBase} ${toneError}`,
                };
            default:
                return { label: '-', className: `${badgeBase} ${toneNeutral}` };
        }
    }

    function visitStatusMeta(status: VisitStatus): {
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
                return {
                    label: 'Ditutup otomatis',
                    className: `${badgeBase} ${toneWarning}`,
                };
            default:
                return { label: status, className: `${badgeBase} ${toneNeutral}` };
        }
    }

    async function readJson(res: Response): Promise<{
        message?: string;
        errors?: Record<string, string[]>;
        duplicate_warning?: boolean;
        nearby_outlets?: OutletItem[];
    }> {
        try {
            return (await res.json()) as {
                message?: string;
                errors?: Record<string, string[]>;
                duplicate_warning?: boolean;
                nearby_outlets?: OutletItem[];
            };
        } catch {
            return {};
        }
    }

    function requestErrorMessage(
        res: Response,
        data: { message?: string; errors?: Record<string, string[]> },
        fallback: string,
    ): string {
        if (res.status === 419) {
            return 'Sesi berakhir. Muat ulang halaman lalu coba lagi.';
        }

        const first = data.errors ? Object.values(data.errors).flat()[0] : undefined;

        return first ?? data.message ?? fallback;
    }

    let lastGpsFetchedMs = $state<number | null>(null);

    async function refreshGps() {
        refreshingGps = true;

        try {
            gps = await requestFreshGps(
                selectedOutlet?.radius_m ?? activeVisit?.outlet_radius_m ?? 100,
            );
            lastGpsFetchedMs = Date.now();
        } finally {
            refreshingGps = false;
        }
    }

    async function loadOutlets() {
        outletsLoading = true;

        try {
            const params = new SvelteURLSearchParams();
            const query = searchQuery.trim();
            if (query !== '') {
                params.set('q', query);
            }
            if (gps !== null && gps.lat !== null && gps.lng !== null) {
                params.set('lat', String(gps.lat));
                params.set('lng', String(gps.lng));
            }

            const res = await fetch(
                `/attendance/sales/outlets?${params.toString()}`,
                {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                },
            );

            if (!res.ok) {
                feedback = {
                    type: 'error',
                    message: 'Gagal memuat daftar toko. Periksa koneksi.',
                };
                return;
            }

            const data = (await res.json()) as { outlets: OutletItem[] };
            searchResults = data.outlets;
            if (selectedOutlet !== null) {
                const updated = data.outlets.find(
                    (o) => o.id === selectedOutlet?.id,
                );
                if (updated) {
                    selectedOutlet = updated;
                }
            }
        } catch {
            feedback = {
                type: 'error',
                message: 'Gagal memuat daftar toko. Periksa koneksi.',
            };
        } finally {
            outletsLoading = false;
        }
    }

    async function refreshGpsAndOutlets() {
        await refreshGps();
        await loadOutlets();
    }

    function openVisitInSheet() {
        if (selectedOutlet === null) {
            return;
        }
        feedback = null;
        visitInSheetOpen = true;
        const isGpsStale =
            gps === null ||
            gps.status !== 'OK' ||
            lastGpsFetchedMs === null ||
            Date.now() - lastGpsFetchedMs > 30_000;
        if (isGpsStale && !refreshingGps) {
            void refreshGpsAndOutlets();
        }
    }

    function openVisitOutSheet() {
        feedback = null;
        visitOutSheetOpen = true;
    }

    async function submitNoo(confirmDuplicate: boolean) {
        if (submitting) {
            return;
        }

        if (nooName.trim() === '' || nooAddress.trim() === '') {
            feedback = {
                type: 'error',
                message: 'Nama dan alamat toko wajib diisi.',
            };
            return;
        }

        submitting = true;
        feedback = null;
        nooNearby = null;

        try {
            const fresh = await requestFreshGps(100);
            gps = fresh;

            if (
                fresh.lat === null ||
                fresh.lng === null ||
                fresh.accuracyM === null
            ) {
                feedback = {
                    type: 'error',
                    message:
                        fresh.message ?? 'Lokasi GPS belum siap. Muat ulang GPS.',
                };
                return;
            }

            if (fresh.accuracyM > 50) {
                feedback = {
                    type: 'error',
                    message:
                        'Akurasi GPS harus 50 m atau lebih baik untuk mengajukan toko baru. Pindah ke area terbuka lalu muat ulang GPS.',
                };
                return;
            }

            const res = await fetch('/attendance/sales/noo', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: JSON.stringify({
                    name: nooName.trim(),
                    address: nooAddress.trim(),
                    lat: fresh.lat,
                    lng: fresh.lng,
                    accuracy_m: fresh.accuracyM,
                    timezone: nooTimezone,
                    confirm_duplicate: confirmDuplicate,
                }),
            });

            const data = await readJson(res);

            if (res.status === 409 && data.duplicate_warning === true) {
                nooNearby = data.nearby_outlets ?? [];
                feedback = {
                    type: 'error',
                    message:
                        'Ada toko lain dalam radius 100 m. Cek daftar di bawah dulu sebelum tetap mengajukan.',
                };
                return;
            }

            if (!res.ok) {
                feedback = {
                    type: 'error',
                    message: requestErrorMessage(res, data, 'Gagal mengajukan toko baru.'),
                };
                return;
            }

            nooOpen = false;
            nooName = '';
            nooAddress = '';
            nooNearby = null;
            searchQuery = '';
            await loadOutlets();
            feedback = {
                type: 'success',
                message:
                    'Pengajuan toko baru terkirim. Menunggu cek HR.',
            };
        } catch {
            feedback = {
                type: 'error',
                message: 'Koneksi bermasalah. Silakan coba lagi.',
            };
        } finally {
            submitting = false;
        }
    }

    onMount(() => {
        inAppWarning = isInAppBrowser();
        nooTimezone =
            homeTimezone === 'Asia/Makassar' ? 'Asia/Makassar' : 'Asia/Jakarta';
        clockOffsetMs = Date.parse(serverTimeIso) - Date.now();
        clockTickMs = Date.now() + clockOffsetMs;
        timer = setInterval(() => {
            clockTickMs = Date.now() + clockOffsetMs;
        }, 1000);

        void refreshGpsAndOutlets();
    });

    onDestroy(() => {
        if (timer !== null) {
            clearInterval(timer);
            timer = null;
        }
    });

    async function submitVisitIn() {
        if (submitting) {
            return;
        }

        if (selectedOutlet === null) {
            feedback = { type: 'error', message: 'Pilih toko tujuan dulu.' };
            return;
        }

        if (capturedPhoto === null) {
            feedback = {
                type: 'error',
                message: 'Ambil foto selfie dulu pakai kamera sebelum Visit In.',
            };
            return;
        }

        if (visitInNotesRequired && notes.trim().length < 10) {
            feedback = {
                type: 'error',
                message:
                    'Tulis alasan Visit In minimal 10 karakter.',
            };
            return;
        }

        submitting = true;
        feedback = null;

        try {
            // PRD v8: token comes from the initial fix or Muat Ulang GPS, never silently at submit.
            const fresh = gps;

            if (
                fresh === null ||
                fresh.gpsSessionToken === null ||
                fresh.lat === null ||
                fresh.lng === null
            ) {
                feedback = {
                    type: 'error',
                    message: 'Lokasi GPS belum siap. Muat ulang GPS.',
                };
                return;
            }

            if (
                fresh.accuracyM !== null &&
                (fresh.accuracyM > selectedOutlet.radius_m ||
                    fresh.accuracyM > 100) &&
                notes.trim().length < 10
            ) {
                feedback = {
                    type: 'error',
                    message:
                        'Sinyal GPS lemah. Tulis alasan Visit In minimal 10 karakter.',
                };
                return;
            }

            if (pendingVisitInKey === null) {
                pendingVisitInKey = crypto.randomUUID();
            }

            const form = new FormData();
            form.append('idempotency_key', pendingVisitInKey);
            form.append('outlet_location_id', String(selectedOutlet.id));
            form.append('lat', String(fresh.lat));
            form.append('lng', String(fresh.lng));
            form.append('accuracy_m', String(fresh.accuracyM ?? 0));
            form.append('gps_session_token', fresh.gpsSessionToken);
            form.append('camera_token', capturedPhoto.cameraToken);
            form.append('photo', capturedPhoto.blob, 'visit-in.jpg');
            if (notes.trim() !== '') {
                form.append('notes', notes.trim());
            }

            const res = await fetch('/attendance/sales/visit-in', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: form,
            });

            const data = await readJson(res);

            if (!res.ok) {
                feedback = {
                    type: 'error',
                    message: requestErrorMessage(res, data, 'Visit In gagal.'),
                };
                return;
            }

            pendingVisitInKey = null;
            capturedPhoto = null;
            cameraKey += 1;
            notes = '';
            selectedOutlet = null;
            visitInSheetOpen = false;
            feedback = {
                type: 'success',
                message: 'Visit In berhasil dicatat.',
            };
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

    async function submitVisitOut() {
        if (submitting || activeVisit === null) {
            return;
        }

        if (selectedCategoryId === '') {
            feedback = {
                type: 'error',
                message: 'Pilih kategori aktivitas terlebih dahulu.',
            };
            return;
        }

        const minVisitOutNotes = visitOutPoorAccuracy ? 10 : 3;
        if (notes.trim().length < minVisitOutNotes) {
            feedback = {
                type: 'error',
                message: visitOutPoorAccuracy
                    ? 'Sinyal GPS lemah. Tulis catatan kunjungan minimal 10 karakter.'
                    : 'Catatan kunjungan wajib diisi minimal 3 karakter.',
            };
            return;
        }

        submitting = true;
        feedback = null;

        try {
            const fresh = gps;

            if (
                fresh === null ||
                fresh.gpsSessionToken === null ||
                fresh.lat === null ||
                fresh.lng === null
            ) {
                feedback = {
                    type: 'error',
                    message: 'Lokasi GPS belum siap. Muat ulang GPS.',
                };
                return;
            }
            if (pendingVisitOutKey === null) {
                pendingVisitOutKey = crypto.randomUUID();
            }

            const res = await fetch(
                `/attendance/sales/${activeVisit.id}/visit-out`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({
                        idempotency_key: pendingVisitOutKey,
                        activity_category_id: selectedCategoryId,
                        visit_notes: notes.trim(),
                        lat: fresh.lat,
                        lng: fresh.lng,
                        accuracy_m: fresh.accuracyM ?? 0,
                        gps_session_token: fresh.gpsSessionToken,
                    }),
                },
            );

            const data = await readJson(res);

            if (!res.ok) {
                feedback = {
                    type: 'error',
                    message: requestErrorMessage(res, data, 'Visit Out gagal.'),
                };
                return;
            }

            pendingVisitOutKey = null;
            notes = '';
            selectedCategoryId = '';
            visitOutSheetOpen = false;
            feedback = {
                type: 'success',
                message: 'Visit Out berhasil dicatat.',
            };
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

    function openCancelSheet() {
        visitOutSheetOpen = false;
        cancelReason = '';
        cancelSheetOpen = true;
        feedback = null;
    }

    async function cancelActiveVisit() {
        if (activeVisit === null || submitting) {
            return;
        }

        if (cancelReason.trim().length < 10) {
            feedback = {
                type: 'error',
                message: 'Alasan pembatalan wajib diisi minimal 10 karakter.',
            };
            return;
        }

        submitting = true;
        feedback = null;

        try {
            const res = await fetch(
                `/attendance/sales/${activeVisit.id}/cancel`,
                {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-XSRF-TOKEN': readXsrfToken(),
                    },
                    body: JSON.stringify({ cancel_reason: cancelReason.trim() }),
                },
            );

            const data = await readJson(res);

            if (!res.ok) {
                feedback = {
                    type: 'error',
                    message: requestErrorMessage(
                        res,
                        data,
                        'Gagal membatalkan Visit In.',
                    ),
                };
                return;
            }

            cancelSheetOpen = false;
            feedback = {
                type: 'success',
                message: 'Visit In dibatalkan.',
            };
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

<AppHead title="Kunjungan Sales" />

{#snippet gpsBox(radius: number | null, distance: number | null, meta: { label: string; className: string })}
    {@const accuracy = gps?.accuracyM ?? null}
    <div class="rounded-2xl border border-border bg-background p-3.5">
        <div class="flex items-center justify-between gap-2">
            <p class="flex items-center gap-1.5 text-xs font-medium text-foreground">
                <MapPin class="size-4 text-primary" strokeWidth={1.5} />
                Lokasi GPS
            </p>
            <Button
                type="button"
                size="sm"
                variant="outline"
                class="h-11 cursor-pointer rounded-[10px] bg-card active:scale-95"
                disabled={refreshingGps || outletsLoading || submitting}
                onclick={refreshGpsAndOutlets}
            >
                <RefreshCw
                    class="size-3.5 {refreshingGps ? 'animate-spin' : ''}"
                    strokeWidth={1.5}
                />
                Muat ulang
            </Button>
        </div>
        <div class="mt-3 grid grid-cols-3 gap-2 text-center">
            {#each [['Jarak', distance], ['Akurasi', accuracy], ['Radius', radius]] as [label, value] (label)}
                <div class="rounded-xl bg-card p-2.5">
                    <p class="text-[11px] text-muted-foreground">{label}</p>
                    <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                        {value !== null ? `${Math.round(Number(value))} m` : '-'}
                    </p>
                </div>
            {/each}
        </div>
        <p class="mt-2.5 text-xs leading-5 {meta.className}">{meta.label}</p>
        {#if gps?.message && gps.status === 'POOR_ACCURACY'}
            <p class="mt-1 text-xs leading-5 text-amber-800 dark:text-amber-300">{gps.message}</p>
        {/if}
    </div>
{/snippet}

<div class="flex flex-col gap-4">
    {#if inAppWarning}
        <div
            role="alert"
            class="animate-nudge-x rounded-2xl border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
        >
            <p class="flex items-center gap-2 font-medium">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Buka di browser utama
            </p>
            <p class="mt-1 text-xs leading-5">
                {recommendedExternalBrowserInstruction()}
            </p>
        </div>
    {/if}

    <section class="relative overflow-hidden rounded-[20px] bg-primary p-5 text-white">
        <div class="flex items-start justify-between gap-3">
            <div class="min-w-0">
                <p class="text-xs text-white/80">{dateLabel}</p>
                <h1 class="mt-1 text-xl leading-7 font-medium text-white">
                    {activeVisit ? 'Sedang berkunjung' : 'Kunjungan toko'}
                </h1>
            </div>
            <span class={summaryMeta.className}>{summaryMeta.label}</span>
        </div>

        {#if activeVisit}
            <div class="mt-4 rounded-2xl bg-black/15 p-3.5">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="text-sm font-medium text-white">
                            {activeVisit.outlet_name}
                        </p>
                        <p class="mt-0.5 text-xs text-white/75">
                            {activeVisit.outlet_code ?? 'Toko baru'}, {activeVisit.outlet_address}
                        </p>
                    </div>
                    {#if activeVerification}
                        <span class={activeVerification.className}>
                            {activeVerification.label}
                        </span>
                    {/if}
                </div>

                <div class="mt-3 grid grid-cols-2 gap-2.5">
                    <div class="rounded-xl bg-white/10 px-3.5 py-2.5">
                        <p class="text-[11px] text-white/70">Visit In</p>
                        <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                            {activeVisit.visit_in_time ?? '-'}
                            <span class="text-xs font-normal text-white/75">
                                {timezoneLabel(activeVisit.outlet_timezone)}
                            </span>
                        </p>
                    </div>
                    <div class="rounded-xl bg-white/10 px-3.5 py-2.5">
                        <p class="text-[11px] text-white/70">Durasi</p>
                        <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                            {elapsedLabel}
                        </p>
                    </div>
                </div>

                {#if activeVisit.reject_reason}
                    <p class="mt-2.5 rounded-xl bg-red-50 px-3 py-2 text-xs text-red-800 dark:bg-red-950/70 dark:text-red-200">
                        Ditolak HR: {activeVisit.reject_reason}
                    </p>
                {/if}

                <div class="mt-3 border-t border-white/15 pt-2.5">
                    {#if canCancelNow}
                        <div class="flex items-center justify-between gap-2">
                            <p class="text-[11px] text-white/75">
                                Sisa kuota batal hari ini:
                                <span class="font-medium tabular-nums text-white">
                                    {activeVisit.cancel_remaining_today}/3
                                </span>
                            </p>
                            <button
                                type="button"
                                class="cursor-pointer rounded-lg border border-white/20 bg-white/10 px-3 py-1.5 text-xs font-medium text-white transition-colors hover:bg-white/20 disabled:opacity-60"
                                disabled={submitting}
                                onclick={openCancelSheet}
                            >
                                Batalkan Visit In
                            </button>
                        </div>
                    {:else if activeVisit.cancel_remaining_today === 0}
                        <p class="text-[11px] text-white/70">
                            Kuota pembatalan Visit In hari ini sudah habis.
                        </p>
                    {:else}
                        <p class="text-[11px] text-white/70">
                            Batas pembatalan Visit In (5 menit) sudah terlewati.
                        </p>
                    {/if}
                </div>
            </div>
        {:else if selectedOutlet}
            <div class="mt-4 rounded-2xl bg-black/15 p-3.5">
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="text-[11px] text-white/70">Toko dipilih</p>
                        <p class="mt-0.5 text-sm font-medium text-white">
                            {selectedOutlet.name}
                        </p>
                        <p class="mt-0.5 text-xs text-white/75">
                            {selectedOutlet.code ?? 'Toko baru'}, {selectedOutlet.address}
                        </p>
                    </div>
                    {#if selectedOutlet.distance_m !== null}
                        <span class="shrink-0 rounded-full bg-white/15 px-2.5 py-1 text-xs font-medium tabular-nums text-white">
                            ±{Math.round(selectedOutlet.distance_m)} m
                        </span>
                    {/if}
                </div>
            </div>
        {:else}
            <div class="mt-4 flex items-center gap-3 rounded-2xl bg-black/15 px-3.5 py-3 text-xs text-white/80">
                <Store class="size-4 shrink-0 text-white/75" strokeWidth={1.5} />
                <span>Pilih toko tujuan di bawah untuk mulai Visit In.</span>
            </div>
        {/if}

        <div class="mt-4 grid grid-cols-2 gap-3">
            <button
                type="button"
                class="flex h-14 cursor-pointer items-center justify-center gap-2 rounded-[10px] px-4 text-sm font-medium transition-[background-color,transform] active:scale-[0.98] disabled:cursor-not-allowed {canVisitIn && selectedOutlet !== null
                    ? 'bg-white text-[#4E2E17] hover:bg-white/90'
                    : 'border border-white/15 bg-white/10 text-white/50'}"
                disabled={!canVisitIn || selectedOutlet === null}
                onclick={openVisitInSheet}
            >
                <LogIn class="size-4 shrink-0" strokeWidth={1.5} />
                <span>Visit In</span>
            </button>
            <button
                type="button"
                class="flex h-14 cursor-pointer items-center justify-center gap-2 rounded-[10px] px-4 text-sm font-medium transition-[background-color,transform] active:scale-[0.98] disabled:cursor-not-allowed {canVisitOut
                    ? 'bg-white text-[#4E2E17] hover:bg-white/90'
                    : 'border border-white/15 bg-white/10 text-white/50'}"
                disabled={!canVisitOut}
                onclick={openVisitOutSheet}
            >
                <LogOut class="size-4 shrink-0" strokeWidth={1.5} />
                <span>Visit Out</span>
            </button>
        </div>
    </section>

    {#if feedback && !visitInSheetOpen && !visitOutSheetOpen && !cancelSheetOpen && !nooOpen}
        <div
            role={feedback.type === 'error' ? 'alert' : 'status'}
            class="rounded-2xl border p-4 text-xs leading-5 {feedback.type === 'error'
                ? 'border-red-200 bg-red-50 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300'
                : 'border-emerald-200 bg-emerald-50 text-emerald-900 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-200'}"
        >
            <p class="flex items-start gap-2">
                {#if feedback.type === 'error'}
                    <AlertTriangle class="mt-0.5 size-4 shrink-0" strokeWidth={1.5} />
                {:else}
                    <CircleCheck class="mt-0.5 size-4 shrink-0 text-success" strokeWidth={1.5} />
                {/if}
                <span>{feedback.message}</span>
            </p>
        </div>
    {/if}

    {#if isDayOff}
        <div class="rounded-2xl border border-border bg-card p-4 text-xs leading-5 text-muted-foreground">
            Hari ini jadwal libur Anda. Anda tetap bisa Visit In dan akan dicek HR.
        </div>
    {/if}

    {#if hasApprovedTimeOff}
        <section class="rounded-2xl border border-border bg-card p-4 text-sm text-muted-foreground">
            <p class="font-medium text-foreground">Kunjungan dikunci</p>
            <p class="mt-1 text-xs leading-5">
                Anda sedang Cuti, Izin, atau Sakit hari ini, jadi kunjungan tidak diperlukan.
                {#if activeVisit}Anda tetap bisa Visit Out.{/if}
            </p>
        </section>
    {/if}

    {#if !activeVisit && !hasApprovedTimeOff}
        <section class="rounded-2xl border border-border bg-card p-4">
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-base font-medium text-foreground">Pilih toko</h2>
                <button
                    type="button"
                    class="inline-flex h-9 cursor-pointer items-center gap-1 rounded-[10px] border border-border bg-background px-3 text-xs font-medium text-foreground transition-colors hover:bg-muted"
                    onclick={() => {
                        nooOpen = true;
                        nooNearby = null;
                        feedback = null;
                    }}
                >
                    <Plus class="size-3.5" strokeWidth={1.5} />
                    Toko baru
                </button>
            </div>

            <div class="mt-3 flex gap-2">
                <Input
                    class="h-11 rounded-[10px] bg-background"
                    bind:value={searchQuery}
                    maxlength={100}
                    placeholder="Cari nama, kode, atau alamat toko"
                    onkeydown={(event) => {
                        if (event.key === 'Enter') {
                            event.preventDefault();
                            void loadOutlets();
                        }
                    }}
                />
                <Button
                    type="button"
                    variant="outline"
                    class="h-11 shrink-0 cursor-pointer rounded-[10px]"
                    disabled={outletsLoading}
                    onclick={loadOutlets}
                >
                    {outletsLoading ? 'Memuat…' : 'Cari'}
                </Button>
                <Button
                    type="button"
                    variant="outline"
                    size="icon"
                    class="size-11 shrink-0 cursor-pointer rounded-[10px]"
                    aria-label="Muat ulang GPS dan jarak toko"
                    disabled={refreshingGps || outletsLoading}
                    onclick={refreshGpsAndOutlets}
                >
                    <RefreshCw
                        class="size-4 {refreshingGps ? 'animate-spin' : ''}"
                        strokeWidth={1.5}
                    />
                </Button>
            </div>

            {#if recentOutlets.length > 0}
                <div class="mt-3">
                    <p class="mb-2 text-xs text-muted-foreground">
                        Toko terakhir dikunjungi
                    </p>
                    <div class="flex gap-2 overflow-x-auto pb-1">
                        {#each recentOutlets.slice(0, 5) as outlet (outlet.id)}
                            {@const isSelected = selectedOutlet?.id === outlet.id}
                            <button
                                type="button"
                                class="shrink-0 cursor-pointer rounded-full border px-3 py-1.5 text-xs font-medium transition-colors {isSelected
                                    ? 'border-primary bg-primary text-white'
                                    : 'border-border bg-background text-foreground hover:bg-muted'}"
                                onclick={() => {
                                    selectedOutlet =
                                        searchResults.find((o) => o.id === outlet.id) ?? outlet;
                                    pendingVisitInKey = null;
                                }}
                            >
                                {outlet.name}
                            </button>
                        {/each}
                    </div>
                </div>
            {/if}

            <div class="mt-3">
                {#if outletsLoading && searchResults.length === 0}
                    <p class="py-4 text-center text-xs text-muted-foreground">
                        Memuat daftar toko terdekat…
                    </p>
                {:else if searchResults.length === 0}
                    <p class="py-4 text-center text-xs text-muted-foreground">
                        Toko tidak ditemukan. Cek kata kunci atau ajukan toko baru.
                    </p>
                {:else}
                    <div class="max-h-64 space-y-2 overflow-y-auto">
                        {#each searchResults as outlet (outlet.id)}
                            {@const isSelected = selectedOutlet?.id === outlet.id}
                            <button
                                type="button"
                                class="w-full cursor-pointer rounded-xl border p-3 text-left transition-colors {isSelected
                                    ? 'border-primary bg-primary/5'
                                    : 'border-border bg-card hover:bg-muted/50'}"
                                onclick={() => {
                                    selectedOutlet = outlet;
                                    pendingVisitInKey = null;
                                }}
                            >
                                <div class="flex items-start justify-between gap-2">
                                    <p class="text-sm font-medium text-foreground">
                                        {outlet.name}
                                    </p>
                                    {#if outlet.distance_m !== null}
                                        <span class="shrink-0 text-xs font-medium tabular-nums {isSelected ? 'text-primary' : 'text-muted-foreground'}">
                                            ±{Math.round(outlet.distance_m)} m
                                        </span>
                                    {/if}
                                </div>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    {outlet.code ?? 'Toko baru'}, radius
                                    <span class="tabular-nums">{outlet.radius_m} m</span>,
                                    {outletStatusLabel(outlet.status)}
                                </p>
                                <p class="mt-0.5 text-xs text-muted-foreground">
                                    {outlet.address}
                                </p>
                            </button>
                        {/each}
                    </div>
                {/if}
            </div>
        </section>
    {/if}

    {#if rejectedTodayVisits.length > 0}
        <section class="animate-nudge-x rounded-2xl border border-red-200 bg-red-50 p-4 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
            <p class="flex items-center gap-2 text-sm font-medium">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Kunjungan hari ini ditolak HR
            </p>
            {#each rejectedTodayVisits as rejected (rejected.id)}
                <div class="mt-2 border-t border-red-200 pt-2 first:border-t-0 first:pt-0 dark:border-red-800/60">
                    <p class="text-sm font-medium">{rejected.outlet_name}</p>
                    {#if rejected.reject_reason}
                        <p class="text-xs leading-5">Alasan: {rejected.reject_reason}</p>
                    {/if}
                </div>
            {/each}
            <p class="mt-2 text-xs text-red-700 dark:text-red-400">
                Anda tetap bisa lanjut ke toko lain, atau hubungi HR untuk koreksi.
            </p>
        </section>
    {/if}

    {#if rejectedOutlets.length > 0}
        <section class="animate-nudge-x rounded-2xl border border-red-200 bg-red-50 p-4 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
            <p class="flex items-center gap-2 text-sm font-medium">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Pengajuan toko ditolak HR
            </p>
            {#each rejectedOutlets as rejected (rejected.id)}
                <div class="mt-2 border-t border-red-200 pt-2 first:border-t-0 first:pt-0 dark:border-red-800/60">
                    <p class="text-sm font-medium">{rejected.name}</p>
                    <p class="text-xs leading-5">{rejected.address}</p>
                    {#if rejected.reject_reason}
                        <p class="text-xs leading-5">Alasan: {rejected.reject_reason}</p>
                    {/if}
                </div>
            {/each}
        </section>
    {/if}

    <section class="rounded-2xl border border-border bg-card p-4">
        <div class="flex items-center justify-between gap-2">
            <h2 class="text-base font-medium text-foreground">Aktivitas hari ini</h2>
            <span class="text-xs tabular-nums text-muted-foreground">
                {todayVisits.length} catatan
            </span>
        </div>
        {#if todayVisits.length === 0}
            <p class="mt-3 text-xs text-muted-foreground">
                Belum ada kunjungan hari ini.
            </p>
        {:else}
            <div class="mt-3 divide-y divide-border">
                {#each todayVisits as visit (visit.id)}
                    {@const statusMeta = visitStatusMeta(visit.visit_status)}
                    {@const verifMeta = verificationMeta(visit.verification_status)}
                    <div class="py-3 first:pt-0 last:pb-0">
                        <div class="flex flex-wrap items-center gap-1.5">
                            <span class={statusMeta.className}>{statusMeta.label}</span>
                            <span class={verifMeta.className}>{verifMeta.label}</span>
                            {#if visit.source === 'MANUAL_HR'}
                                <span class="{badgeBase} {toneInfo}">Input manual HR</span>
                            {/if}
                        </div>
                        <p class="mt-1.5 text-sm font-medium text-foreground">
                            {visit.outlet_name}
                        </p>
                        <p class="mt-0.5 text-xs text-muted-foreground">
                            {visit.outlet_code ?? 'Toko baru'}, {visit.outlet_address}
                        </p>
                        <p class="mt-1 text-xs font-medium tabular-nums text-foreground">
                            In {visit.visit_in_time ?? '-'} {timezoneLabel(visit.outlet_timezone)}
                            <span class="mx-1 text-muted-foreground">&rarr;</span>
                            Out {visit.visit_out_time ?? '-'}
                            <span class="ml-1.5 font-normal text-muted-foreground">
                                ({durationLabel(visit)})
                            </span>
                        </p>
                        {#if visit.activity_category_name}
                            <p class="mt-1 text-xs text-muted-foreground">
                                Kategori: {visit.activity_category_name}
                            </p>
                        {/if}
                        {#if visit.visit_notes ?? visit.visit_in_notes}
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                {visit.visit_notes ?? visit.visit_in_notes}
                            </p>
                        {/if}
                        {#if visit.cancel_reason}
                            <p class="mt-0.5 text-xs text-muted-foreground">
                                Alasan batal: {visit.cancel_reason}
                            </p>
                        {/if}
                        {#if visit.reject_reason}
                            <p class="mt-0.5 text-xs text-red-700 dark:text-red-400">
                                Ditolak HR: {visit.reject_reason}
                            </p>
                        {/if}
                    </div>
                {/each}
            </div>
        {/if}
        <Link
            href="/attendance/history"
            class="mt-4 flex h-12 items-center justify-center gap-1.5 rounded-[10px] border border-border bg-muted/60 text-sm font-medium text-foreground transition-colors hover:bg-muted active:scale-[0.99]"
        >
            <span>Lihat semua riwayat</span>
            <ChevronRight class="size-4 text-muted-foreground" strokeWidth={1.5} />
        </Link>
    </section>

    <Sheet bind:open={visitInSheetOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            <div class="flex flex-col gap-4">
                <div class="pr-8">
                    <h2 class="text-base font-medium text-foreground">Visit In</h2>
                    {#if selectedOutlet}
                        <p class="mt-0.5 text-sm font-medium text-primary">
                            {selectedOutlet.name}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {selectedOutlet.code ?? 'Toko baru'}, {selectedOutlet.address}
                        </p>
                    {/if}
                </div>

                {@render gpsBox(
                    selectedOutlet?.radius_m ?? null,
                    selectedOutlet?.distance_m ?? null,
                    outletLocationMeta,
                )}

                <div>
                    <div class="mb-2 flex items-center justify-between gap-2">
                        <p class="text-xs font-medium text-foreground">
                            Foto selfie
                            <span class="font-normal text-muted-foreground">(kamera langsung)</span>
                        </p>
                        {#if capturedPhoto !== null}
                            <span class="animate-pop-in inline-flex items-center gap-1 rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-medium tabular-nums text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300">
                                <CircleCheck class="animate-check-pop size-3" strokeWidth={1.5} />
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
                                pendingVisitInKey = null;
                                feedback = null;
                            }}
                        />
                    {/key}
                </div>

                <div>
                    <div class="flex items-center justify-between gap-2">
                        <label for="visit-in-notes" class="text-xs font-medium text-foreground">
                            Catatan / alasan
                        </label>
                        {#if visitInNotesRequired}
                            <span
                                class="text-xs font-medium tabular-nums {notes.trim().length >= 10
                                    ? 'text-emerald-700 dark:text-emerald-400'
                                    : 'text-red-600 dark:text-red-400'}"
                            >
                                Wajib ({notes.trim().length}/10 karakter)
                            </span>
                        {:else}
                            <span class="text-xs text-muted-foreground">Opsional</span>
                        {/if}
                    </div>
                    <textarea
                        id="visit-in-notes"
                        bind:value={notes}
                        rows="2"
                        maxlength="500"
                        placeholder={visitInNotesRequired
                            ? 'Tulis alasan Visit In (min. 10 karakter)'
                            : 'Tulis catatan tambahan (opsional)'}
                        class="mt-1.5 w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                    ></textarea>
                </div>

                {#if feedback?.type === 'error'}
                    <p role="alert" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                        {feedback.message}
                    </p>
                {/if}

                <Button
                    type="button"
                    class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-white transition-colors hover:bg-[#4E2E17] active:scale-[0.98]"
                    disabled={selectedOutlet === null || submitting || visitActionBlocked || isOutletHardBlocked}
                    onclick={submitVisitIn}
                >
                    {#if submitting}
                        Memproses…
                    {:else if selectedOutlet !== null}
                        Kirim Visit In
                    {:else}
                        Pilih toko dulu
                    {/if}
                </Button>
            </div>
        </SheetContent>
    </Sheet>

    <Sheet bind:open={nooOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            <div class="flex flex-col gap-4">
                <div class="pr-8">
                    <h2 class="text-base font-medium text-foreground">Ajukan toko baru</h2>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        Lokasi toko dikunci dari GPS saat kirim (akurasi wajib 50 m atau lebih baik).
                    </p>
                </div>

                <div class="flex flex-col gap-3">
                    <div class="grid gap-1.5">
                        <label for="noo-name" class="text-xs font-medium text-foreground">Nama toko</label>
                        <Input
                            id="noo-name"
                            class="h-12 rounded-[10px] bg-background"
                            bind:value={nooName}
                            maxlength={150}
                            placeholder="Contoh: Toko Sumber Makmur"
                        />
                    </div>
                    <div class="grid gap-1.5">
                        <label for="noo-address" class="text-xs font-medium text-foreground">Alamat toko</label>
                        <textarea
                            id="noo-address"
                            bind:value={nooAddress}
                            rows="2"
                            maxlength="500"
                            placeholder="Tulis alamat lengkap toko"
                            class="w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                        ></textarea>
                    </div>
                    <div class="grid gap-1.5">
                        <label for="noo-timezone" class="text-xs font-medium text-foreground">Zona waktu</label>
                        <select
                            id="noo-timezone"
                            bind:value={nooTimezone}
                            class="h-12 rounded-[10px] border border-input bg-background px-3 text-sm text-foreground"
                        >
                            <option value="Asia/Jakarta">WIB</option>
                            <option value="Asia/Makassar">WITA</option>
                        </select>
                    </div>
                </div>

                {#if gps !== null && gps.accuracyM !== null && gps.accuracyM <= 50}
                    <p class="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-xs text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300">
                        Akurasi GPS
                        <span class="font-medium tabular-nums">±{Math.round(gps.accuracyM)} m</span>,
                        siap kunci lokasi.
                    </p>
                {:else}
                    <div class="flex flex-col gap-2.5 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200">
                        <p>
                            {#if gps?.accuracyM != null}
                                Akurasi GPS saat ini
                                <span class="font-medium tabular-nums">±{Math.round(gps.accuracyM)} m</span>
                                (lebih dari 50 m). Pindah ke area terbuka lalu muat ulang GPS.
                            {:else}
                                Lokasi GPS belum siap. Aktifkan GPS lalu muat ulang.
                            {/if}
                        </p>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            class="h-11 w-full cursor-pointer rounded-[10px] bg-card"
                            disabled={refreshingGps || submitting}
                            onclick={refreshGps}
                        >
                            {refreshingGps ? 'Memuat…' : 'Muat ulang GPS'}
                        </Button>
                    </div>
                {/if}

                {#if nooNearby !== null && nooNearby.length > 0}
                    <div class="rounded-xl border border-amber-200 bg-amber-50 p-3.5 text-xs text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200">
                        <p class="font-medium">Ada toko lain dalam radius 100 m:</p>
                        <ul class="mt-1.5 list-disc space-y-1 pl-4">
                            {#each nooNearby as near (near.id)}
                                <li><span class="font-medium">{near.name}</span>: {near.address}</li>
                            {/each}
                        </ul>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            class="mt-3 h-11 w-full cursor-pointer rounded-[10px] bg-card"
                            disabled={submitting || inAppWarning}
                            onclick={() => submitNoo(true)}
                        >
                            Tetap ajukan toko baru
                        </Button>
                    </div>
                {/if}

                {#if feedback?.type === 'error'}
                    <p role="alert" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                        {feedback.message}
                    </p>
                {/if}

                <Button
                    type="button"
                    class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-white transition-colors hover:bg-[#4E2E17]"
                    disabled={submitting || inAppWarning}
                    onclick={() => submitNoo(false)}
                >
                    {submitting ? 'Memproses…' : 'Kirim pengajuan toko baru'}
                </Button>
            </div>
        </SheetContent>
    </Sheet>

    {#if activeVisit}
        <Sheet bind:open={visitOutSheetOpen}>
            <SheetContent
                side="bottom"
                class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
            >
                <div class="flex flex-col gap-4">
                    <div class="pr-8">
                        <h2 class="text-base font-medium text-foreground">Visit Out</h2>
                        <p class="mt-0.5 text-sm font-medium text-primary">
                            {activeVisit.outlet_name}
                        </p>
                        <p class="text-xs text-muted-foreground">
                            {activeVisit.outlet_code ?? 'Toko baru'}, {activeVisit.outlet_address}
                        </p>
                    </div>

                    <div class="grid grid-cols-2 gap-2.5">
                        <div class="rounded-xl border border-border bg-background p-3">
                            <p class="text-[11px] text-muted-foreground">Visit In</p>
                            <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                                {activeVisit.visit_in_time ?? '-'} {timezoneLabel(activeVisit.outlet_timezone)}
                            </p>
                        </div>
                        <div class="rounded-xl border border-border bg-background p-3">
                            <p class="text-[11px] text-muted-foreground">Durasi</p>
                            <p class="mt-0.5 text-sm font-medium tabular-nums text-foreground">
                                {elapsedLabel}
                            </p>
                        </div>
                    </div>

                    {@render gpsBox(
                        activeVisit.outlet_radius_m,
                        null,
                        visitOutPoorAccuracy
                            ? { label: 'Sinyal GPS lemah. Wajib isi catatan minimal 10 karakter.', className: 'font-medium text-amber-800 dark:text-amber-300' }
                            : gpsUnavailable
                              ? { label: 'GPS tidak tersedia. Aktifkan GPS lalu muat ulang.', className: 'font-medium text-red-700 dark:text-red-400' }
                              : { label: 'Lokasi siap dikirim.', className: 'font-medium text-emerald-700 dark:text-emerald-400' },
                    )}

                    <div>
                        <label for="visit-out-category" class="text-xs font-medium text-foreground">
                            Kategori aktivitas
                        </label>
                        <select
                            id="visit-out-category"
                            bind:value={selectedCategoryId}
                            class="mt-1.5 h-12 w-full rounded-[10px] border border-input bg-background px-3 text-sm text-foreground"
                        >
                            <option value="">Pilih kategori aktivitas</option>
                            {#each categories as cat (cat.id)}
                                <option value={cat.id}>{cat.name}</option>
                            {/each}
                        </select>
                    </div>

                    <div>
                        <div class="flex items-center justify-between gap-2">
                            <label for="visit-out-notes" class="text-xs font-medium text-foreground">
                                Ringkasan hasil kunjungan
                            </label>
                            {#if visitOutPoorAccuracy}
                                <span
                                    class="text-xs font-medium tabular-nums {notes.trim().length >= 10
                                        ? 'text-emerald-700 dark:text-emerald-400'
                                        : 'text-amber-800 dark:text-amber-300'}"
                                >
                                    Wajib ({notes.trim().length}/10 karakter)
                                </span>
                            {/if}
                        </div>
                        <textarea
                            id="visit-out-notes"
                            bind:value={notes}
                            rows="3"
                            maxlength="1000"
                            placeholder={visitOutPoorAccuracy
                                ? 'Ringkasan hasil kunjungan dan alasan sinyal GPS lemah (min. 10 karakter)'
                                : 'Ringkasan hasil kunjungan (min. 3 karakter)'}
                            class="mt-1.5 w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                        ></textarea>
                    </div>

                    {#if feedback?.type === 'error'}
                        <p role="alert" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                            {feedback.message}
                        </p>
                    {/if}

                    <div class="flex flex-col gap-2.5">
                        <Button
                            type="button"
                            class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-white transition-colors hover:bg-[#4E2E17] active:scale-[0.98]"
                            disabled={submitting || visitActionBlocked}
                            onclick={submitVisitOut}
                        >
                            {submitting ? 'Memproses…' : 'Simpan Visit Out'}
                        </Button>

                        {#if canCancelNow}
                            <Button
                                type="button"
                                variant="outline"
                                class="h-12 w-full cursor-pointer rounded-[10px]"
                                disabled={submitting}
                                onclick={openCancelSheet}
                            >
                                Batalkan Visit In
                            </Button>
                        {/if}
                    </div>
                </div>
            </SheetContent>
        </Sheet>

        <Sheet bind:open={cancelSheetOpen}>
            <SheetContent
                side="bottom"
                class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
            >
                <div class="flex flex-col gap-4">
                    <div class="pr-8">
                        <h2 class="text-base font-medium text-foreground">Batalkan Visit In</h2>
                        <p class="mt-0.5 text-sm font-medium text-primary">
                            {activeVisit.outlet_name}
                        </p>
                        <p class="mt-0.5 text-xs text-muted-foreground">
                            Sisa kuota batal hari ini:
                            <span class="font-medium tabular-nums text-foreground">
                                {activeVisit.cancel_remaining_today ?? 0}/3
                            </span>
                        </p>
                    </div>

                    <textarea
                        bind:value={cancelReason}
                        rows="3"
                        maxlength="255"
                        placeholder="Alasan pembatalan (min. 10 karakter)"
                        class="w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                    ></textarea>

                    {#if feedback?.type === 'error'}
                        <p role="alert" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300">
                            {feedback.message}
                        </p>
                    {/if}

                    <Button
                        type="button"
                        variant="destructive"
                        class="h-14 w-full cursor-pointer rounded-[10px] text-base font-medium"
                        disabled={submitting}
                        onclick={cancelActiveVisit}
                    >
                        {submitting ? 'Memproses…' : 'Konfirmasi pembatalan'}
                    </Button>
                </div>
            </SheetContent>
        </Sheet>
    {/if}
</div>
