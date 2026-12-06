import { usePage } from '@inertiajs/vue3';

// The site's community translations. Every text the site shows is written in English as
// t('English text') in a script, or $t('English text') in a template, and that English text is
// its key. A placeholder is written :name and filled from `replace`:
// t('by :authors', { authors }). The live translations of the page's language arrive once as
// the `translations` shared prop; a text without one shows in English.
export function t(
    text: string,
    replace: Record<string, string | number> = {},
): string {
    return translate(
        text,
        replace,
        usePage().props.translations as Record<string, string> | undefined,
    );
}

// What t() shows, given the page's translations: the translation or the English text, with its
// placeholders filled in one pass and by whole names, so :page leaves :pages alone and a
// filled-in value is never filled in again.
export function translate(
    text: string,
    replace: Record<string, string | number>,
    translations: Record<string, string> | undefined,
): string {
    return (translations?.[text] ?? text).replace(
        /:([A-Za-z_][A-Za-z0-9_]*)/g,
        (placeholder, name: string) =>
            Object.hasOwn(replace, name) ? String(replace[name]) : placeholder,
    );
}
