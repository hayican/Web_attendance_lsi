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
    import Palette from '@lucide/svelte/icons/palette';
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
    import { edit as editAppearance } from '@/routes/appearance';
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
        (page.props.office as { name?: string } | undefined) ?? null,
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
            return 'Ã¢â‚¬â€';
        }

        const [year, month, day] = value.slice(0, 10).split('-');

        return year && month && day ? `${day}-${month}-${year}` : value;
    }

    function logout() {
        router.post('/logout');
    }
</script>

{#snippet accountDetails()}
    <dl class="space-y-2 text-[11px]">
        <div class="flex items-start justify-between gap-3">
            <dt class="text-stone-500">Nama lengkap</dt>
            <dd class="text-right font-medium text-stone-900">{user.name}</dd>
        </div>
        <div class="flex items-start justify-between gap-3">
            <dt class="text-stone-500">Alamat email</dt>
            <dd class="text-right font-medium text-stone-900">{user.email}</dd>
        </div>
    </dl>

    <p class="mt-2 text-[11px] leading-snug text-stone-500">
        Perubahan nama dan email hanya dapat dilakukan HR melalui Master Data.
    </p>

    <div class="mt-2.5">
        <TextLink
            href={toUrl(editSecurity())}
            class="text-xs font-semibold text-[#8B5A2B]"
        >
            Ganti password
        </TextLink>
    </div>

    {#if !user.email_verified_at}
        <p class="mt-2 text-[11px] leading-snug text-yellow-800">
            Email belum terverifikasi.
            <TextLink href={send()} as="button">
                Kirim ulang tautan verifikasi
            </TextLink>
            .
        </p>

        {#if page.props.status === 'verification-link-sent'}
            <p class="text-[11px] font-medium text-green-700">
                Tautan verifikasi baru telah dikirim ke email Anda.
            </p>
        {/if}
    {/if}
{/snippet}

<AppHead title="Profil Saya" />

<h1 class="sr-only">Profil Saya</h1>

<div class="flex flex-col gap-3.5">
        <section
            class="overflow-hidden rounded-2xl border border-stone-200/90 bg-white shadow-xs"
        >
            <div
                class="h-14 bg-gradient-to-r from-[#8B5A2B] via-[#8B5A2B] to-[#8B5A2B]"
                aria-hidden="true"
            ></div>
            <div class="px-4 pb-4">
                <div class="flex items-start gap-3">
                    <Avatar
                        class="-mt-8 size-16 shrink-0 border-2 border-white bg-[#F0EFEC] shadow-xs ring-1 ring-stone-200"
                    >
                        {#if profilePhotoUrl}
                            <AvatarImage src={profilePhotoUrl} alt={user.name} />
                        {/if}
                        <AvatarFallback
                            class="bg-[#F0EFEC] text-base font-semibold text-[#8B5A2B]"
                        >
                            {initials}
                        </AvatarFallback>
                    </Avatar>

                    <div class="min-w-0 pt-2">
                        <p class="truncate text-sm font-semibold text-stone-900">
                            {user.name}
                        </p>
                        <div class="mt-0.5 flex flex-wrap items-center gap-1.5">
                            <span
                                class="font-mono text-xs tabular-nums text-stone-500"
                            >
                                {user.nik ?? 'Ã¢â‚¬â€'}
                            </span>
                            <span
                                class="inline-flex rounded-md border border-[#8B5A2B]/25 bg-[#F0EFEC] px-1.5 py-0.5 text-[10px] font-medium text-[#8B5A2B]"
                            >
                                {roleLabel(user.role)}
                            </span>
                        </div>
                    </div>
                </div>

                <dl
                    class="mt-4 grid grid-cols-2 gap-x-3 gap-y-2.5 border-t border-stone-100 pt-3 text-[11px]"
                >
                    <div>
                        <dt class="text-stone-500">Cabang</dt>
                        <dd class="mt-0.5 font-medium text-stone-900">
                            {office?.name ?? 'Ã¢â‚¬â€'}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-stone-500">Bergabung</dt>
                        <dd class="mt-0.5 font-mono font-medium tabular-nums text-stone-900">
                            {formatDate(user.join_date)}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-stone-500">Organisasi</dt>
                        <dd class="mt-0.5 font-medium text-stone-900">
                            {user.organization ?? 'Ã¢â‚¬â€'}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-stone-500">Jabatan</dt>
                        <dd class="mt-0.5 font-medium text-stone-900">
                            {user.job_position ?? 'Ã¢â‚¬â€'}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-stone-500">Level</dt>
                        <dd class="mt-0.5 font-medium text-stone-900">
                            {user.job_level ?? 'Ã¢â‚¬â€'}
                        </dd>
                    </div>
                    <div>
                        <dt class="text-stone-500">Status Kepegawaian</dt>
                        <dd class="mt-0.5 font-medium text-stone-900">
                            {user.employment_status ?? 'Ã¢â‚¬â€'}
                        </dd>
                    </div>
                    <div class="col-span-2">
                        <dt class="text-stone-500">Persetujuan UU PDP</dt>
                        <dd class="mt-0.5 font-mono font-medium tabular-nums text-stone-900">
                            {formatDate(user.consent_accepted_at)}
                        </dd>
                    </div>
                </dl>
            </div>
        </section>

        <section
            class="rounded-2xl border border-stone-200/90 bg-white p-4 shadow-xs"
        >
            <h2 class="text-sm font-semibold text-stone-900">Data Akun</h2>
            <p class="mt-0.5 text-[11px] leading-snug text-stone-500">
                Profil bersifat read-only; hubungi HR untuk perubahan data.
            </p>

            <div class="mt-3">
                {@render accountDetails()}
            </div>
        </section>

        <section
            class="rounded-2xl border border-stone-200/90 bg-white p-4 shadow-xs"
        >
            <h2 class="text-sm font-semibold text-stone-900">
                Keamanan &amp; Tampilan
            </h2>

            <div class="mt-2 divide-y divide-stone-100">
                <Link
                    href={toUrl(editSecurity())}
                    class="flex min-h-12 items-center justify-between gap-2 text-sm text-stone-800 transition hover:text-[#8B5A2B] active:scale-[0.99]"
                >
                    <span class="flex items-center gap-2.5">
                        <span
                            class="flex size-8 items-center justify-center rounded-lg bg-[#F0EFEC] text-[#8B5A2B]"
                        >
                            <Shield class="size-4" />
                        </span>
                        <span class="font-medium">Keamanan Akun</span>
                    </span>
                    <span class="flex items-center gap-1 text-[11px] text-stone-500">
                        Password &amp; 2FA
                        <ChevronRight class="size-4 text-stone-400" />
                    </span>
                </Link>

                <Link
                    href={toUrl(editAppearance())}
                    class="flex min-h-12 items-center justify-between gap-2 text-sm text-stone-800 transition hover:text-[#8B5A2B] active:scale-[0.99]"
                >
                    <span class="flex items-center gap-2.5">
                        <span
                            class="flex size-8 items-center justify-center rounded-lg bg-[#F0EFEC] text-[#8B5A2B]"
                        >
                            <Palette class="size-4" />
                        </span>
                        <span class="font-medium">Tampilan</span>
                    </span>
                    <span class="flex items-center gap-1 text-[11px] text-stone-500">
                        Mode Terang
                        <ChevronRight class="size-4 text-stone-400" />
                    </span>
                </Link>
            </div>
        </section>

        <Button
            type="button"
            variant="outline"
            class="min-h-12 w-full cursor-pointer rounded-xl border-red-300 text-red-700 transition hover:bg-red-50 hover:text-red-800 active:scale-[0.98]"
            onclick={logout}
        >
            <LogOut class="size-4" />
            Keluar dari Akun
        </Button>
    </div>
