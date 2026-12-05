import type { Directive } from 'vue';
import type { Auth } from '@/types/auth';

// Extend ImportMeta interface for Vite...
declare module 'vite/client' {
    interface ImportMetaEnv {
        readonly VITE_APP_NAME: string;
        [key: string]: string | boolean | undefined;
    }

    interface ImportMeta {
        readonly env: ImportMetaEnv;
        readonly glob: <T>(pattern: string) => Record<string, () => Promise<T>>;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        sharedPageProps: {
            name: string;
            // The site's absolute address without a trailing slash, for link previews.
            appUrl: string;
            auth: Auth;
            userAgent: string;
            unreadNotifications: number;
            // Open reports, for moderators and admins; null for everyone else.
            openReports: number | null;
            sidebarOpen: boolean;
            // Google Analytics' measurement ID, and Umami's script, recorder and website, each null
            // while it is off (see lib/consent.ts).
            analytics: {
                google: string | null;
                umami: {
                    script: string;
                    recorder: string | null;
                    websiteId: string;
                } | null;
            };
            // The page's language, the languages to switch to, and the live translations of
            // the page's language (see lib/i18n.ts).
            locale: string;
            languages: {
                code: string;
                name: string;
                native_name: string;
                progress: number;
            }[];
            translations: Record<string, string>;
            [key: string]: unknown;
        };
        flashDataType: {
            status?: string;
        };
    }
}

declare module 'vue' {
    interface GlobalDirectives {
        vFocus: Directive<HTMLElement, boolean | undefined>;
    }

    interface ComponentCustomProperties {
        $inertia: typeof Router;
        $page: Page;
        $headManager: ReturnType<typeof createHeadManager>;
        // Translates an English text of the site; see lib/i18n.ts.
        $t: (text: string, replace?: Record<string, string | number>) => string;
    }
}
