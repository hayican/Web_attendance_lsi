<script lang="ts">
    import { Link, router } from '@inertiajs/svelte';
    import ArrowLeft from '@lucide/svelte/icons/arrow-left';
    import Bell from '@lucide/svelte/icons/bell';
    import CalendarCheck from '@lucide/svelte/icons/calendar-check';
    import Camera from '@lucide/svelte/icons/camera';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import Clock from '@lucide/svelte/icons/clock';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import ShieldCheck from '@lucide/svelte/icons/shield-check';
    import User from '@lucide/svelte/icons/user';
    import { onMount, type Component, type Snippet } from 'svelte';
    import AppLogoIcon from '@/components/AppLogoIcon.svelte';
    import StatusNotificationHost from '@/components/StatusNotificationHost.svelte';
    import { Button } from '@/components/ui/button';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import { Toaster } from '@/components/ui/sonner';
    import { currentUrlState } from '@/lib/currentUrl.svelte';
    import { isInAppBrowser } from '@/lib/deviceCheck';
    import {
        checkDevicePermissions,
        PERMISSIONS_GRANTED_EVENT,
        requestCameraPermission,
        requestLocationPermission,
        type DevicePermissionsSnapshot,
        type DevicePermissionState,
    } from '@/lib/devicePermissions';
    import { notify } from '@/lib/statusNotify.svelte';
    import { toUrl } from '@/lib/utils';
    import {
        history,
        office as attendanceOffice,
        sales as attendanceSales,
    } from '@/routes/attendance';
    import { index as leaveIndex } from '@/routes/leave';
    import { edit as profileEdit } from '@/routes/profile';

    type ShellOffice = {
        name: string;
        timezone: string;
    };

    type NavItem = {
        label: string;
        href: string;
        icon: Component;
    };

    type AppNotification = {
        id: string;
        title: string;
        message: string;
        read: boolean;
        url: string | null;
        created_at: string | null;
    };

    let {
        office = null,
        serverTimeIso = null,
        auth,
        notifications = [],
        unreadNotifications = 0,
        children,
    }: {
        office?: ShellOffice | null;
        serverTimeIso?: string | null;
        auth?: { user?: { role?: string } };
        notifications?: AppNotification[];
        unreadNotifications?: number;
        children?: Snippet;
    } = $props();

    const PERMISSION_DISMISS_KEY = 'lsi_perm_sheet_dismissed';

    let notificationSheetOpen = $state(false);
    let permissionSheetOpen = $state(false);
    let permissionSheetEverOpened = false;
    let requestingPermissions = $state(false);
    let permissionsReady = $state(false);
    let permissions = $state<DevicePermissionsSnapshot>({
        geolocation: 'prompt',
        camera: 'prompt',
    });
    let permissionCloseTimer: ReturnType<typeof setTimeout> | null = null;

    function isDismissedInSession(): boolean {
        try {
            return (
                window.sessionStorage.getItem(PERMISSION_DISMISS_KEY) === '1'
            );
        } catch {
            return false;
        }
    }

    function markDismissedInSession(): void {
        try {
            window.sessionStorage.setItem(PERMISSION_DISMISS_KEY, '1');
        } catch {
            // Ignore storage restrictions.
        }
    }

    function isPermissionReady(state: DevicePermissionState): boolean {
        return state === 'granted' || state === 'unsupported';
    }

    function permissionStatusMeta(state: DevicePermissionState): {
        label: string;
        className: string;
    } {
        switch (state) {
            case 'granted':
                return {
                    label: 'Aktif',
                    className: 'border-green-300 bg-green-50 text-green-700',
                };
            case 'denied':
                return {
                    label: 'Diblokir',
                    className: 'border-red-300 bg-red-50 text-red-700',
                };
            case 'unsupported':
                return {
                    label: 'Tidak didukung',
                    className: 'border-stone-300 bg-stone-100 text-stone-700',
                };
            default:
                return {
                    label: 'Belum diizinkan',
                    className: 'border-yellow-300 bg-yellow-50 text-yellow-800',
                };
        }
    }

    const hasDeniedPermission = $derived(
        permissions.geolocation === 'denied' || permissions.camera === 'denied',
    );
    const allPermissionsGranted = $derived(
        isPermissionReady(permissions.geolocation) &&
            isPermissionReady(permissions.camera),
    );

    function dismissPermissionSheet() {
        markDismissedInSession();
        permissionSheetOpen = false;
    }

    $effect(() => {
        if (permissionSheetOpen) {
            permissionSheetEverOpened = true;
        } else if (permissionSheetEverOpened && !allPermissionsGranted) {
            markDismissedInSession();
        }
    });

    async function handleGrantPermissions() {
        if (requestingPermissions) {
            return;
        }

        requestingPermissions = true;

        try {
            let nextGeo = permissions.geolocation;
            if (!isPermissionReady(nextGeo)) {
                nextGeo = await requestLocationPermission();
                permissions = { ...permissions, geolocation: nextGeo };
            }

            let nextCam = permissions.camera;
            if (!isPermissionReady(nextCam)) {
                nextCam = await requestCameraPermission();
                permissions = { ...permissions, camera: nextCam };
            }

            if (isPermissionReady(nextGeo) && isPermissionReady(nextCam)) {
                permissionsReady = true;
                window.dispatchEvent(
                    new CustomEvent(PERMISSIONS_GRANTED_EVENT, {
                        detail: permissions,
                    }),
                );

                if (permissionCloseTimer) {
                    clearTimeout(permissionCloseTimer);
                }
                permissionCloseTimer = setTimeout(() => {
                    permissionSheetOpen = false;
                    permissionsReady = false;
                    notify.success(
                        'Izin Perangkat Aktif',
                        'Lokasi GPS dan kamera siap digunakan untuk absensi.',
                    );
                }, 450);
            }
        } finally {
            requestingPermissions = false;
        }
    }

    function openNotifications() {
        notificationSheetOpen = true;

        if (unreadNotifications > 0) {
            router.post('/notifications/read-all', {}, { preserveScroll: true });
        }
    }

    const url = currentUrlState();
    const role = $derived(auth?.user?.role ?? 'EMPLOYEE_OFFICE');
    const isHrAdmin = $derived(role === 'HR_ADMIN');
    const isSales = $derived(role === 'EMPLOYEE_SALES');
    const timezoneLabel = $derived(
        office?.timezone === 'Asia/Makassar' ? 'WITA' : 'WIB',
    );

    const navItems = $derived.by<NavItem[]>(() => {
        const primary: NavItem = isSales
            ? {
                  label: 'Kunjungan',
                  href: toUrl(attendanceSales()),
                  icon: MapPin,
              }
            : {
                  label: 'Absen',
                  href: toUrl(attendanceOffice()),
                  icon: MapPin,
              };

        return [
            primary,
            {
                label: isSales ? 'Cuti & Izin' : 'Cuti & Dinas',
                href: toUrl(leaveIndex()),
                icon: CalendarCheck,
            },
            {
                label: 'Riwayat',
                href: toUrl(history()),
                icon: Clock,
            },
            {
                label: 'Profil',
                href: toUrl(profileEdit()),
                icon: User,
            },
        ];
    });

    let clockTickMs = $state(0);
    let clockOffsetMs = 0;
    let timer: ReturnType<typeof setInterval> | null = null;

    const nowMs = $derived(
        clockTickMs !== 0
            ? clockTickMs
            : serverTimeIso !== null
              ? Date.parse(serverTimeIso)
              : Date.now(),
    );

    onMount(() => {
        clockOffsetMs =
            (serverTimeIso !== null ? Date.parse(serverTimeIso) : Date.now()) -
            Date.now();
        clockTickMs = Date.now() + clockOffsetMs;
        timer = setInterval(() => {
            clockTickMs = Date.now() + clockOffsetMs;
        }, 1000);

        if (!isInAppBrowser() && !isDismissedInSession()) {
            void checkDevicePermissions().then((snapshot) => {
                permissions = snapshot;
                if (
                    !isPermissionReady(snapshot.geolocation) ||
                    !isPermissionReady(snapshot.camera)
                ) {
                    permissionSheetOpen = true;
                }
            });
        }

        return () => {
            if (timer) {
                clearInterval(timer);
            }
            if (permissionCloseTimer) {
                clearTimeout(permissionCloseTimer);
            }
        };
    });

    const clockText = $derived.by(() => {
        if (!office?.timezone) {
            return '';
        }

        return new Intl.DateTimeFormat('id-ID', {
            timeZone: office.timezone,
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hourCycle: 'h23',
        }).format(new Date(nowMs));
    });
</script>

<div
    class="flex min-h-dvh flex-col bg-gradient-to-b from-[#8B5E3C]/10 via-[#F8F7F4] to-[#F8F7F4]"
>
    <header
        class="sticky top-0 z-30 h-13 shrink-0 border-b border-stone-200/80 bg-white/90 backdrop-blur"
    >
        <div
            class="mx-auto flex h-full w-full max-w-lg items-center justify-between gap-2 px-3"
        >
            <div class="flex min-w-0 items-center gap-2">
                {#if isHrAdmin}
                    <Link
                        href="/admin/dashboard"
                        class="-ml-1 flex min-h-11 min-w-11 items-center justify-center rounded-lg text-stone-600 transition hover:bg-[#F5EDE6] hover:text-[#6F3E1D]"
                        aria-label="Kembali ke dashboard HR"
                    >
                        <ArrowLeft class="size-4" />
                    </Link>
                {:else}
                    <AppLogoIcon class="h-7 w-auto shrink-0" />
                {/if}
                <div class="flex min-w-0 items-center gap-1.5">
                    <p class="truncate text-xs font-semibold text-stone-900">
                        {office?.name ?? 'Absensi'}
                    </p>
                    <span
                        class="shrink-0 rounded-md border border-[#8B5E3C]/20 bg-[#F5EDE6] px-1.5 py-0.5 text-[10px] font-medium text-[#6F3E1D]"
                    >
                        {timezoneLabel}
                    </span>
                </div>
            </div>

            <div class="flex items-center gap-1.5">
                <button
                    type="button"
                    class="relative flex min-h-11 min-w-11 cursor-pointer items-center justify-center rounded-lg text-stone-600 transition hover:bg-[#F5EDE6] hover:text-[#6F3E1D] active:scale-95"
                    aria-label="Notifikasi"
                    onclick={openNotifications}
                >
                    <Bell
                        class="size-4 {unreadNotifications > 0
                            ? 'animate-bell-wiggle text-[#6F3E1D]'
                            : ''}"
                    />
                    {#if unreadNotifications > 0}
                        <span
                            class="animate-pop-in absolute top-1.5 right-1.5 flex size-4 items-center justify-center rounded-full bg-red-600 text-[9px] font-semibold text-white ring-2 ring-white"
                        >
                            {unreadNotifications > 9 ? '9+' : unreadNotifications}
                        </span>
                    {/if}
                </button>
                {#if clockText}
                    <p
                        class="rounded-md bg-stone-100 px-2 py-1 font-mono text-xs font-semibold tabular-nums text-stone-800"
                        aria-label="Jam server"
                    >
                        {clockText}
                    </p>
                {/if}
            </div>
        </div>
    </header>

    <Sheet bind:open={notificationSheetOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[80dvh] overflow-y-auto rounded-t-2xl p-4 pb-[calc(1rem_+_env(safe-area-inset-bottom))]"
        >
            <div class="mb-3 flex items-center justify-between pr-8">
                <h2 class="text-base font-semibold text-stone-900">
                    Notifikasi
                </h2>
                {#if notifications.length > 0}
                    <span
                        class="rounded-full bg-[#F5EDE6] px-2 py-0.5 text-[11px] font-medium text-[#6F3E1D]"
                    >
                        {notifications.length} pesan
                    </span>
                {/if}
            </div>
            {#if notifications.length === 0}
                <div
                    class="rounded-xl border border-dashed border-stone-300 bg-stone-50 p-5 text-center"
                >
                    <Bell class="mx-auto size-5 text-stone-400" />
                    <p class="mt-2 text-sm font-medium text-stone-700">
                        Belum ada notifikasi
                    </p>
                    <p class="mt-0.5 text-xs text-stone-500">
                        Pembaruan status absensi dan pengajuan akan muncul di sini.
                    </p>
                </div>
            {:else}
                <div class="flex flex-col gap-2">
                    {#each notifications as item (item.id)}
                        {#if item.url}
                            <a
                                href={item.url}
                                class="animate-pop-in flex items-start gap-2.5 rounded-xl border border-stone-200 bg-white p-3 text-xs transition hover:border-[#8B5E3C]/40 hover:bg-[#F5EDE6]/30"
                            >
                                {#if !item.read}
                                    <span
                                        class="mt-1.5 size-2 shrink-0 rounded-full bg-[#6F3E1D]"
                                    ></span>
                                {/if}
                                <div class="min-w-0">
                                    <p class="text-sm font-medium text-stone-900">
                                        {item.title}
                                    </p>
                                    <p class="mt-0.5 text-stone-600">
                                        {item.message}
                                    </p>
                                </div>
                            </a>
                        {:else}
                            <div
                                class="animate-pop-in flex items-start gap-2.5 rounded-xl border border-stone-200 bg-white p-3 text-xs"
                            >
                                {#if !item.read}
                                    <span
                                        class="mt-1.5 size-2 shrink-0 rounded-full bg-[#6F3E1D]"
                                    ></span>
                                {/if}
                                <div class="min-w-0">
                                    <p class="text-sm font-medium text-stone-900">
                                        {item.title}
                                    </p>
                                    <p class="mt-0.5 text-stone-600">
                                        {item.message}
                                    </p>
                                </div>
                            </div>
                        {/if}
                    {/each}
                </div>
            {/if}
        </SheetContent>
    </Sheet>

    <Sheet bind:open={permissionSheetOpen}>
        <SheetContent
            side="bottom"
            class="max-h-[85dvh] overflow-y-auto rounded-t-2xl p-4 pb-[calc(1rem_+_env(safe-area-inset-bottom))]"
        >
            {@const geoMeta = permissionStatusMeta(permissions.geolocation)}
            {@const camMeta = permissionStatusMeta(permissions.camera)}
            <div class="pr-8">
                <p class="flex items-center gap-1.5 text-base font-semibold text-stone-900">
                    <ShieldCheck class="size-4 text-[#6F3E1D]" />
                    Izin Lokasi &amp; Kamera
                </p>
                <p class="mt-0.5 text-xs leading-snug text-stone-500">
                    Browser membutuhkan izin lokasi GPS dan kamera selfie agar
                    absensi berjalan lancar.
                </p>
            </div>

            <div class="mt-3 space-y-2">
                <div
                    class="flex items-center justify-between gap-2 rounded-xl border border-stone-200 bg-stone-50 px-3 py-2.5"
                >
                    <div class="flex min-w-0 items-center gap-2.5">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-white text-[#6F3E1D] shadow-2xs"
                        >
                            <MapPin class="size-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-stone-900">
                                Lokasi GPS
                            </p>
                            <p class="text-[11px] text-stone-500">
                                Cek jarak dari kantor saat absen
                            </p>
                        </div>
                    </div>
                    <span
                        class="inline-flex shrink-0 items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap {geoMeta.className}"
                    >
                        {#if permissions.geolocation === 'granted'}
                            <CircleCheck class="animate-check-pop size-3" />
                        {/if}
                        {geoMeta.label}
                    </span>
                </div>

                <div
                    class="flex items-center justify-between gap-2 rounded-xl border border-stone-200 bg-stone-50 px-3 py-2.5"
                >
                    <div class="flex min-w-0 items-center gap-2.5">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-white text-[#6F3E1D] shadow-2xs"
                        >
                            <Camera class="size-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-stone-900">
                                Kamera Selfie
                            </p>
                            <p class="text-[11px] text-stone-500">
                                Verifikasi wajah saat Clock-In &amp; Clock-Out
                            </p>
                        </div>
                    </div>
                    <span
                        class="inline-flex shrink-0 items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap {camMeta.className}"
                    >
                        {#if permissions.camera === 'granted'}
                            <CircleCheck class="animate-check-pop size-3" />
                        {/if}
                        {camMeta.label}
                    </span>
                </div>
            </div>

            {#if permissionsReady}
                <p
                    role="status"
                    class="animate-pop-in mt-3 flex items-center gap-1.5 rounded-xl border border-green-300 bg-green-50 p-2.5 text-xs font-medium text-green-800"
                >
                    <CircleCheck class="animate-check-pop size-4 shrink-0 text-green-700" />
                    Lokasi GPS dan kamera aktif. Siap untuk absen.
                </p>
            {:else if hasDeniedPermission}
                <p
                    role="alert"
                    class="animate-nudge-x mt-3 rounded-xl border border-red-200 bg-red-50 p-2.5 text-xs leading-snug text-red-800"
                >
                    Izin diblokir browser. Ketuk ikon setelan di bilah alamat
                    browser, izinkan Lokasi &amp; Kamera, lalu muat ulang halaman.
                </p>
            {/if}

            <div class="mt-3.5 flex flex-col gap-2">
                <Button
                    type="button"
                    class="min-h-12 w-full cursor-pointer rounded-xl active:scale-[0.98]"
                    disabled={requestingPermissions || permissionsReady}
                    onclick={handleGrantPermissions}
                >
                    {requestingPermissions
                        ? 'Meminta izin browser…'
                        : 'Izinkan Lokasi & Kamera'}
                </Button>
                {#if !permissionsReady}
                    <Button
                        type="button"
                        variant="outline"
                        class="min-h-11 w-full cursor-pointer rounded-xl border-stone-300 text-stone-700"
                        disabled={requestingPermissions}
                        onclick={dismissPermissionSheet}
                    >
                        Nanti saja
                    </Button>
                {/if}
            </div>
        </SheetContent>
    </Sheet>

    <main
        class="mx-auto w-full max-w-lg flex-1 px-3 py-3.5 pb-[calc(5rem_+_env(safe-area-inset-bottom))]"
    >
        {@render children?.()}
    </main>

    <nav
        class="fixed inset-x-0 bottom-0 z-30 border-t border-stone-200/90 bg-white/95 backdrop-blur pb-[env(safe-area-inset-bottom)]"
        aria-label="Navigasi utama"
    >
        <div class="mx-auto grid h-16 w-full max-w-lg grid-cols-4 px-1.5">
            {#each navItems as item (item.href)}
                {@const active = url.isCurrentUrl(item.href, url.currentUrl)}
                <Link
                    href={item.href}
                    class="flex min-h-12 flex-col items-center justify-center gap-0.5 text-[11px] font-medium transition active:scale-95 {active
                        ? 'text-[#6F3E1D]'
                        : 'text-stone-500 hover:text-stone-800'}"
                    aria-current={active ? 'page' : undefined}
                >
                    <span
                        class="flex h-7 w-12 items-center justify-center rounded-full transition-colors {active
                            ? 'bg-[#F5EDE6] text-[#6F3E1D]'
                            : 'bg-transparent'}"
                    >
                        <item.icon class="size-[18px]" />
                    </span>
                    <span class={active ? 'font-semibold' : ''}>
                        {item.label}
                    </span>
                </Link>
            {/each}
        </div>
    </nav>

    <StatusNotificationHost />
    <Toaster />
</div>
