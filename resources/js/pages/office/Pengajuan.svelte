<script lang="ts">
    import { untrack } from 'svelte';
    import { fade, fly } from 'svelte/transition';
    import { page, router } from '@inertiajs/svelte';
    import AlertTriangle from '@lucide/svelte/icons/alert-triangle';
    import CalendarDays from '@lucide/svelte/icons/calendar-days';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import Clock from '@lucide/svelte/icons/clock';
    import FileText from '@lucide/svelte/icons/file-text';
    import Paperclip from '@lucide/svelte/icons/paperclip';
    import Plus from '@lucide/svelte/icons/plus';
    import Upload from '@lucide/svelte/icons/upload';
    import AppHead from '@/components/AppHead.svelte';
    import StatusNotificationCard from '@/components/StatusNotificationCard.svelte';
    import { Button } from '@/components/ui/button';
    import { Dialog, DialogContent } from '@/components/ui/dialog';
    import { Input } from '@/components/ui/input';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import { readXsrfToken } from '@/lib/gpsClient';
    import { notify } from '@/lib/statusNotify.svelte';

    type LeaveType = 'CUTI' | 'IZIN' | 'SAKIT';

    type LeaveDay = {
        id: number;
        leave_date: string;
        day_value: string | number;
        status: string;
        cancel_reason: string | null;
    };

    type LeaveRequestItem = {
        id: number;
        type: LeaveType;
        start_date: string;
        end_date: string;
        total_days: string | number;
        reason: string;
        status: string;
        reject_reason: string | null;
        reviewed_at: string | null;
        reviewer: { name: string } | null;
        days: LeaveDay[];
        attachment_url: string | null;
    };

    type LeaveCalendar = {
        max_date: string;
        work_dates: string[];
        published_dates: string[];
        requires_published_schedule: boolean;
        min_start_dates: {
            CUTI: string | null;
            IZIN: string;
            SAKIT: string;
        };
    };

    type AttendanceRequestType = 'BOTH' | 'CLOCK_OUT' | 'CLOCK_IN';
    type CalendarTone = 'green' | 'yellow' | 'red' | 'leave' | 'neutral';

    type CalendarDayItem = {
        date: string;
        tone: CalendarTone;
        label: string;
        can_request_attendance: boolean;
        suggested_request_type: AttendanceRequestType | null;
        allowed_request_types: AttendanceRequestType[];
        pending_request_id: number | null;
        shift_code?: string | null;
        shift_start?: string | null;
        shift_end?: string | null;
    };

    type AttendanceRequestItem = {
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
        reviewer: { id?: number; name: string } | null;
    };

    type LeaveProps = {
        office: {
            timezone: string;
        };
        balance: {
            year: number;
            base_quota: number;
            prorated_deduction: number;
            collective_leave_deduction: number;
            used_days: number;
            pending_days: number;
            adjustment_days: number;
            available_balance: number;
            eligible_for_annual_leave: boolean;
        };
        requests: LeaveRequestItem[];
        todayDate: string;
        calendar: LeaveCalendar;
        cutiDaysByMonth: Record<string, number>;
        attendanceRequests?: AttendanceRequestItem[];
        attendanceCalendarDays?: CalendarDayItem[];
    };

    type LeavePageProps = LeaveProps & {
        desktop?: boolean;
    };

    let {
        office,
        balance,
        requests,
        todayDate,
        calendar,
        cutiDaysByMonth,
        attendanceRequests = [],
        attendanceCalendarDays = [],
        desktop = false,
    }: LeavePageProps = $props();

    const badgeBase =
        'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[11px] font-medium whitespace-nowrap';
    const toneSuccess =
        'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300';
    const toneWarning =
        'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300';
    const toneError =
        'border-red-200 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300';
    const toneInfo = 'border-primary/25 bg-muted text-primary';
    const toneBrand = 'border-primary/30 bg-muted text-primary';
    const toneNeutral = 'border-border bg-muted text-muted-foreground';

    function typeMeta(type: LeaveType): { label: string; className: string } {
        switch (type) {
            case 'CUTI':
                return { label: 'Cuti Tahunan', className: `${badgeBase} ${toneBrand}` };
            case 'IZIN':
                return { label: 'Izin', className: `${badgeBase} ${toneInfo}` };
            case 'SAKIT':
                return { label: 'Sakit', className: `${badgeBase} ${toneError}` };
            default:
                return { label: type, className: `${badgeBase} ${toneNeutral}` };
        }
    }

    function statusMeta(status: string): { label: string; className: string } {
        switch (status) {
            case 'PENDING':
                return { label: 'Menunggu', className: `${badgeBase} ${toneWarning}` };
            case 'APPROVED':
                return { label: 'Disetujui', className: `${badgeBase} ${toneSuccess}` };
            case 'REJECTED':
                return { label: 'Ditolak', className: `${badgeBase} ${toneError}` };
            case 'PARTIALLY_CANCELLED':
                return { label: 'Sebagian dibatalkan', className: `${badgeBase} ${toneInfo}` };
            case 'CANCELLED':
                return { label: 'Dibatalkan', className: `${badgeBase} ${toneNeutral}` };
            default:
                return { label: status, className: `${badgeBase} ${toneNeutral}` };
        }
    }

    function formatDate(value: string | null | undefined): string {
        if (!value) {
            return '-';
        }

        const datePart = value.slice(0, 10);
        const [year, month, day] = datePart.split('-');

        return year && month && day ? `${day}-${month}-${year}` : value;
    }

    function formatDays(value: string | number): string {
        const days = Number(value);

        return Number.isInteger(days) ? String(days) : days.toFixed(1);
    }

    function formatMonth(value: string): string {
        return new Intl.DateTimeFormat('id-ID', {
            month: 'long',
            year: 'numeric',
            timeZone: office.timezone,
        }).format(new Date(`${value}-01T12:00:00Z`));
    }

    function eachDate(start: string, end: string): string[] {
        if (!start || !end || end < start) {
            return [];
        }

        const dates: string[] = [];
        const endMs = Date.parse(`${end}T12:00:00Z`);

        for (let ms = Date.parse(`${start}T12:00:00Z`); ms <= endMs; ms += 86_400_000) {
            dates.push(new Date(ms).toISOString().slice(0, 10));
        }
        return dates;
    }

    let formOpen = $state(false);
    let wasFormOpen = false;
    let type = $state<LeaveType>('IZIN');
    // svelte-ignore state_referenced_locally
    let startDate = $state(desktop ? todayDate : '');
    // svelte-ignore state_referenced_locally
    let endDate = $state(desktop ? todayDate : '');
    let reason = $state('');
    let attachment = $state<File | null>(null);
    let attachmentError = $state<string | null>(null);
    let fileInput = $state<HTMLInputElement | null>(null);
    let submitting = $state(false);
    let cancellingId = $state<number | null>(null);
    let cancelTarget = $state<LeaveRequestItem | null>(null);
    let formError = $state<string | null>(null);
    let pageFeedback = $state<{
        type: 'success' | 'error';
        message: string;
    } | null>(null);
    let serverWarnings = $state<string[]>([]);

    $effect(() => {
        const isOpen = formOpen;
        if (!desktop && wasFormOpen && !isOpen) {
            untrack(() => {
                formError = null;
            });
        }
        wasFormOpen = isOpen;
    });

    const typeOptions = $derived.by<
        { value: LeaveType; label: string; hint: string }[]
    >(() => {
        const options: { value: LeaveType; label: string; hint: string }[] = [];

        if (
            balance.eligible_for_annual_leave &&
            calendar.min_start_dates.CUTI !== null &&
            calendar.min_start_dates.CUTI <= calendar.max_date
        ) {
            options.push({
                value: 'CUTI',
                label: 'Cuti Tahunan',
                hint: 'Ajukan minimal H-3 hari kerja, batas normal 2 hari/bulan, tidak bisa mundur tanggal.',
            });
        }

        options.push({
            value: 'IZIN',
            label: 'Izin',
            hint: 'Maksimal 2 hari kerja, boleh susulan maksimal 2 hari kerja.',
        });

        options.push({
            value: 'SAKIT',
            label: 'Sakit',
            hint: 'Boleh susulan maksimal 2 hari kerja dan wajib lampirkan surat dokter (SKD).',
        });

        return options;
    });

    const selectedTypeHint = $derived(
        typeOptions.find((option) => option.value === type)?.hint ?? '',
    );

    const minStartDate = $derived(
        calendar.min_start_dates[type] ?? todayDate,
    );

    const selectedDates = $derived(eachDate(startDate, endDate));
    const previewCalendarDays = $derived(selectedDates.length);
    const workDateSet = $derived(new Set(calendar.work_dates));
    const publishedDateSet = $derived(new Set(calendar.published_dates));

    const previewWorkDates = $derived(
        selectedDates.filter((date) => workDateSet.has(date)),
    );
    const previewTotalDays = $derived(previewWorkDates.length);

    const unpublishedDates = $derived(
        calendar.requires_published_schedule
            ? selectedDates.filter((date) => !publishedDateSet.has(date))
            : [],
    );

    const monthlyUsage = $derived.by<Record<string, number>>(() => {
        if (type !== 'CUTI') {
            return {};
        }

        const usage: Record<string, number> = { ...cutiDaysByMonth };

        for (const date of previewWorkDates) {
            const month = date.slice(0, 7);
            usage[month] = (usage[month] ?? 0) + 1;
        }

        return usage;
    });

    const monthlyWarningMonths = $derived(
        Object.entries(monthlyUsage)
            .filter(([, value]) => value > 2)
            .map(([month]) => month),
    );

    const invalidRange = $derived(
        startDate === '' || endDate === '' || endDate < startDate,
    );
    const outsideAllowedWindow = $derived(
        startDate < minStartDate || endDate > calendar.max_date,
    );
    const noEffectiveDays = $derived(previewTotalDays <= 0);
    const exceedsBalance = $derived(
        type === 'CUTI' && previewTotalDays > balance.available_balance,
    );
    const izinTooLong = $derived(type === 'IZIN' && previewTotalDays > 2);
    const hasUnpublishedDates = $derived(unpublishedDates.length > 0);
    const reasonInvalid = $derived(reason.trim().length < 3);
    const attachmentMissing = $derived(
        type === 'SAKIT' && attachment === null,
    );
    const hasAttachment = $derived(attachment !== null);

    const canSubmit = $derived(
        !submitting &&
            !invalidRange &&
            !outsideAllowedWindow &&
            !noEffectiveDays &&
            !exceedsBalance &&
            !izinTooLong &&
            !hasUnpublishedDates &&
            !reasonInvalid &&
            !attachmentMissing &&
            attachmentError === null,
    );

    function chooseType(nextType: LeaveType) {
        type = nextType;
        formError = null;
        const nextMinDate =
            calendar.min_start_dates[nextType] ?? todayDate;
        startDate = nextMinDate;
        endDate = nextMinDate;

        if (nextType === 'CUTI') {
            clearAttachment();
        }
    }

    function openForm() {
        formOpen = true;
        pageFeedback = null;
        serverWarnings = [];
        formError = null;
        reason = '';
        clearAttachment();
        type = 'IZIN';
        startDate = todayDate;
        endDate = todayDate;
    }

    function clearAttachment() {
        attachment = null;
        attachmentError = null;

        if (fileInput) {
            fileInput.value = '';
        }
    }

    let leaveDragging = $state(false);
    let attDragging = $state(false);

    function applyLeaveFile(file: File | null, input?: HTMLInputElement | null) {
        attachmentError = null;

        if (file === null) {
            attachment = null;
            return;
        }

        if (file.size > 2 * 1024 * 1024) {
            attachment = null;
            attachmentError = 'Ukuran lampiran maksimal 2 MB.';
            if (input) input.value = '';
            return;
        }

        if (
            !['image/jpeg', 'image/png', 'application/pdf'].includes(
                file.type,
            )
        ) {
            attachment = null;
            attachmentError = 'Lampiran wajib berupa JPG, PNG, atau PDF.';
            if (input) input.value = '';
            return;
        }

        attachment = file;
    }

    function handleFileChange(event: Event) {
        const input = event.currentTarget as HTMLInputElement;
        applyLeaveFile(input.files?.[0] ?? null, input);
    }

    function handleLeaveDrop(event: DragEvent) {
        event.preventDefault();
        leaveDragging = false;
        applyLeaveFile(event.dataTransfer?.files?.[0] ?? null, fileInput);
    }

    async function submitLeave() {
        if (!canSubmit) {
            return;
        }

        submitting = true;
        formError = null;

        try {
            const form = new FormData();
            form.append('type', type);
            form.append('start_date', startDate);
            form.append('end_date', endDate);
            form.append('reason', reason.trim());

            if (
                (type === 'SAKIT' || type === 'IZIN') &&
                attachment !== null
            ) {
                form.append('attachment', attachment);
            }

            const res = await fetch('/leave', {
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
                monthly_limit_warning?: boolean;
                hr_conflict_warning?: boolean;
            };

            if (!res.ok) {
                const firstError = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                formError =
                    firstError ??
                    data.message ??
                    'Pengajuan gagal. Periksa kembali data Anda.';
                return;
            }

            serverWarnings = [];

            if (data.monthly_limit_warning) {
                serverWarnings.push(
                    'Cuti melebihi 2 hari/bulan. HR akan meminta konfirmasi sebelum menyetujui.',
                );
            }

            if (data.hr_conflict_warning) {
                serverWarnings.push(
                    'Pada tanggal itu, HR yang masuk kurang dari 2 orang sehingga persetujuan mungkin agak lama.',
                );
            }

            formOpen = false;
            pageFeedback = null;
            notify.success(
                'Pengajuan Terkirim',
                'Pengajuan terkirim. Menunggu cek HR.',
            );
            reason = '';
            clearAttachment();
            router.reload();
        } catch {
            formError = 'Koneksi bermasalah. Silakan coba lagi.';
        } finally {
            submitting = false;
        }
    }

    async function confirmCancelRequest() {
        if (cancelTarget === null || cancellingId !== null) {
            return;
        }

        const targetId = cancelTarget.id;
        cancellingId = targetId;
        pageFeedback = null;

        try {
            const res = await fetch(`/leave/${targetId}/cancel`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
            });

            if (!res.ok) {
                const data = (await res.json()) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                cancelTarget = null;
                pageFeedback = null;
                notify.error(
                    'Pembatalan Gagal',
                    (data.errors
                        ? Object.values(data.errors).flat()[0]
                        : null) ??
                        data.message ??
                        'Gagal membatalkan pengajuan.',
                );
                return;
            }

            cancelTarget = null;
            pageFeedback = null;
            notify.success(
                'Pengajuan Dibatalkan',
                'Pengajuan berhasil dibatalkan.',
            );
            router.reload();
        } catch {
            cancelTarget = null;
            pageFeedback = null;
            notify.error(
                'Koneksi Bermasalah',
                'Koneksi bermasalah. Silakan coba lagi.',
            );
        } finally {
            cancellingId = null;
        }
    }

    // --- Tab & Pengajuan Absensi ---
    type ActiveTab = 'cuti' | 'absensi';

    const attendanceModeOptions: {
        value: AttendanceRequestType;
        label: string;
    }[] = [
        { value: 'CLOCK_IN', label: 'Clock-In' },
        { value: 'CLOCK_OUT', label: 'Clock-Out' },
        { value: 'BOTH', label: 'Keduanya' },
    ];

    function parseInitialQuery(url: string): {
        tab: ActiveTab;
        date: string | null;
        type: AttendanceRequestType | null;
    } {
        const params = new URL(url, 'http://localhost').searchParams;
        const dateParam = params.get('date');
        const rawType = params.get('type');
        const validType: AttendanceRequestType | null =
            rawType === 'BOTH' ||
            rawType === 'CLOCK_IN' ||
            rawType === 'CLOCK_OUT'
                ? rawType
                : null;
        const tab: ActiveTab =
            params.get('tab') === 'absensi' || dateParam !== null
                ? 'absensi'
                : 'cuti';

        return { tab, date: dateParam, type: validType };
    }

    const initialQuery = parseInitialQuery(page.url);

    let activeTab = $state<ActiveTab>(initialQuery.tab);
    let attFormOpen = $state(false);
    let wasAttFormOpen = false;
    let attWorkDate = $state('');
    let attRequestType = $state<AttendanceRequestType>('BOTH');
    let attClockInTime = $state('');
    let attClockOutTime = $state('');
    let attReason = $state('');
    let attAttachment = $state<File | null>(null);
    let attAttachmentError = $state<string | null>(null);
    let attFileInput = $state<HTMLInputElement | null>(null);
    let attSubmitting = $state(false);
    let attFormError = $state<string | null>(null);
    let attCancelTarget = $state<AttendanceRequestItem | null>(null);
    let attCancellingId = $state<number | null>(null);
    let lastAppliedQueryKey = '';

    const requestableCalendarDays = $derived(
        attendanceCalendarDays.filter((d) => d.can_request_attendance),
    );

    const selectedAttDay = $derived(
        attendanceCalendarDays.find(
            (d) => d.date.slice(0, 10) === attWorkDate,
        ) ?? null,
    );

    const allowedAttTypes = $derived<AttendanceRequestType[]>(
        selectedAttDay?.allowed_request_types ?? [],
    );

    const needsClockIn = $derived(
        attRequestType === 'CLOCK_IN' || attRequestType === 'BOTH',
    );
    const needsClockOut = $derived(
        attRequestType === 'CLOCK_OUT' || attRequestType === 'BOTH',
    );

    const selectedShiftStart = $derived(selectedAttDay?.shift_start ?? null);
    const selectedShiftEnd = $derived(selectedAttDay?.shift_end ?? null);
    const hasShiftBounds = $derived(
        selectedShiftStart !== null && selectedShiftEnd !== null,
    );

    function parseHm(value: string): [number, number] {
        const [h = '0', m = '0'] = value.split(':');
        return [Number(h) || 0, Number(m) || 0];
    }

    function pad2(n: number): string {
        return String(n).padStart(2, '0');
    }

    const shiftHourOptions = $derived.by(() => {
        if (!selectedShiftStart || !selectedShiftEnd) return [] as string[];
        const [sh] = parseHm(selectedShiftStart);
        const [eh] = parseHm(selectedShiftEnd);
        const hours: string[] = [];
        for (let h = sh; h <= eh; h++) {
            hours.push(pad2(h));
        }
        return hours;
    });

    function shiftMinuteOptions(hourStr: string): string[] {
        if (!selectedShiftStart || !selectedShiftEnd) return [];
        const [sh, sm] = parseHm(selectedShiftStart);
        const [eh, em] = parseHm(selectedShiftEnd);
        const h = Number(hourStr);
        const minM = h === sh ? sm : 0;
        const maxM = h === eh ? em : 59;
        const mins: string[] = [];
        for (let m = minM; m <= maxM; m++) {
            mins.push(pad2(m));
        }
        return mins;
    }

    function updateShiftTimePart(
        current: string,
        part: 'hour' | 'minute',
        nextVal: string,
    ): string {
        const [ch, cm] = parseHm(current || selectedShiftStart || '08:00');
        const nextHour = part === 'hour' ? nextVal : pad2(ch);
        const validMins = shiftMinuteOptions(nextHour);
        let nextMin = part === 'minute' ? nextVal : pad2(cm);
        if (validMins.length > 0 && !validMins.includes(nextMin)) {
            nextMin = validMins[0];
        }
        return `${nextHour}:${nextMin}`;
    }

    const attDateInvalid = $derived(
        selectedAttDay === null || !selectedAttDay.can_request_attendance,
    );
    const attTypeInvalid = $derived(
        !allowedAttTypes.includes(attRequestType),
    );
    const attTimeOutOfShift = $derived.by(() => {
        if (!selectedShiftStart || !selectedShiftEnd) return false;
        if (
            needsClockIn &&
            attClockInTime &&
            (attClockInTime < selectedShiftStart ||
                attClockInTime > selectedShiftEnd)
        ) {
            return true;
        }
        if (
            needsClockOut &&
            attClockOutTime &&
            (attClockOutTime < selectedShiftStart ||
                attClockOutTime > selectedShiftEnd)
        ) {
            return true;
        }
        return false;
    });
    const attTimeInvalid = $derived(
        (needsClockIn && attClockInTime.trim() === '') ||
            (needsClockOut && attClockOutTime.trim() === '') ||
            attTimeOutOfShift,
    );
    const attReasonInvalid = $derived(attReason.trim().length < 10);
    const attAttachmentMissing = $derived(attAttachment === null);

    const canSubmitAttendance = $derived(
        !attSubmitting &&
            !attDateInvalid &&
            !attTypeInvalid &&
            !attTimeInvalid &&
            !attReasonInvalid &&
            !attAttachmentMissing &&
            attAttachmentError === null,
    );

    function pickDefaultAttType(
        day: CalendarDayItem,
        preferred?: AttendanceRequestType | null,
    ): AttendanceRequestType {
        if (preferred && day.allowed_request_types.includes(preferred)) {
            return preferred;
        }
        if (
            day.suggested_request_type &&
            day.allowed_request_types.includes(day.suggested_request_type)
        ) {
            return day.suggested_request_type;
        }
        return day.allowed_request_types[0] ?? 'BOTH';
    }

    function selectAttDate(
        day: CalendarDayItem,
        preferredType?: AttendanceRequestType | null,
    ) {
        if (!day.can_request_attendance) {
            return;
        }
        attWorkDate = day.date.slice(0, 10);
        attRequestType = pickDefaultAttType(day, preferredType);
        attClockInTime = day.shift_start ?? '08:00';
        attClockOutTime = day.shift_end ?? '16:00';
        attFormError = null;
    }

    $effect(() => {
        const currentUrl = page.url;
        const days = attendanceCalendarDays;
        const isDesktop = desktop;

        untrack(() => {
            const parsed = parseInitialQuery(currentUrl);
            const queryKey = `${parsed.tab}|${parsed.date ?? ''}|${parsed.type ?? ''}`;

            if (queryKey !== lastAppliedQueryKey) {
                lastAppliedQueryKey = queryKey;
                activeTab = parsed.tab;

                if (parsed.date) {
                    const matched = days.find(
                        (d) =>
                            d.date.slice(0, 10) === parsed.date &&
                            d.can_request_attendance,
                    );
                    if (matched) {
                        selectAttDate(matched, parsed.type);
                    }
                    if (!isDesktop) {
                        attFormOpen = true;
                    }
                }
            }

            if (
                attWorkDate === '' &&
                days.some((d) => d.can_request_attendance)
            ) {
                const first = days.find((d) => d.can_request_attendance);
                if (first) {
                    selectAttDate(first);
                }
            }
        });
    });

    $effect(() => {
        const isOpen = attFormOpen;
        if (!desktop && wasAttFormOpen && !isOpen) {
            untrack(() => {
                attFormError = null;
            });
        }
        wasAttFormOpen = isOpen;
    });

    function switchTab(nextTab: ActiveTab) {
        activeTab = nextTab;
        if (typeof window !== 'undefined') {
            const url = new URL(window.location.href);
            url.searchParams.set('tab', nextTab);
            url.searchParams.delete('date');
            url.searchParams.delete('type');
            window.history.replaceState(
                window.history.state,
                '',
                url.toString(),
            );
        }
    }

    function openAttForm() {
        attFormOpen = true;
        attFormError = null;
        attClockInTime = '';
        attClockOutTime = '';
        attReason = '';
        clearAttAttachment();
        if (attWorkDate === '' && requestableCalendarDays.length > 0) {
            selectAttDate(requestableCalendarDays[0]);
        }
    }

    function clearAttAttachment() {
        attAttachment = null;
        attAttachmentError = null;
        if (attFileInput) {
            attFileInput.value = '';
        }
    }

    function applyAttFile(file: File | null, input?: HTMLInputElement | null) {
        attAttachmentError = null;

        if (file === null) {
            attAttachment = null;
            return;
        }

        if (file.size > 2 * 1024 * 1024) {
            attAttachment = null;
            attAttachmentError = 'Ukuran lampiran maksimal 2 MB.';
            if (input) input.value = '';
            return;
        }

        if (
            !['image/jpeg', 'image/png', 'application/pdf'].includes(
                file.type,
            )
        ) {
            attAttachment = null;
            attAttachmentError = 'Lampiran wajib berupa JPG, PNG, atau PDF.';
            if (input) input.value = '';
            return;
        }

        attAttachment = file;
    }

    function handleAttFileChange(event: Event) {
        const input = event.currentTarget as HTMLInputElement;
        applyAttFile(input.files?.[0] ?? null, input);
    }

    function handleAttDrop(event: DragEvent) {
        event.preventDefault();
        attDragging = false;
        applyAttFile(event.dataTransfer?.files?.[0] ?? null, attFileInput);
    }

    function miniCalToneClass(
        tone: CalendarTone,
        canRequest: boolean,
    ): string {
        if (!canRequest) {
            switch (tone) {
                case 'green':
                    return 'border-emerald-200 bg-emerald-50/60 text-emerald-700/70 opacity-60 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-400/70';
                case 'leave':
                    return 'border-blue-200 bg-blue-50/60 text-blue-700/70 opacity-60 dark:border-blue-900/50 dark:bg-blue-950/30 dark:text-blue-400/70';
                default:
                    return 'border-border bg-muted/50 text-muted-foreground opacity-55';
            }
        }

        switch (tone) {
            case 'yellow':
                return 'border-amber-300 bg-amber-50 text-amber-900 hover:bg-amber-100 dark:border-amber-800/70 dark:bg-amber-950/60 dark:text-amber-200';
            case 'red':
                return 'border-red-300 bg-red-50 text-red-800 hover:bg-red-100 dark:border-red-800/70 dark:bg-red-950/60 dark:text-red-200';
            default:
                return 'border-border bg-background text-foreground hover:bg-muted';
        }
    }

    function miniDateParts(value: string): {
        weekday: string;
        day: string;
        month: string;
    } {
        const d = new Date(`${value.slice(0, 10)}T12:00:00Z`);
        const weekday = new Intl.DateTimeFormat('id-ID', {
            weekday: 'short',
            timeZone: office.timezone,
        }).format(d);
        const month = new Intl.DateTimeFormat('id-ID', {
            month: 'short',
            timeZone: office.timezone,
        }).format(d);
        const day = value.slice(8, 10);

        return { weekday, day, month };
    }

    function attendanceTypeLabel(reqType: AttendanceRequestType): string {
        switch (reqType) {
            case 'CLOCK_IN':
                return 'Clock-In';
            case 'CLOCK_OUT':
                return 'Clock-Out';
            case 'BOTH':
                return 'Clock-In & Out';
            default:
                return reqType;
        }
    }

    async function submitAttendanceRequest() {
        if (!canSubmitAttendance || attAttachment === null) {
            return;
        }

        attSubmitting = true;
        attFormError = null;

        try {
            const form = new FormData();
            form.append('work_date', attWorkDate);
            form.append('request_type', attRequestType);
            if (needsClockIn) {
                form.append('clock_in_time', attClockInTime.trim());
            }
            if (needsClockOut) {
                form.append('clock_out_time', attClockOutTime.trim());
            }
            form.append('reason', attReason.trim());
            form.append('attachment', attAttachment);

            const res = await fetch('/attendance-requests', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
                body: form,
            });

            const data = (await res.json().catch(() => ({}))) as {
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!res.ok) {
                const firstError = data.errors
                    ? Object.values(data.errors).flat()[0]
                    : null;
                attFormError =
                    firstError ??
                    data.message ??
                    'Pengajuan absensi gagal. Periksa kembali data Anda.';
                return;
            }

            attFormOpen = false;
            attClockInTime = '';
            attClockOutTime = '';
            attReason = '';
            clearAttAttachment();
            notify.success(
                'Pengajuan Absensi Terkirim',
                'Pengajuan absensi terkirim. Menunggu cek HR.',
            );
            router.reload();
        } catch {
            attFormError = 'Koneksi bermasalah. Silakan coba lagi.';
        } finally {
            attSubmitting = false;
        }
    }

    async function confirmCancelAttendanceRequest() {
        if (attCancelTarget === null || attCancellingId !== null) {
            return;
        }

        const targetId = attCancelTarget.id;
        attCancellingId = targetId;

        try {
            const res = await fetch(`/attendance-requests/${targetId}/cancel`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-XSRF-TOKEN': readXsrfToken(),
                },
            });

            if (!res.ok) {
                const data = (await res.json().catch(() => ({}))) as {
                    message?: string;
                    errors?: Record<string, string[]>;
                };
                attCancelTarget = null;
                notify.error(
                    'Pembatalan Gagal',
                    (data.errors
                        ? Object.values(data.errors).flat()[0]
                        : null) ??
                        data.message ??
                        'Gagal membatalkan pengajuan absensi.',
                );
                return;
            }

            attCancelTarget = null;
            notify.success(
                'Pengajuan Dibatalkan',
                'Pengajuan absensi berhasil dibatalkan.',
            );
            router.reload();
        } catch {
            attCancelTarget = null;
            notify.error(
                'Koneksi Bermasalah',
                'Koneksi bermasalah. Silakan coba lagi.',
            );
        } finally {
            attCancellingId = null;
        }
    }
</script>

<AppHead title="Pengajuan" />

<div
    class={desktop
        ? 'mx-auto flex w-full max-w-6xl flex-col gap-5 p-6'
        : 'flex flex-col gap-4'}
>
    <div
        class="grid grid-cols-2 gap-1 rounded-xl border border-border bg-muted p-1"
        role="tablist"
        aria-label="Jenis pengajuan"
    >
        <button
            type="button"
            role="tab"
            aria-selected={activeTab === 'cuti'}
            class="h-10 cursor-pointer rounded-lg text-xs font-medium transition-colors {activeTab ===
            'cuti'
                ? 'bg-background text-foreground shadow-xs'
                : 'text-muted-foreground hover:text-foreground'}"
            onclick={() => switchTab('cuti')}
        >
            Cuti / Izin / Sakit
        </button>
        <button
            type="button"
            role="tab"
            aria-selected={activeTab === 'absensi'}
            class="h-10 cursor-pointer rounded-lg text-xs font-medium transition-colors {activeTab ===
            'absensi'
                ? 'bg-background text-foreground shadow-xs'
                : 'text-muted-foreground hover:text-foreground'}"
            onclick={() => switchTab('absensi')}
        >
            Pengajuan Absensi
        </button>
    </div>

    {#if pageFeedback}
        <StatusNotificationCard
            status={pageFeedback.type}
            title={pageFeedback.type === 'success' ? 'Berhasil' : 'Gagal'}
            message={pageFeedback.message}
            compact
            onDismiss={() => {
                pageFeedback = null;
            }}
        />
    {/if}

    {#if serverWarnings.length > 0}
        <div
            class="animate-pop-in rounded-2xl border border-amber-200 bg-amber-50 p-4 text-xs leading-5 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
        >
            <p class="flex items-center gap-2 text-sm font-medium">
                <AlertTriangle class="size-4 shrink-0" strokeWidth={1.5} />
                Perhatian
            </p>
            <ul class="mt-1.5 list-disc space-y-0.5 pl-4">
                {#each serverWarnings as warning (warning)}
                    <li>{warning}</li>
                {/each}
            </ul>
        </div>
    {/if}

    {#if activeTab === 'cuti'}
    <section class="relative overflow-hidden rounded-[20px] bg-primary p-5 text-white">
        <div class="flex items-start justify-between gap-3">
            <div>
                <p class="text-xs text-white/80">
                    Saldo cuti tahunan {balance.year}
                </p>
                <p
                    class="mt-1.5 text-[36px] leading-10 font-medium tracking-tight tabular-nums {balance.available_balance <
                    0
                        ? 'text-red-200'
                        : 'text-white'}"
                >
                    {formatDays(balance.available_balance)}
                    <span class="text-sm font-normal text-white/80">hari</span>
                </p>
            </div>
            <span
                class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-medium whitespace-nowrap {balance.eligible_for_annual_leave
                    ? 'border-emerald-300/40 bg-emerald-400/15 text-emerald-100'
                    : 'border-white/20 bg-white/10 text-white/90'}"
            >
                {balance.eligible_for_annual_leave
                    ? 'Cuti aktif'
                    : 'Masa kerja < 1 tahun'}
            </span>
        </div>

        <div
            class="mt-4 grid grid-cols-4 gap-2 rounded-2xl bg-black/15 p-3 text-center"
        >
            <div>
                <p class="text-[11px] text-white/70">Jatah</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                    {formatDays(balance.base_quota)}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Terpakai</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                    {formatDays(
                        balance.used_days +
                            balance.collective_leave_deduction,
                    )}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Menunggu</p>
                <p class="mt-1 text-base leading-none font-medium tabular-nums text-white">
                    {formatDays(balance.pending_days)}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Sisa</p>
                <p
                    class="mt-1 text-base leading-none font-medium tabular-nums {balance.available_balance <
                    0
                        ? 'text-red-200'
                        : 'text-white'}"
                >
                    {formatDays(balance.available_balance)}
                </p>
            </div>
        </div>

        <p class="mt-3 text-xs leading-5 text-white/80">
            Prorata -{formatDays(balance.prorated_deduction)}, Cuti bersama
            -{formatDays(balance.collective_leave_deduction)}{#if balance.adjustment_days !== 0},
                Penyesuaian {balance.adjustment_days > 0 ? '+' : ''}{formatDays(
                    balance.adjustment_days,
                )}{/if}
        </p>

        {#if !balance.eligible_for_annual_leave}
            <p class="mt-1 text-xs leading-5 text-white/90">
                Cuti Tahunan aktif setelah 1 tahun kerja. Anda tetap bisa ajukan Izin dan Sakit.
            </p>
        {:else if calendar.min_start_dates.CUTI === null}
            <p class="mt-1 text-xs leading-5 text-amber-200">
                Jadwal 3 bulan ke depan belum terbit, jadi Cuti Tahunan belum
                bisa diajukan.
            </p>
        {/if}

        {#if !desktop}
            <button
                type="button"
                class="mt-4 flex h-14 w-full cursor-pointer items-center justify-center gap-2 rounded-[10px] bg-white px-4 text-sm font-medium text-[#4E2E17] transition-[background-color,transform] hover:bg-white/90 active:scale-[0.98]"
                onclick={openForm}
            >
                <Plus class="size-4" strokeWidth={1.5} />
                <span>Ajukan cuti / izin / sakit</span>
            </button>
        {/if}
    </section>

    <div
        class={desktop
            ? 'grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,0.95fr)] lg:items-start'
            : ''}
    >
        <section class="space-y-3">
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-base font-medium text-foreground">
                    Riwayat pengajuan
                </h2>
                <span class="text-xs tabular-nums text-muted-foreground">
                    {requests.length} pengajuan
                </span>
            </div>

            {#if requests.length === 0}
                <div
                    class="rounded-2xl border border-dashed border-border bg-card p-6 text-center"
                >
                    <CalendarDays
                        class="mx-auto size-6 text-muted-foreground"
                        strokeWidth={1.5}
                    />
                    <p class="mt-2 text-sm font-medium text-foreground">
                        Belum ada pengajuan
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Pengajuan cuti, izin, dan sakit akan tampil di sini.
                    </p>
                </div>
            {:else}
                {#each requests as item (item.id)}
                    {@const typeInfo = typeMeta(item.type)}
                    {@const statusInfo = statusMeta(item.status)}
                    {@const cancelledDays = item.days.filter(
                        (day) => day.status === 'CANCELLED',
                    )}
                    <article
                        class="rounded-2xl border border-border bg-card p-4"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class={typeInfo.className}>
                                        {typeInfo.label}
                                    </span>
                                    <span class="text-xs tabular-nums text-muted-foreground">
                                        {formatDate(item.start_date)}
                                        {#if item.start_date.slice(0, 10) !== item.end_date.slice(0, 10)}
                                            – {formatDate(item.end_date)}
                                        {/if}
                                    </span>
                                </div>
                                <p class="mt-1.5 text-sm font-medium text-foreground">
                                    {formatDays(item.total_days)} hari kerja efektif
                                </p>
                            </div>
                            <span class={statusInfo.className}>
                                {statusInfo.label}
                            </span>
                        </div>

                        <p class="mt-2 text-xs leading-5 text-muted-foreground">
                            {item.reason}
                        </p>

                        {#if item.reject_reason}
                            <p
                                class="mt-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs leading-5 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                            >
                                Alasan ditolak: {item.reject_reason}
                            </p>
                        {/if}

                        {#if cancelledDays.length > 0}
                            <details class="mt-2 text-xs text-muted-foreground">
                                <summary class="cursor-pointer font-medium text-foreground">
                                    {cancelledDays.length} tanggal dibatalkan
                                </summary>
                                <ul class="mt-1.5 space-y-1 pl-3">
                                    {#each cancelledDays as day (day.id)}
                                        <li>
                                            <span class="tabular-nums">{formatDate(day.leave_date)}</span>
                                            {#if day.cancel_reason}
                                                : {day.cancel_reason}
                                            {/if}
                                        </li>
                                    {/each}
                                </ul>
                            </details>
                        {/if}

                        {#if item.attachment_url}
                            <a
                                href={item.attachment_url}
                                target="_blank"
                                rel="noreferrer"
                                class="mt-2 inline-flex items-center gap-1.5 text-xs font-medium text-primary underline-offset-2 hover:underline"
                            >
                                <Paperclip class="size-3.5" strokeWidth={1.5} />
                                {item.type === 'SAKIT'
                                    ? 'Lihat lampiran SKD'
                                    : 'Lihat lampiran'}
                            </a>
                        {:else if item.type === 'SAKIT'}
                            <p class="mt-2 text-xs text-muted-foreground">
                                Berkas melewati retensi 12 bulan
                            </p>
                        {/if}

                        <div
                            class="mt-3 flex items-center justify-between gap-2 border-t border-border pt-3"
                        >
                            <span class="text-xs text-muted-foreground">
                                {#if item.reviewer}
                                    Ditinjau oleh {item.reviewer.name}
                                {:else}
                                    Menunggu cek HR
                                {/if}
                            </span>

                            {#if item.status === 'PENDING'}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class={desktop
                                        ? 'h-9 cursor-pointer rounded-[10px] px-3 text-xs'
                                        : 'h-11 cursor-pointer rounded-[10px] px-4'}
                                    disabled={cancellingId !== null}
                                    onclick={() => {
                                        cancelTarget = item;
                                    }}
                                >
                                    {cancellingId === item.id
                                        ? 'Membatalkan…'
                                        : 'Batalkan'}
                                </Button>
                            {/if}
                        </div>
                    </article>
                {/each}
            {/if}
        </section>

        {#if desktop}
            <section class="rounded-2xl border border-border bg-card p-5">
                {@render leaveForm()}
            </section>
        {/if}
    </div>
    {:else}
    <section class="relative overflow-hidden rounded-[20px] bg-primary p-5 text-white">
        <div class="flex items-start justify-between gap-3">
            <div>
                <h1 class="text-lg leading-7 font-medium text-white">
                    Pengajuan absensi
                </h1>
                <p class="mt-0.5 text-xs text-white/80">
                    Ajukan koreksi Clock-In atau Clock-Out untuk 7 hari terakhir.
                </p>
            </div>
            <span
                class="rounded-full border border-white/15 bg-white/10 px-2.5 py-0.5 text-xs font-medium tabular-nums text-white/90"
            >
                {attendanceRequests.length} pengajuan
            </span>
        </div>

        {#if !desktop}
            <button
                type="button"
                class="mt-4 flex h-14 w-full cursor-pointer items-center justify-center gap-2 rounded-[10px] bg-white px-4 text-sm font-medium text-[#4E2E17] transition-[background-color,transform] hover:bg-white/90 active:scale-[0.98]"
                onclick={openAttForm}
            >
                <Plus class="size-4" strokeWidth={1.5} />
                <span>Ajukan absensi</span>
            </button>
        {/if}
    </section>

    <div
        class={desktop
            ? 'grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,0.95fr)] lg:items-start'
            : ''}
    >
        <section class="space-y-3">
            <div class="flex items-center justify-between gap-2">
                <h2 class="text-base font-medium text-foreground">
                    Riwayat pengajuan absensi
                </h2>
                <span class="text-xs tabular-nums text-muted-foreground">
                    {attendanceRequests.length} pengajuan
                </span>
            </div>

            {#if attendanceRequests.length === 0}
                <div
                    class="rounded-2xl border border-dashed border-border bg-card p-6 text-center"
                >
                    <Clock
                        class="mx-auto size-6 text-muted-foreground"
                        strokeWidth={1.5}
                    />
                    <p class="mt-2 text-sm font-medium text-foreground">
                        Belum ada pengajuan absensi
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Pengajuan koreksi Clock-In atau Clock-Out akan tampil di sini.
                    </p>
                </div>
            {:else}
                {#each attendanceRequests as item (item.id)}
                    {@const statusInfo = statusMeta(item.status)}
                    <article class="rounded-2xl border border-border bg-card p-4">
                        <div class="flex items-start justify-between gap-2">
                            <div class="min-w-0">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class={`${badgeBase} ${toneInfo}`}>
                                        {attendanceTypeLabel(item.request_type)}
                                    </span>
                                    <span class="text-xs tabular-nums text-muted-foreground">
                                        {formatDate(item.work_date)}
                                    </span>
                                </div>
                                <div class="mt-1.5 flex flex-wrap gap-3 text-xs tabular-nums text-foreground">
                                    {#if item.clock_in_time}
                                        <span>Masuk: <strong>{item.clock_in_time}</strong></span>
                                    {/if}
                                    {#if item.clock_out_time}
                                        <span>Pulang: <strong>{item.clock_out_time}</strong></span>
                                    {/if}
                                </div>
                            </div>
                            <span class={statusInfo.className}>
                                {statusInfo.label}
                            </span>
                        </div>

                        <p class="mt-2 text-xs leading-5 text-muted-foreground">
                            {item.reason}
                        </p>

                        {#if item.reject_reason}
                            <p
                                class="mt-2 rounded-xl border border-red-200 bg-red-50 px-3 py-2 text-xs leading-5 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                            >
                                Alasan ditolak: {item.reject_reason}
                            </p>
                        {/if}

                        {#if item.attachment_url}
                            <a
                                href={item.attachment_url}
                                target="_blank"
                                rel="noreferrer"
                                class="mt-2 inline-flex items-center gap-1.5 text-xs font-medium text-primary underline-offset-2 hover:underline"
                            >
                                <Paperclip class="size-3.5" strokeWidth={1.5} />
                                Lihat lampiran
                            </a>
                        {/if}

                        <div
                            class="mt-3 flex items-center justify-between gap-2 border-t border-border pt-3"
                        >
                            <span class="text-xs text-muted-foreground">
                                {#if item.reviewer}
                                    Ditinjau oleh {item.reviewer.name}
                                {:else}
                                    Menunggu cek HR
                                {/if}
                            </span>

                            {#if item.status === 'PENDING'}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    class={desktop
                                        ? 'h-9 cursor-pointer rounded-[10px] px-3 text-xs'
                                        : 'h-11 cursor-pointer rounded-[10px] px-4'}
                                    disabled={attCancellingId !== null}
                                    onclick={() => {
                                        attCancelTarget = item;
                                    }}
                                >
                                    {attCancellingId === item.id
                                        ? 'Membatalkan…'
                                        : 'Batalkan'}
                                </Button>
                            {/if}
                        </div>
                    </article>
                {/each}
            {/if}
        </section>

        {#if desktop}
            <section class="rounded-2xl border border-border bg-card p-5">
                {@render attendanceForm()}
            </section>
        {/if}
    </div>
    {/if}
</div>

{#snippet leaveForm()}
    <div class="flex flex-col gap-4">
        <div class="pr-8">
            <h2 class="text-base font-medium text-foreground">
                Ajukan cuti, izin, atau sakit
            </h2>
            <p class="mt-1 text-xs leading-5 text-muted-foreground">
                Satu pengajuan untuk minimal 1 hari kerja penuh. Izin setengah
                hari cukup lewat catatan Clock-In/Clock-Out.
            </p>
        </div>

        <div class="grid grid-cols-2 gap-2">
            {#each typeOptions as option (option.value)}
                <button
                    type="button"
                    class="h-11 cursor-pointer rounded-[10px] border px-3 text-xs font-medium transition-colors {type ===
                    option.value
                        ? 'border-primary bg-primary text-white'
                        : 'border-border bg-background text-foreground hover:bg-muted'}"
                    onclick={() => chooseType(option.value)}
                >
                    {option.label}
                </button>
            {/each}
        </div>

        {#if selectedTypeHint}
            <p class="-mt-2 text-xs leading-5 text-muted-foreground">
                {selectedTypeHint}
            </p>
        {/if}

        <div class="grid grid-cols-2 gap-3">
            <label class="block text-xs font-medium text-foreground">
                Tanggal mulai
                <Input
                    type="date"
                    bind:value={startDate}
                    min={minStartDate}
                    max={calendar.max_date}
                    class="mt-1.5 h-12 rounded-[10px] bg-background"
                    onchange={() => {
                        if (endDate < startDate) {
                            endDate = startDate;
                        }
                    }}
                />
            </label>
            <label class="block text-xs font-medium text-foreground">
                Tanggal selesai
                <Input
                    type="date"
                    bind:value={endDate}
                    min={startDate || minStartDate}
                    max={calendar.max_date}
                    class="mt-1.5 h-12 rounded-[10px] bg-background"
                />
            </label>
        </div>

        <div class="rounded-2xl border border-border bg-background p-3.5">
            <div class="flex items-baseline justify-between gap-2">
                <p class="text-xs text-muted-foreground">Hari kerja efektif</p>
                <p class="text-base font-medium tabular-nums text-foreground">
                    {previewTotalDays}
                    <span class="text-xs font-normal text-muted-foreground">
                        dari {previewCalendarDays} hari kalender
                    </span>
                </p>
            </div>

            {#if invalidRange}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Tanggal selesai tidak boleh sebelum tanggal mulai.
                </p>
            {/if}

            {#if outsideAllowedWindow}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Tanggal harus berada antara {formatDate(minStartDate)} dan
                    {formatDate(calendar.max_date)}.
                </p>
            {/if}

            {#if noEffectiveDays}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Rentang tanggal tidak memuat hari kerja efektif. Pilih
                    tanggal lain.
                </p>
            {/if}

            {#if hasUnpublishedDates}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Jadwal kerja belum terbit untuk {unpublishedDates
                        .slice(0, 3)
                        .map(formatDate)
                        .join(', ')}{unpublishedDates.length > 3
                        ? ` dan ${unpublishedDates.length - 3} tanggal lain`
                        : ''}.
                </p>
            {/if}

            {#if exceedsBalance}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Saldo cuti tidak mencukupi (tersedia
                    {formatDays(balance.available_balance)} hari).
                </p>
            {/if}

            {#if izinTooLong}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    Izin maksimal 2 hari kerja efektif.
                </p>
            {/if}

            {#if monthlyWarningMonths.length > 0}
                <p class="mt-1.5 text-xs leading-5 text-amber-800 dark:text-amber-300">
                    Cuti bulan
                    {monthlyWarningMonths.map(formatMonth).join(', ')} melewati
                    batas normal 2 hari/bulan. HR akan meminta konfirmasi.
                </p>
            {/if}
        </div>

        <div>
            <label class="block text-xs font-medium text-foreground">
                Alasan pengajuan
                <textarea
                    bind:value={reason}
                    rows="3"
                    maxlength="1000"
                    placeholder="Jelaskan keperluan pengajuan…"
                    class="mt-1.5 w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                ></textarea>
            </label>
            {#if reasonInvalid}
                <p class="mt-1 text-xs text-muted-foreground">
                    Alasan minimal 3 karakter.
                </p>
            {/if}
        </div>

        {#if type === 'SAKIT' || type === 'IZIN'}
            <div
                class="rounded-2xl border p-3.5 {type === 'SAKIT'
                    ? hasAttachment
                        ? 'border-emerald-200 bg-emerald-50/70 dark:border-emerald-800/60 dark:bg-emerald-950/40'
                        : 'border-red-200 bg-red-50/70 dark:border-red-800/60 dark:bg-red-950/40'
                    : 'border-border bg-background'}"
            >
                <p
                    class="flex items-center gap-1.5 text-xs font-medium {type ===
                    'SAKIT'
                        ? hasAttachment
                            ? 'text-emerald-800 dark:text-emerald-300'
                            : 'text-red-800 dark:text-red-300'
                        : 'text-foreground'}"
                >
                    {#if type === 'SAKIT'}
                        {#if hasAttachment}
                            <CircleCheck class="size-4" strokeWidth={1.5} />
                            Surat Keterangan Dokter (terlampir)
                        {:else}
                            <FileText class="size-4" strokeWidth={1.5} />
                            Surat Keterangan Dokter (wajib)
                        {/if}
                    {:else}
                        <Paperclip class="size-4" strokeWidth={1.5} />
                        Lampiran (opsional)
                    {/if}
                </p>
                <label
                    ondragenter={(e) => {
                        e.preventDefault();
                        leaveDragging = true;
                    }}
                    ondragover={(e) => {
                        e.preventDefault();
                        leaveDragging = true;
                    }}
                    ondragleave={() => (leaveDragging = false)}
                    ondrop={handleLeaveDrop}
                    class="mt-2 flex cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border border-dashed px-3 py-4 text-center transition-all duration-200 active:scale-[0.99] {leaveDragging
                        ? 'scale-[1.01] border-primary bg-primary/5 ring-2 ring-primary/20'
                        : 'border-border bg-card/70 hover:border-primary/50 hover:bg-card'}"
                >
                    <input
                        bind:this={fileInput}
                        type="file"
                        accept=".jpg,.jpeg,.png,.pdf"
                        onchange={handleFileChange}
                        class="sr-only"
                    />
                    <span
                        class="flex size-8 items-center justify-center rounded-full bg-muted text-muted-foreground transition-transform duration-200 {leaveDragging
                            ? '-translate-y-1 scale-110 bg-primary/15 text-primary'
                            : ''}"
                    >
                        <Upload class="size-4" strokeWidth={1.75} />
                    </span>
                    <span class="text-xs font-medium text-foreground">
                        {leaveDragging
                            ? 'Lepaskan file di sini...'
                            : attachment
                              ? 'Ganti file lampiran'
                              : 'Pilih dari galeri atau tarik file ke sini'}
                    </span>
                    <span
                        class="text-[11px] {type === 'SAKIT'
                            ? hasAttachment
                                ? 'text-emerald-700 dark:text-emerald-400'
                                : 'text-red-700 dark:text-red-400'
                            : 'text-muted-foreground'}"
                    >
                        Format JPG/PNG/PDF, maksimal 2 MB.
                    </span>
                </label>
                {#if attachment}
                    <div
                        in:fly={{ y: 6, duration: 200 }}
                        out:fade={{ duration: 150 }}
                        class="mt-2.5 flex items-center justify-between gap-2 rounded-xl border border-emerald-200/80 bg-card px-3 py-2 dark:border-emerald-800/50"
                    >
                        <p class="truncate text-xs font-medium text-foreground">
                            {attachment.name},
                            <span class="tabular-nums text-muted-foreground">
                                {Math.round(attachment.size / 1024)} KB
                            </span>
                        </p>
                        <button
                            type="button"
                            class="shrink-0 cursor-pointer text-xs font-medium text-red-700 hover:underline dark:text-red-400"
                            onclick={clearAttachment}
                        >
                            Hapus
                        </button>
                    </div>
                {/if}
                {#if attachmentError}
                    <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                        {attachmentError}
                    </p>
                {/if}
            </div>
        {/if}

        {#if formError}
            <p
                role="alert"
                class="animate-nudge-x rounded-xl border border-red-200 bg-red-50 p-3 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
            >
                {formError}
            </p>
        {/if}

        <p class="rounded-xl bg-muted p-3 text-[11px] leading-4 text-muted-foreground">
            {#if calendar.requires_published_schedule}
                Pilih tanggal sesuai jadwal 3 bulan yang sudah terbit. Hari
                libur tidak dihitung.
            {:else}
                Maksimal 90 hari ke depan. Hari libur tidak dihitung.
            {/if}
        </p>

        <Button
            type="button"
            class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-white transition-colors hover:bg-[#4E2E17] active:scale-[0.98]"
            disabled={!canSubmit}
            onclick={submitLeave}
        >
            {submitting ? 'Mengirim…' : 'Kirim pengajuan'}
        </Button>
    </div>
{/snippet}

{#snippet attendanceForm()}
    <div class="flex flex-col gap-4">
        <div class="pr-8">
            <h2 class="text-base font-medium text-foreground">
                Ajukan absensi
            </h2>
            <p class="mt-1 text-xs leading-5 text-muted-foreground">
                Pilih tanggal 7 hari terakhir yang belum lengkap atau belum absen, lalu unggah bukti dari galeri.
            </p>
        </div>

        <div>
            <p class="text-xs font-medium text-foreground">
                Pilih tanggal (H-7 s/d hari ini)
            </p>
            {#if attendanceCalendarDays.length === 0}
                <p class="mt-2 rounded-xl border border-dashed border-border p-3 text-xs text-muted-foreground">
                    Data kalender 7 hari terakhir belum tersedia.
                </p>
            {:else}
                <div class="mt-2 grid grid-cols-4 gap-2">
                    {#each attendanceCalendarDays as day (day.date)}
                        {@const parts = miniDateParts(day.date)}
                        {@const isSelected =
                            attWorkDate === day.date.slice(0, 10)}
                        <button
                            type="button"
                            disabled={!day.can_request_attendance}
                            class="flex flex-col items-center justify-center rounded-xl border px-1.5 py-2 text-center transition-all {day.can_request_attendance
                                ? 'cursor-pointer active:scale-95'
                                : 'cursor-not-allowed'} {miniCalToneClass(
                                day.tone,
                                day.can_request_attendance,
                            )} {isSelected
                                ? 'ring-2 ring-primary ring-offset-1 ring-offset-card'
                                : ''}"
                            onclick={() => selectAttDate(day)}
                        >
                            <span class="text-[10px] opacity-80">
                                {parts.weekday}
                            </span>
                            <span class="text-sm leading-tight font-semibold tabular-nums">
                                {parts.day}
                            </span>
                            <span class="text-[10px] opacity-80">
                                {parts.month}
                            </span>
                        </button>
                    {/each}
                </div>
                {#if selectedAttDay}
                    <p class="mt-2 text-xs text-muted-foreground">
                        Terpilih:
                        <span class="font-medium text-foreground tabular-nums">
                            {formatDate(selectedAttDay.date)}
                        </span>
                        — {selectedAttDay.label}
                        {#if selectedAttDay.shift_start && selectedAttDay.shift_end}
                            <span class="ml-1 font-medium text-primary tabular-nums">
                                (Shift {selectedAttDay.shift_code ?? ''}: {selectedAttDay.shift_start}–{selectedAttDay.shift_end})
                            </span>
                        {/if}
                    </p>
                {:else if requestableCalendarDays.length === 0}
                    <p class="mt-2 text-xs text-muted-foreground">
                        Semua tanggal dalam 7 hari terakhir sudah lengkap atau tidak dapat diajukan.
                    </p>
                {/if}
            {/if}
        </div>

        <div>
            <p class="text-xs font-medium text-foreground">Mode pengajuan</p>
            <div class="mt-1.5 grid grid-cols-3 gap-2">
                {#each attendanceModeOptions as opt (opt.value)}
                    {@const allowed = allowedAttTypes.includes(opt.value)}
                    <button
                        type="button"
                        disabled={!allowed}
                        class="h-11 rounded-[10px] border px-2 text-xs font-medium transition-colors {allowed
                            ? attRequestType === opt.value
                                ? 'cursor-pointer border-primary bg-primary text-white'
                                : 'cursor-pointer border-border bg-background text-foreground hover:bg-muted'
                            : 'cursor-not-allowed border-border bg-muted/50 text-muted-foreground opacity-50'}"
                        onclick={() => {
                            if (allowed) {
                                attRequestType = opt.value;
                                attFormError = null;
                            }
                        }}
                    >
                        {opt.label}
                    </button>
                {/each}
            </div>
        </div>

        <div
            class="grid gap-3 {needsClockIn && needsClockOut
                ? 'grid-cols-2'
                : 'grid-cols-1'}"
        >
            {#if needsClockIn}
                <div class="block text-xs font-medium text-foreground">
                    <span>Jam Clock-In</span>
                    {#if hasShiftBounds}
                        {@const inHour = (attClockInTime || selectedShiftStart || '08:00').slice(0, 2)}
                        {@const inMin = (attClockInTime || selectedShiftStart || '08:00').slice(3, 5)}
                        <div class="mt-1.5 flex h-12 items-center rounded-[10px] border border-input bg-background px-2.5 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/20">
                            <select
                                aria-label="Jam Clock-In"
                                value={inHour}
                                onchange={(e) => {
                                    attClockInTime = updateShiftTimePart(
                                        attClockInTime,
                                        'hour',
                                        e.currentTarget.value,
                                    );
                                }}
                                class="h-full flex-1 cursor-pointer bg-transparent text-center text-sm font-medium text-foreground tabular-nums focus:outline-none"
                            >
                                {#each shiftHourOptions as h (h)}
                                    <option value={h}>{h}</option>
                                {/each}
                            </select>
                            <span class="px-1 text-sm font-semibold text-muted-foreground select-none">:</span>
                            <select
                                aria-label="Menit Clock-In"
                                value={inMin}
                                onchange={(e) => {
                                    attClockInTime = updateShiftTimePart(
                                        attClockInTime,
                                        'minute',
                                        e.currentTarget.value,
                                    );
                                }}
                                class="h-full flex-1 cursor-pointer bg-transparent text-center text-sm font-medium text-foreground tabular-nums focus:outline-none"
                            >
                                {#each shiftMinuteOptions(inHour) as m (m)}
                                    <option value={m}>{m}</option>
                                {/each}
                            </select>
                        </div>
                        <p class="mt-1 text-[10px] text-muted-foreground">
                            Jam : Menit ({selectedShiftStart}–{selectedShiftEnd})
                        </p>
                    {:else}
                        <Input
                            type="time"
                            bind:value={attClockInTime}
                            class="mt-1.5 h-12 rounded-[10px] bg-background tabular-nums"
                        />
                    {/if}
                </div>
            {/if}
            {#if needsClockOut}
                <div class="block text-xs font-medium text-foreground">
                    <span>Jam Clock-Out</span>
                    {#if hasShiftBounds}
                        {@const outHour = (attClockOutTime || selectedShiftEnd || '16:00').slice(0, 2)}
                        {@const outMin = (attClockOutTime || selectedShiftEnd || '16:00').slice(3, 5)}
                        <div class="mt-1.5 flex h-12 items-center rounded-[10px] border border-input bg-background px-2.5 focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/20">
                            <select
                                aria-label="Jam Clock-Out"
                                value={outHour}
                                onchange={(e) => {
                                    attClockOutTime = updateShiftTimePart(
                                        attClockOutTime,
                                        'hour',
                                        e.currentTarget.value,
                                    );
                                }}
                                class="h-full flex-1 cursor-pointer bg-transparent text-center text-sm font-medium text-foreground tabular-nums focus:outline-none"
                            >
                                {#each shiftHourOptions as h (h)}
                                    <option value={h}>{h}</option>
                                {/each}
                            </select>
                            <span class="px-1 text-sm font-semibold text-muted-foreground select-none">:</span>
                            <select
                                aria-label="Menit Clock-Out"
                                value={outMin}
                                onchange={(e) => {
                                    attClockOutTime = updateShiftTimePart(
                                        attClockOutTime,
                                        'minute',
                                        e.currentTarget.value,
                                    );
                                }}
                                class="h-full flex-1 cursor-pointer bg-transparent text-center text-sm font-medium text-foreground tabular-nums focus:outline-none"
                            >
                                {#each shiftMinuteOptions(outHour) as m (m)}
                                    <option value={m}>{m}</option>
                                {/each}
                            </select>
                        </div>
                        <p class="mt-1 text-[10px] text-muted-foreground">
                            Jam : Menit ({selectedShiftStart}–{selectedShiftEnd})
                        </p>
                    {:else}
                        <Input
                            type="time"
                            bind:value={attClockOutTime}
                            class="mt-1.5 h-12 rounded-[10px] bg-background tabular-nums"
                        />
                    {/if}
                </div>
            {/if}
        </div>

        <div>
            <label class="block text-xs font-medium text-foreground">
                Alasan pengajuan
                <textarea
                    bind:value={attReason}
                    rows="3"
                    maxlength="1000"
                    placeholder="Jelaskan alasan pengajuan absensi (minimal 10 karakter)…"
                    class="mt-1.5 w-full rounded-[10px] border border-input bg-background p-3 text-sm leading-5 text-foreground placeholder:text-muted-foreground focus:border-primary focus:ring-2 focus:ring-primary/20 focus:outline-none"
                ></textarea>
            </label>
            {#if attReasonInvalid}
                <p class="mt-1 text-xs text-muted-foreground">
                    Alasan wajib minimal 10 karakter ({attReason.trim().length}/10).
                </p>
            {/if}
        </div>

        <div
            class="rounded-2xl border p-3.5 {attAttachment !== null
                ? 'border-emerald-200 bg-emerald-50/70 dark:border-emerald-800/60 dark:bg-emerald-950/40'
                : 'border-red-200 bg-red-50/70 dark:border-red-800/60 dark:bg-red-950/40'}"
        >
            <p
                class="flex items-center gap-1.5 text-xs font-medium {attAttachment !==
                null
                    ? 'text-emerald-800 dark:text-emerald-300'
                    : 'text-red-800 dark:text-red-300'}"
            >
                {#if attAttachment !== null}
                    <CircleCheck class="size-4" strokeWidth={1.5} />
                    Lampiran bukti (terlampir)
                {:else}
                    <FileText class="size-4" strokeWidth={1.5} />
                    Lampiran bukti dari galeri (wajib)
                {/if}
            </p>
            <label
                ondragenter={(e) => {
                    e.preventDefault();
                    attDragging = true;
                }}
                ondragover={(e) => {
                    e.preventDefault();
                    attDragging = true;
                }}
                ondragleave={() => (attDragging = false)}
                ondrop={handleAttDrop}
                class="mt-2 flex cursor-pointer flex-col items-center justify-center gap-1.5 rounded-xl border border-dashed px-3 py-4 text-center transition-all duration-200 active:scale-[0.99] {attDragging
                    ? 'scale-[1.01] border-primary bg-primary/5 ring-2 ring-primary/20'
                    : 'border-border bg-card/70 hover:border-primary/50 hover:bg-card'}"
            >
                <input
                    bind:this={attFileInput}
                    type="file"
                    accept="image/jpeg,image/png,application/pdf"
                    onchange={handleAttFileChange}
                    class="sr-only"
                />
                <span
                    class="flex size-8 items-center justify-center rounded-full bg-muted text-muted-foreground transition-transform duration-200 {attDragging
                        ? '-translate-y-1 scale-110 bg-primary/15 text-primary'
                        : ''}"
                >
                    <Upload class="size-4" strokeWidth={1.75} />
                </span>
                <span class="text-xs font-medium text-foreground">
                    {attDragging
                        ? 'Lepaskan file di sini...'
                        : attAttachment
                          ? 'Ganti file lampiran'
                          : 'Pilih dari galeri atau tarik file ke sini'}
                </span>
                <span
                    class="text-[11px] {attAttachment !== null
                        ? 'text-emerald-700 dark:text-emerald-400'
                        : 'text-red-700 dark:text-red-400'}"
                >
                    Format JPG/PNG/PDF, maksimal 2 MB.
                </span>
            </label>
            {#if attAttachment}
                <div
                    in:fly={{ y: 6, duration: 200 }}
                    out:fade={{ duration: 150 }}
                    class="mt-2.5 flex items-center justify-between gap-2 rounded-xl border border-emerald-200/80 bg-card px-3 py-2 dark:border-emerald-800/50"
                >
                    <p class="truncate text-xs font-medium text-foreground">
                        {attAttachment.name},
                        <span class="tabular-nums text-muted-foreground">
                            {Math.round(attAttachment.size / 1024)} KB
                        </span>
                    </p>
                    <button
                        type="button"
                        class="shrink-0 cursor-pointer text-xs font-medium text-red-700 hover:underline dark:text-red-400"
                        onclick={clearAttAttachment}
                    >
                        Hapus
                    </button>
                </div>
            {/if}
            {#if attAttachmentError}
                <p class="mt-1.5 text-xs font-medium text-red-700 dark:text-red-400">
                    {attAttachmentError}
                </p>
            {/if}
        </div>

        {#if attFormError}
            <p
                role="alert"
                class="animate-nudge-x rounded-xl border border-red-200 bg-red-50 p-3 text-xs leading-5 text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
            >
                {attFormError}
            </p>
        {/if}

        <Button
            type="button"
            class="h-14 w-full cursor-pointer rounded-[10px] bg-primary text-base font-medium text-white transition-colors hover:bg-[#4E2E17] active:scale-[0.98]"
            disabled={!canSubmitAttendance}
            onclick={submitAttendanceRequest}
        >
            {attSubmitting ? 'Mengirim…' : 'Kirim pengajuan absensi'}
        </Button>
    </div>
{/snippet}

{#if !desktop}
    <Sheet bind:open={formOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            {@render leaveForm()}
        </SheetContent>
    </Sheet>

    <Sheet bind:open={attFormOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[92dvh] overflow-y-auto rounded-t-[20px] bg-card p-5 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
        >
            {@render attendanceForm()}
        </SheetContent>
    </Sheet>
{/if}

<Dialog
    open={attCancelTarget !== null}
    onOpenChange={(open) => {
        if (!open && attCancellingId === null) {
            attCancelTarget = null;
        }
    }}
>
    <DialogContent class="max-w-sm rounded-2xl border-border bg-card p-5 shadow-lg">
        {#if attCancelTarget}
            <h2 class="text-base font-medium text-foreground">
                Batalkan pengajuan absensi ini?
            </h2>
            <p class="mt-1 text-xs leading-5 text-muted-foreground">
                Pengajuan yang dibatalkan tidak dapat dikembalikan.
            </p>
            <div class="mt-3 rounded-xl border border-border bg-background p-3 text-xs text-muted-foreground">
                <div class="flex flex-wrap items-center gap-2">
                    <span class={`${badgeBase} ${toneInfo}`}>
                        {attendanceTypeLabel(attCancelTarget.request_type)}
                    </span>
                    <span class="tabular-nums text-muted-foreground">
                        {formatDate(attCancelTarget.work_date)}
                    </span>
                </div>
                <p class="mt-1.5 text-foreground">
                    {#if attCancelTarget.clock_in_time}
                        Masuk {attCancelTarget.clock_in_time}
                    {/if}
                    {#if attCancelTarget.clock_in_time && attCancelTarget.clock_out_time}
                        ·
                    {/if}
                    {#if attCancelTarget.clock_out_time}
                        Pulang {attCancelTarget.clock_out_time}
                    {/if}
                </p>
            </div>
            <div class="mt-4 flex gap-2.5">
                <Button
                    type="button"
                    variant="outline"
                    class={desktop
                        ? 'h-10 flex-1 cursor-pointer rounded-[10px] text-xs'
                        : 'h-12 flex-1 cursor-pointer rounded-[10px]'}
                    disabled={attCancellingId !== null}
                    onclick={() => {
                        attCancelTarget = null;
                    }}
                >
                    Kembali
                </Button>
                <Button
                    type="button"
                    variant="destructive"
                    class={desktop
                        ? 'h-10 flex-1 cursor-pointer rounded-[10px] text-xs'
                        : 'h-12 flex-1 cursor-pointer rounded-[10px]'}
                    disabled={attCancellingId !== null}
                    onclick={confirmCancelAttendanceRequest}
                >
                    {attCancellingId !== null ? 'Membatalkan…' : 'Ya, batalkan'}
                </Button>
            </div>
        {/if}
    </DialogContent>
</Dialog>

<Dialog
    open={cancelTarget !== null}
    onOpenChange={(open) => {
        if (!open && cancellingId === null) {
            cancelTarget = null;
        }
    }}
>
    <DialogContent class="max-w-sm rounded-2xl border-border bg-card p-5 shadow-lg">
        {#if cancelTarget}
            {@const targetType = typeMeta(cancelTarget.type)}
            <h2 class="text-base font-medium text-foreground">
                Batalkan pengajuan ini?
            </h2>
            <p class="mt-1 text-xs leading-5 text-muted-foreground">
                Pengajuan yang dibatalkan tidak dapat dikembalikan.
            </p>
            <div class="mt-3 rounded-xl border border-border bg-background p-3 text-xs text-muted-foreground">
                <div class="flex flex-wrap items-center gap-2">
                    <span class={targetType.className}>{targetType.label}</span>
                    <span class="tabular-nums text-muted-foreground">
                        {formatDate(cancelTarget.start_date)}
                        {#if cancelTarget.start_date.slice(0, 10) !== cancelTarget.end_date.slice(0, 10)}
                            – {formatDate(cancelTarget.end_date)}
                        {/if}
                    </span>
                </div>
                <p class="mt-1.5 font-medium tabular-nums text-foreground">
                    {formatDays(cancelTarget.total_days)} hari kerja efektif
                </p>
            </div>
            <div class="mt-4 flex gap-2.5">
                <Button
                    type="button"
                    variant="outline"
                    class={desktop
                        ? 'h-10 flex-1 cursor-pointer rounded-[10px] text-xs'
                        : 'h-12 flex-1 cursor-pointer rounded-[10px]'}
                    disabled={cancellingId !== null}
                    onclick={() => {
                        cancelTarget = null;
                    }}
                >
                    Kembali
                </Button>
                <Button
                    type="button"
                    variant="destructive"
                    class={desktop
                        ? 'h-10 flex-1 cursor-pointer rounded-[10px] text-xs'
                        : 'h-12 flex-1 cursor-pointer rounded-[10px]'}
                    disabled={cancellingId !== null}
                    onclick={confirmCancelRequest}
                >
                    {cancellingId !== null ? 'Membatalkan…' : 'Ya, batalkan'}
                </Button>
            </div>
        {/if}
    </DialogContent>
</Dialog>
