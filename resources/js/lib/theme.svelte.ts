import type { Appearance, ResolvedAppearance } from '@/types';

export type { Appearance, ResolvedAppearance };

export type ThemeState = {
    appearance: {
        value: Appearance;
    };
    resolvedAppearance: () => ResolvedAppearance;
    updateAppearance: (value: Appearance) => void;
};

const appearance = $state<{ value: Appearance }>({ value: 'light' });

const getResolvedAppearance = (): ResolvedAppearance => {
    return 'light';
};

const setCookie = (name: string, value: string, days = 365): void => {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;
    document.cookie = `${name}=${value};path=/;max-age=${maxAge};SameSite=Lax`;
};

const persistAppearance = (value: Appearance): void => {
    if (typeof window === 'undefined') {
        return;
    }

    try {
        window.localStorage.setItem('appearance', value);
    } catch {
        // Ignore storage errors in restricted WebViews (SecurityError / QuotaExceededError)
    }
};

const applyTheme = (): void => {
    if (typeof document === 'undefined') {
        return;
    }

    document.documentElement.classList.remove('dark');
    document.documentElement.style.colorScheme = 'light';
};

export function initializeTheme(): () => void {
    if (typeof window === 'undefined') {
        return () => {};
    }

    persistAppearance('light');
    setCookie('appearance', 'light');

    appearance.value = 'light';
    applyTheme();

    return () => {};
}

export function updateAppearance(value: Appearance): void {
    void value;
    appearance.value = 'light';

    persistAppearance('light');
    setCookie('appearance', 'light');
    applyTheme();
}

export function themeState(): ThemeState {
    return {
        appearance,
        resolvedAppearance: getResolvedAppearance,
        updateAppearance,
    };
}
