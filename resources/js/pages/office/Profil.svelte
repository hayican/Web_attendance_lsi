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
    import ChevronRight from '@lucide/svelte/icons/chevron-right';
    import LogOut from '@lucide/svelte/icons/log-out';
    import Shield from '@lucide/svelte/icons/shield';
    import AppHead from '@/components/AppHead.svelte';
    import TextLink from '@/components/TextLink.svelte';
    import {
        Avatar,
        AvatarFallback,
        AvatarImage,
    } from '@/components/ui/avatar';
    import { Button } from '@/components/ui/button';
    import { getInitials } from '@/lib/initials';
    import { toUrl } from '@/lib/utils';
    import { edit as editSecurity } from '@/routes/security';
    import { send } from '@/routes/verification';

    type ProfileUser = {
        name: string;
        email: string;
        nik?: string | null;
        role?: string | null;
        join_date?: string | null;
        organization?: string | null;
        job_position?: string | null;
        job_level?: string | null;
        employment_status?: string | null;
        consent_accepted_at?: string | null;
        email_verified_at?: string | null;
    };

    const user = $derived(page.props.auth.user as ProfileUser);
    const office = $derived(
        (page.props.office as { name?: string; timezone?: string } | undefined) ??
            null,
    );
    const profilePhotoUrl = $derived(
        (page.props.profilePhotoUrl as string | null | undefined) ?? null,
    );
    const initials = $derived(getInitials(user.name));

    function roleLabel(role?: string | null): string {
        switch (role) {
            case 'EMPLOYEE_OFFICE':
                return 'Staf Kantor';
            case 'EMPLOYEE_SALES':
                return 'Tim Sales';
            case 'HR_ADMIN':
                return 'HR Admin';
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

    function timezoneLabel(tz?: string | null): string {
        if (tz === 'Asia/Jakarta') {
            return 'WIB';
        }
        if (tz === 'Asia/Makassar') {
            return 'WITA';
        }
        if (tz === 'Asia/Jayapura') {
            return 'WIT';
        }
        return tz ?? '—';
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

    <section class="rounded-2xl border border-border bg-white p-4">
        <h2 class="text-base font-medium text-foreground">Informasi akun</h2>
        <p class="mt-0.5 text-xs leading-5 text-muted-foreground">
            Perubahan data karyawan hanya dapat dilakukan HR melalui Master Data.
        </p>

        <dl class="mt-4 grid grid-cols-2 gap-x-4 gap-y-3 border-t border-border pt-3.5 text-xs">
            <div class="col-span-2">
                <dt class="text-muted-foreground">Alamat email</dt>
                <dd class="mt-0.5 font-medium text-foreground">{user.email}</dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Jabatan</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {user.job_position ?? '—'}
                </dd>
            </div>
            <div>
                <dt class="text-muted-foreground">Zona waktu</dt>
                <dd class="mt-0.5 font-medium text-foreground">
                    {timezoneLabel(office?.timezone)}
                </dd>
            </div>
        </dl>

        {#if !user.email_verified_at}
            <p class="mt-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-xs leading-5 text-amber-900">
                Email belum terverifikasi.
                <TextLink href={send()} as="button">
                    Kirim ulang tautan verifikasi
                </TextLink>
                .
            </p>

            {#if page.props.status === 'verification-link-sent'}
                <p class="mt-2 text-xs font-medium text-emerald-700">
                    Tautan verifikasi baru telah dikirim ke email Anda.
                </p>
            {/if}
        {/if}
    </section>

    <section class="rounded-2xl border border-border bg-white p-4">
        <h2 class="text-base font-medium text-foreground">Keamanan</h2>

        <div class="mt-2">
            <Link
                href={toUrl(editSecurity())}
                class="flex min-h-12 items-center justify-between gap-2 py-1 text-sm text-foreground transition-colors hover:text-primary active:scale-[0.99]"
            >
                <span class="flex items-center gap-3">
                    <span
                        class="flex size-9 items-center justify-center rounded-[10px] bg-muted text-muted-foreground"
                    >
                        <Shield class="size-[18px]" strokeWidth={1.5} />
                    </span>
                    <span class="font-medium">Keamanan akun</span>
                </span>
                <span class="flex items-center gap-1 text-xs text-muted-foreground">
                    Ganti password
                    <ChevronRight class="size-4" strokeWidth={1.5} />
                </span>
            </Link>
        </div>
    </section>

    <Button
        type="button"
        variant="outline"
        class="h-12 w-full cursor-pointer rounded-[10px] border-red-200 bg-white text-sm font-medium text-red-700 transition-colors hover:bg-red-50 hover:text-red-800 active:scale-[0.98]"
        onclick={logout}
    >
        <LogOut class="size-4" strokeWidth={1.5} />
        Keluar dari akun
    </Button>
</div>
