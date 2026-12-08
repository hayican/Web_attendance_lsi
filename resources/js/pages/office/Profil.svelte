<script module lang="ts">
    import { edit } from '@/routes/profile';

    export const layout = {
        breadcrumbs: [
            {
                title: 'Profil',
                href: edit(),
            },
        ],
    };
</script>

<script lang="ts">
    import { Link, page, router } from '@inertiajs/svelte';
    import Camera from '@lucide/svelte/icons/camera';
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import CircleCheck from '@lucide/svelte/icons/circle-check';
    import FileCheck2 from '@lucide/svelte/icons/file-check-2';
    import LogOut from '@lucide/svelte/icons/log-out';
    import MapPin from '@lucide/svelte/icons/map-pin';
    import Monitor from '@lucide/svelte/icons/monitor';
    import Moon from '@lucide/svelte/icons/moon';
    import Shield from '@lucide/svelte/icons/shield';
    import ShieldCheck from '@lucide/svelte/icons/shield-check';
    import Sun from '@lucide/svelte/icons/sun';
    import User from '@lucide/svelte/icons/user';
    import { onMount } from 'svelte';
    import AppearanceTabs from '@/components/AppearanceTabs.svelte';
    import AppHead from '@/components/AppHead.svelte';
    import TextLink from '@/components/TextLink.svelte';
    import {
        employmentStatusLabel,
        maritalStatusLabel,
        religionLabel,
    } from '@/components/admin/employeeProfileHelpers';
    import {
        Avatar,
        AvatarFallback,
        AvatarImage,
    } from '@/components/ui/avatar';
    import { Button } from '@/components/ui/button';
    import { Sheet, SheetContent } from '@/components/ui/sheet';
    import {
        checkDevicePermissions,
        PERMISSIONS_GRANTED_EVENT,
        requestCameraPermission,
        requestLocationPermission,
        type DevicePermissionsSnapshot,
        type DevicePermissionState,
    } from '@/lib/devicePermissions';
    import { getInitials } from '@/lib/initials';
    import { notify } from '@/lib/statusNotify.svelte';
    import { themeState } from '@/lib/theme.svelte';
    import { timezoneLabel } from '@/lib/timezone';
    import { toUrl } from '@/lib/utils';
    import { edit as editSecurity } from '@/routes/security';
    import { send } from '@/routes/verification';

    type EmployeeProfileProp = {
        nik?: string | null;
        name?: string | null;
        email?: string | null;
        phone?: string | null;
        nik_ktp?: string | null;
        birth_date?: string | null;
        marital_status?: string | null;
        religion?: string | null;
        ktp_address?: string | null;
        current_address?: string | null;
        join_date?: string | null;
        employment_status?: string | null;
        contract_end_date?: string | null;
        bank_account_number?: string | null;
        bank_name?: string | null;
        organization?: string | null;
        job_position?: string | null;
        job_level?: string | null;
    };

    type ProfileUser = {
        name: string;
        email: string;
        nik?: string | null;
        role?: string | null;
        join_date?: string | null;
        employment_status?: string | null;
        consent_accepted_at?: string | null;
        email_verified_at?: string | null;
    };

    let {
        employeeProfile = null,
    }: {
        employeeProfile?: EmployeeProfileProp | null;
    } = $props();

    const user = $derived(page.props.auth.user as ProfileUser);
    const profile = $derived(
        employeeProfile ??
            (page.props.employeeProfile as EmployeeProfileProp | null | undefined) ??
            null,
    );
    const office = $derived(
        (page.props.office as { name?: string; timezone?: string } | undefined) ??
            null,
    );
    const profilePhotoUrl = $derived(
        (page.props.profilePhotoUrl as string | null | undefined) ?? null,
    );
    const initials = $derived(getInitials(user.name));

    const { appearance } = themeState();

    let accountSheetOpen = $state(false);
    let appearanceSheetOpen = $state(false);
    let permissionSheetOpen = $state(false);
    let requestingPermissions = $state(false);
    let permissions = $state<DevicePermissionsSnapshot>({
        geolocation: 'prompt',
        camera: 'prompt',
    });

    const appearanceLabel = $derived(
        appearance.value === 'dark'
            ? 'Gelap'
            : appearance.value === 'light'
              ? 'Terang'
              : 'Sistem',
    );

    function isPermissionReady(state: DevicePermissionState): boolean {
        return state === 'granted' || state === 'unsupported';
    }

    const allPermissionsReady = $derived(
        isPermissionReady(permissions.geolocation) &&
            isPermissionReady(permissions.camera),
    );
    const hasDeniedPermission = $derived(
        permissions.geolocation === 'denied' || permissions.camera === 'denied',
    );
    const permissionSummary = $derived(
        hasDeniedPermission
            ? 'Diblokir'
            : allPermissionsReady
              ? 'Aktif'
              : 'Perlu izin',
    );

    async function refreshPermissions(): Promise<void> {
        permissions = await checkDevicePermissions();
    }

    onMount(() => {
        void refreshPermissions();
    });

    function openPermissionSheet(): void {
        permissionSheetOpen = true;
        void refreshPermissions();
    }

    async function handleGrantPermissions(): Promise<void> {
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
                window.dispatchEvent(
                    new CustomEvent(PERMISSIONS_GRANTED_EVENT, {
                        detail: permissions,
                    }),
                );
                notify.success(
                    'Izin Perangkat Aktif',
                    'Lokasi GPS dan kamera siap digunakan untuk absensi.',
                );
            }
        } finally {
            requestingPermissions = false;
        }
    }

    function permissionStatusMeta(state: DevicePermissionState): {
        label: string;
        className: string;
    } {
        switch (state) {
            case 'granted':
                return {
                    label: 'Aktif',
                    className:
                        'border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300',
                };
            case 'denied':
                return {
                    label: 'Diblokir',
                    className:
                        'border-red-300 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300',
                };
            case 'unsupported':
                return {
                    label: 'Tidak didukung',
                    className:
                        'border-border bg-muted text-muted-foreground',
                };
            default:
                return {
                    label: 'Belum diizinkan',
                    className:
                        'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300',
                };
        }
    }

    function roleLabel(role?: string | null): string {
        switch (role) {
            case 'HR_ADMIN':
                return 'HR Admin';
            case 'EMPLOYEE':
            default:
                return 'Karyawan';
        }
    }

    function formatDate(value?: string | null): string {
        if (!value) {
            return '—';
        }

        const [year, month, day] = value.slice(0, 10).split('-');

        return year && month && day ? `${day}-${month}-${year}` : value;
    }

    function formatConsentDate(value?: string | null): string {
        if (!value) {
            return 'Belum tercatat';
        }

        const parsed = new Date(value);
        if (Number.isNaN(parsed.getTime())) {
            return formatDate(value);
        }

        return new Intl.DateTimeFormat('id-ID', {
            dateStyle: 'medium',
            timeStyle: 'short',
            timeZone: office?.timezone ?? 'Asia/Jakarta',
        }).format(parsed);
    }

    function logout() {
        router.post('/logout');
    }
</script>

<AppHead title="Profil Saya" />

<h1 class="sr-only">Profil Saya</h1>

<div class="flex flex-col gap-4">
    <section class="rounded-[20px] bg-primary p-5 text-white">
        <div class="flex items-center gap-3.5">
            <Avatar class="size-16 shrink-0 border-2 border-white/25 bg-white">
                {#if profilePhotoUrl}
                    <AvatarImage src={profilePhotoUrl} alt={user.name} />
                {/if}
                <AvatarFallback class="bg-white text-base font-medium text-[#4E2E17]">
                    {initials}
                </AvatarFallback>
            </Avatar>

            <div class="min-w-0 flex-1">
                <p class="truncate text-lg leading-6 font-medium text-white">
                    {user.name}
                </p>
                <div class="mt-1 flex flex-wrap items-center gap-2">
                    <span class="text-xs tabular-nums text-white/80">
                        {user.nik ?? '—'}
                    </span>
                    <span
                        class="inline-flex rounded-full border border-white/20 bg-white/15 px-2.5 py-0.5 text-[11px] font-medium text-white"
                    >
                        {roleLabel(user.role)}
                    </span>
                </div>
            </div>
        </div>

        <div class="mt-4 grid grid-cols-2 gap-2.5 rounded-2xl bg-black/15 p-3">
            <div>
                <p class="text-[11px] text-white/70">Cabang</p>
                <p class="mt-0.5 truncate text-sm font-medium text-white">
                    {office?.name ?? '—'}
                </p>
            </div>
            <div>
                <p class="text-[11px] text-white/70">Bergabung</p>
                <p class="mt-0.5 text-sm font-medium tabular-nums text-white">
                    {formatDate(user.join_date)}
                </p>
            </div>
        </div>
    </section>

    <section class="overflow-hidden rounded-2xl border border-border bg-card">
        <div class="border-b border-border px-4 py-3">
            <h2 class="text-base font-medium text-foreground">Data Pribadi &amp; Kepegawaian</h2>
            <p class="mt-0.5 text-xs text-muted-foreground">
                Data berikut dikelola secara terpusat oleh HR Admin (hanya lihat).
            </p>
        </div>

        <dl class="grid grid-cols-1 gap-x-4 gap-y-3 px-4 py-3.5 text-xs sm:grid-cols-2">
            <div>
                <dt class="text-muted-foreground">ID Karyawan (NIK)</dt>
                <dd class="mt-0.5 font-mono font-medium tabular-nums text-foreground">
                    {profile?.nik ?? user.nik ?? '—'}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">No. Telepon / HP</dt>
                <dd class="mt-0.5 font-medium tabular-nums text-foreground">
                    {profile?.phone ?? '—'}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">NIK KTP</dt>
                <dd class="mt-0.5 font-mono font-medium tabular-nums text-foreground">
                    {profile?.nik_ktp ?? '—'}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Tanggal Lahir</dt>
                <dd class="mt-0.5 font-medium tabular-nums text-foreground">
                    {formatDate(profile?.birth_date)}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Status Pernikahan</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {maritalStatusLabel(profile?.marital_status)}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Agama</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {religionLabel(profile?.religion)}
                </dd>
            </div>
            <div class="sm:col-span-2">
                <dt class="text-muted-foreground">Alamat KTP</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {profile?.ktp_address ?? '—'}
                </dd>
            </div>
            <div class="sm:col-span-2">
                <dt class="text-muted-foreground">Alamat Domisili Saat Ini</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {profile?.current_address ?? '—'}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Status Kerja</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {employmentStatusLabel(profile?.employment_status ?? user.employment_status)}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Tanggal Bergabung</dt>
                <dd class="mt-0.5 font-medium tabular-nums text-foreground">
                    {formatDate(profile?.join_date ?? user.join_date)}
                </dd>
            </div>
            {#if profile?.employment_status === 'KONTRAK' || profile?.contract_end_date}
                <div>
                    <dt class="text-muted-foreground">Berakhir Kontrak</dt>
                    <dd class="mt-0.5 font-medium tabular-nums text-foreground">
                        {formatDate(profile?.contract_end_date)}
                    </dd>
                </div>
            {/if}
            <div>
                <dt class="text-muted-foreground">Organisasi / Divisi</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {profile?.organization ?? '—'}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Jabatan &amp; Level</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {profile?.job_position ?? '—'}
                    {profile?.job_level ? ` (${profile.job_level})` : ''}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Nama Bank</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {profile?.bank_name ?? '—'}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Nomor Rekening Bank</dt>
                <dd class="mt-0.5 font-mono font-medium tabular-nums text-foreground">
                    {profile?.bank_account_number ?? '—'}
                </dd>
            </div>
        </dl>
    </section>

    <section class="overflow-hidden rounded-2xl border border-border bg-card">
        <div class="border-b border-border px-4 py-3">
            <h2 class="text-base font-medium text-foreground">Pengaturan</h2>
        </div>

        <div class="divide-y divide-border">
            <button
                type="button"
                onclick={() => {
                    accountSheetOpen = true;
                }}
                class="flex min-h-14 w-full cursor-pointer items-center justify-between gap-3 px-4 py-2.5 text-left transition-colors hover:bg-muted/50 active:scale-[0.99]"
            >
                <span class="flex min-w-0 items-center gap-3">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-[10px] bg-muted text-muted-foreground"
                    >
                        <User class="size-[18px]" strokeWidth={1.5} />
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-foreground">
                            Informasi akun
                        </span>
                        <span class="block truncate text-xs text-muted-foreground">
                            {user.email}
                        </span>
                    </span>
                </span>
                <span class="flex shrink-0 items-center gap-1.5 text-xs text-muted-foreground">
                    {#if !user.email_verified_at}
                        <span
                            class="rounded-full border border-amber-300 bg-amber-50 px-2 py-0.5 text-[11px] font-medium text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300"
                        >
                            Verifikasi
                        </span>
                    {/if}
                    <ChevronRight class="size-4" strokeWidth={1.5} />
                </span>
            </button>

            <Link
                href={toUrl(editSecurity())}
                class="flex min-h-14 w-full items-center justify-between gap-3 px-4 py-2.5 text-left transition-colors hover:bg-muted/50 active:scale-[0.99]"
            >
                <span class="flex min-w-0 items-center gap-3">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-[10px] bg-muted text-muted-foreground"
                    >
                        <Shield class="size-[18px]" strokeWidth={1.5} />
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-foreground">
                            Keamanan akun
                        </span>
                        <span class="block text-xs text-muted-foreground">
                            Ganti password
                        </span>
                    </span>
                </span>
                <ChevronRight class="size-4 shrink-0 text-muted-foreground" strokeWidth={1.5} />
            </Link>

            <button
                type="button"
                onclick={() => {
                    appearanceSheetOpen = true;
                }}
                class="flex min-h-14 w-full cursor-pointer items-center justify-between gap-3 px-4 py-2.5 text-left transition-colors hover:bg-muted/50 active:scale-[0.99]"
            >
                <span class="flex min-w-0 items-center gap-3">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-[10px] bg-muted text-muted-foreground"
                    >
                        {#if appearance.value === 'dark'}
                            <Moon class="size-[18px]" strokeWidth={1.5} />
                        {:else if appearance.value === 'light'}
                            <Sun class="size-[18px]" strokeWidth={1.5} />
                        {:else}
                            <Monitor class="size-[18px]" strokeWidth={1.5} />
                        {/if}
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-foreground">
                            Tampilan
                        </span>
                        <span class="block text-xs text-muted-foreground">
                            Mode {appearanceLabel}
                        </span>
                    </span>
                </span>
                <span class="flex shrink-0 items-center gap-1 text-xs text-muted-foreground">
                    <span>{appearanceLabel}</span>
                    <ChevronRight class="size-4" strokeWidth={1.5} />
                </span>
            </button>

            <button
                type="button"
                onclick={openPermissionSheet}
                class="flex min-h-14 w-full cursor-pointer items-center justify-between gap-3 px-4 py-2.5 text-left transition-colors hover:bg-muted/50 active:scale-[0.99]"
            >
                <span class="flex min-w-0 items-center gap-3">
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-[10px] bg-muted text-muted-foreground"
                    >
                        <ShieldCheck class="size-[18px]" strokeWidth={1.5} />
                    </span>
                    <span class="min-w-0">
                        <span class="block text-sm font-medium text-foreground">
                            Perizinan
                        </span>
                        <span class="block text-xs text-muted-foreground">
                            GPS, kamera &amp; persetujuan UU PDP
                        </span>
                    </span>
                </span>
                <span class="flex shrink-0 items-center gap-1.5 text-xs text-muted-foreground">
                    <span
                        class="rounded-full border px-2 py-0.5 text-[11px] font-medium {hasDeniedPermission
                            ? 'border-red-300 bg-red-50 text-red-700 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300'
                            : allPermissionsReady
                              ? 'border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300'
                              : 'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300'}"
                    >
                        {permissionSummary}
                    </span>
                    <ChevronRight class="size-4" strokeWidth={1.5} />
                </span>
            </button>
        </div>
    </section>

    <Button
        type="button"
        variant="outline"
        class="h-12 w-full cursor-pointer rounded-[10px] border-red-200 bg-card text-sm font-medium text-red-700 transition-colors hover:bg-red-50 hover:text-red-800 active:scale-[0.98] dark:border-red-900/60 dark:text-red-400 dark:hover:bg-red-950/50 dark:hover:text-red-300"
        onclick={logout}
    >
        <LogOut class="size-4" strokeWidth={1.5} />
        Keluar dari akun
    </Button>
</div>

<Sheet bind:open={accountSheetOpen}>
    <SheetContent
        side="bottom"
        class="max-h-[85dvh] overflow-y-auto rounded-t-2xl p-4 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
    >
        <div class="mx-auto w-full max-w-lg">
            <div class="pr-8">
                <h2 class="text-base font-semibold text-foreground">Informasi akun</h2>
                <p class="mt-0.5 text-xs leading-5 text-muted-foreground">
                    Perubahan data karyawan hanya dapat dilakukan HR melalui Master Data.
                </p>
            </div>

            <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3 border-t border-border pt-3.5 text-xs">
                <div class="col-span-2">
                    <dt class="text-muted-foreground">Nama</dt>
                    <dd class="mt-0.5 font-medium text-foreground">{profile?.name ?? user.name}</dd>
                </div>
                <div class="col-span-2">
                    <dt class="text-muted-foreground">Email</dt>
                    <dd class="mt-0.5 font-medium break-all text-foreground">{profile?.email ?? user.email}</dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">NIK</dt>
                    <dd class="mt-0.5 font-medium tabular-nums text-foreground">
                        {profile?.nik ?? user.nik ?? '—'}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Cabang</dt>
                    <dd class="mt-0.5 font-medium text-foreground">
                        {office?.name ?? '—'}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Role</dt>
                    <dd class="mt-0.5 font-medium text-foreground">
                        {roleLabel(user.role)}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Status kerja</dt>
                    <dd class="mt-0.5 font-medium text-foreground">
                        {employmentStatusLabel(profile?.employment_status ?? user.employment_status)}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Nama Bank</dt>
                    <dd class="mt-0.5 font-medium text-foreground">
                        {profile?.bank_name ?? '—'}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Nomor Rekening</dt>
                    <dd class="mt-0.5 font-mono font-medium tabular-nums text-foreground">
                        {profile?.bank_account_number ?? '—'}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Zona waktu</dt>
                    <dd class="mt-0.5 font-medium text-foreground">
                        {timezoneLabel(office?.timezone, '—')}
                    </dd>
                </div>
                <div>
                    <dt class="text-muted-foreground">Bergabung</dt>
                    <dd class="mt-0.5 font-medium tabular-nums text-foreground">
                        {formatDate(profile?.join_date ?? user.join_date)}
                    </dd>
                </div>
            </dl>

            {#if !user.email_verified_at}
                <p
                    class="mt-4 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-200"
                >
                    Email belum terverifikasi.
                    <TextLink href={send()} as="button">
                        Kirim ulang tautan verifikasi
                    </TextLink>
                    .
                </p>

                {#if page.props.status === 'verification-link-sent'}
                    <p class="mt-2 text-xs font-medium text-emerald-700 dark:text-emerald-400">
                        Tautan verifikasi baru telah dikirim ke email Anda.
                    </p>
                {/if}
            {/if}
        </div>
    </SheetContent>
</Sheet>

<Sheet bind:open={appearanceSheetOpen}>
    <SheetContent
        side="bottom"
        class="max-h-[80dvh] overflow-y-auto rounded-t-2xl p-4 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
    >
        <div class="mx-auto w-full max-w-lg">
            <div class="mb-3.5 pr-8">
                <h2 class="text-base font-semibold text-foreground">Tampilan</h2>
                <p class="mt-0.5 text-xs text-muted-foreground">
                    Pilih tema tampilan aplikasi yang paling nyaman untuk Anda.
                </p>
            </div>
            <AppearanceTabs orientation="vertical" />
        </div>
    </SheetContent>
</Sheet>

<Sheet bind:open={permissionSheetOpen}>
    <SheetContent
        side="bottom"
        class="max-h-[85dvh] overflow-y-auto rounded-t-2xl p-4 pb-[calc(1.25rem_+_env(safe-area-inset-bottom))]"
    >
        {@const geoMeta = permissionStatusMeta(permissions.geolocation)}
        {@const camMeta = permissionStatusMeta(permissions.camera)}
        <div class="mx-auto w-full max-w-lg">
            <div class="pr-8">
                <h2 class="flex items-center gap-1.5 text-base font-semibold text-foreground">
                    <ShieldCheck class="size-4 text-primary" />
                    Perizinan Perangkat &amp; Privasi
                </h2>
                <p class="mt-0.5 text-xs leading-snug text-muted-foreground">
                    Status izin lokasi GPS, kamera selfie, dan persetujuan data pribadi UU PDP.
                </p>
            </div>

            <div class="mt-3.5 space-y-2">
                <div
                    class="flex items-center justify-between gap-2 rounded-xl border border-border bg-muted/60 px-3 py-2.5"
                >
                    <div class="flex min-w-0 items-center gap-2.5">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-card text-primary shadow-2xs"
                        >
                            <MapPin class="size-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-foreground">Lokasi GPS</p>
                            <p class="text-[11px] text-muted-foreground">
                                Verifikasi koordinat saat absen &amp; kunjungan
                            </p>
                        </div>
                    </div>
                    <span
                        class="inline-flex shrink-0 items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap {geoMeta.className}"
                    >
                        {#if permissions.geolocation === 'granted'}
                            <CircleCheck class="size-3" />
                        {/if}
                        {geoMeta.label}
                    </span>
                </div>

                <div
                    class="flex items-center justify-between gap-2 rounded-xl border border-border bg-muted/60 px-3 py-2.5"
                >
                    <div class="flex min-w-0 items-center gap-2.5">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-card text-primary shadow-2xs"
                        >
                            <Camera class="size-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-foreground">Kamera Selfie</p>
                            <p class="text-[11px] text-muted-foreground">
                                Bukti foto kehadiran langsung
                            </p>
                        </div>
                    </div>
                    <span
                        class="inline-flex shrink-0 items-center gap-1 rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap {camMeta.className}"
                    >
                        {#if permissions.camera === 'granted'}
                            <CircleCheck class="size-3" />
                        {/if}
                        {camMeta.label}
                    </span>
                </div>
            </div>

            {#if hasDeniedPermission}
                <p
                    role="alert"
                    class="mt-3 rounded-xl border border-red-200 bg-red-50 p-2.5 text-xs leading-snug text-red-800 dark:border-red-800/60 dark:bg-red-950/50 dark:text-red-300"
                >
                    Izin diblokir browser. Ketuk ikon setelan / gembok di bilah alamat browser,
                    ubah Lokasi &amp; Kamera menjadi Izinkan, lalu muat ulang halaman.
                </p>
            {/if}

            <div class="mt-3.5">
                <Button
                    type="button"
                    class="h-12 w-full cursor-pointer rounded-xl active:scale-[0.98]"
                    disabled={requestingPermissions || allPermissionsReady}
                    onclick={handleGrantPermissions}
                >
                    {requestingPermissions
                        ? 'Meminta izin browser…'
                        : allPermissionsReady
                          ? 'Lokasi & Kamera Sudah Aktif'
                          : 'Izinkan Lokasi & Kamera'}
                </Button>
            </div>

            <div class="mt-3.5 rounded-xl border border-border bg-card p-3">
                <div class="flex items-start justify-between gap-2">
                    <div class="flex min-w-0 items-start gap-2.5">
                        <span
                            class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-muted text-primary"
                        >
                            <FileCheck2 class="size-4" />
                        </span>
                        <div class="min-w-0">
                            <p class="text-xs font-semibold text-foreground">
                                Persetujuan UU PDP
                            </p>
                            <p class="mt-0.5 text-[11px] text-muted-foreground">
                                Pemrosesan data lokasi GPS dan foto kehadiran karyawan.
                            </p>
                            <p class="mt-1 text-[11px] font-medium text-foreground">
                                Disetujui: {formatConsentDate(user.consent_accepted_at)}
                            </p>
                        </div>
                    </div>
                    <span
                        class="inline-flex shrink-0 items-center rounded border px-1.5 py-0.5 text-[11px] font-medium whitespace-nowrap {user.consent_accepted_at
                            ? 'border-emerald-300 bg-emerald-50 text-emerald-700 dark:border-emerald-800/60 dark:bg-emerald-950/50 dark:text-emerald-300'
                            : 'border-amber-300 bg-amber-50 text-amber-800 dark:border-amber-800/60 dark:bg-amber-950/50 dark:text-amber-300'}"
                    >
                        {user.consent_accepted_at ? 'Disetujui' : 'Belum'}
                    </span>
                </div>
            </div>
        </div>
    </SheetContent>
</Sheet>
