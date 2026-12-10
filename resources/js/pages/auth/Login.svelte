<script module lang="ts">
    export const layout = {
        title: 'Selamat datang kembali!',
        description: 'Silakan masuk dengan akun kerja Anda.',
    };
</script>

<script lang="ts">
    import { Form } from '@inertiajs/svelte';
    import AppHead from '@/components/AppHead.svelte';
    import InputError from '@/components/InputError.svelte';
    import PasswordInput from '@/components/PasswordInput.svelte';
    import { Button } from '@/components/ui/button';
    import { Checkbox } from '@/components/ui/checkbox';
    import { Input } from '@/components/ui/input';
    import { Label } from '@/components/ui/label';
    import { Spinner } from '@/components/ui/spinner';
    import { store } from '@/routes/login';

    let {
        status = '',
    }: {
        status?: string;
    } = $props();
</script>

<AppHead title="Masuk" />

{#if status}
    <div class="mb-4 text-center text-sm font-medium text-emerald-600 dark:text-emerald-400">
        {status}
    </div>
{/if}


<Form
    {...store.form()}
    resetOnSuccess={['password']}
    class="flex flex-col gap-5"
>
    {#snippet children({ errors, processing })}
        <div class="grid gap-5">
            <div class="grid gap-2">
                <Label for="email">NIK atau Email</Label>
                <Input
                    id="email"
                    class="h-12 rounded-[10px] px-4 text-base"
                    type="text"
                    name="email"
                    required
                    autocomplete="email"
                    placeholder="NIK atau email@lsi.co.id"
                />
                <InputError message={errors.email} />
            </div>

            <div class="grid gap-2">
                <Label for="password">Password</Label>
                <PasswordInput
                    id="password"
                    class="h-12 rounded-[10px] px-4 text-base"
                    name="password"
                    required
                    autocomplete="current-password"
                    placeholder="Password"
                />
                <InputError message={errors.password} />
                <p class="text-xs text-muted-foreground">
                    Lupa password? Hubungi HR untuk reset.
                </p>
            </div>

            <div class="flex items-center justify-between">
                <Label for="remember" class="flex items-center space-x-3">
                    <Checkbox id="remember" name="remember" />
                    <span>Ingat saya</span>
                </Label>
            </div>

            <Button
                type="submit"
                class="mt-2 h-14 w-full rounded-[10px] bg-primary text-base font-medium text-primary-foreground transition-colors hover:bg-[#4E2E17] dark:hover:bg-primary/90"
                disabled={processing}
                data-test="login-button"
            >
                {#if processing}<Spinner />{/if}
                Masuk
            </Button>
        </div>
    {/snippet}
</Form>
