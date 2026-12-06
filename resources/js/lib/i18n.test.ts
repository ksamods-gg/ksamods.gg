import { describe, expect, it } from 'vite-plus/test';
import { translate } from './i18n';

const german = { 'by :authors': 'von :authors', Mods: 'Mods (de)' };

describe('translate', () => {
    it('shows the live translation, with its placeholders filled', () => {
        expect(translate('Mods', {}, german)).toBe('Mods (de)');
        expect(translate('by :authors', { authors: 'Maxi' }, german)).toBe(
            'von Maxi',
        );
    });

    it('shows the English text when there is no translation', () => {
        expect(translate('Log in', {}, german)).toBe('Log in');
        expect(translate(':count mods', { count: 3 }, undefined)).toBe(
            '3 mods',
        );
    });

    it('fills a placeholder whose name starts another one, and fills a value only once', () => {
        expect(
            translate('Page :page of :pages', { page: 1, pages: 2 }, german),
        ).toBe('Page 1 of 2');
        expect(translate('by :authors', { authors: ':authors' }, german)).toBe(
            'von :authors',
        );
    });
});
