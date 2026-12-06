import { describe, expect, it } from 'vite-plus/test';
import { eventFor, fieldLabel } from './analytics';

const here = new URL('https://ksamods.gg/mods?search=secret');

describe('eventFor', () => {
    it('names a link by where it leads, without the query of either address', () => {
        expect(
            eventFor(
                {
                    kind: 'link',
                    label: 'OhMyStars',
                    target: '/mods/ohmystars?tab=reviews',
                },
                here,
            ),
        ).toEqual({
            name: 'link',
            data: { page: '/mods', label: 'OhMyStars', to: '/mods/ohmystars' },
        });
    });

    it('tells links to other sites apart', () => {
        expect(
            eventFor(
                {
                    kind: 'link',
                    label: 'GitHub',
                    target: 'https://github.com/a/b?token=1',
                },
                here,
            ),
        ).toEqual({
            name: 'outbound-link',
            data: {
                page: '/mods',
                label: 'GitHub',
                to: 'https://github.com/a/b',
            },
        });
    });

    it('counts a download link as a download', () => {
        expect(
            eventFor(
                {
                    kind: 'link',
                    label: 'Install',
                    target: '/shares/7/download',
                },
                here,
            ).name,
        ).toBe('download');
        expect(
            eventFor(
                {
                    kind: 'link',
                    label: 'Save',
                    target: '/files/a.zip',
                    download: true,
                },
                here,
            ).name,
        ).toBe('download');
    });

    it('keeps a private page to its address: no label and no value', () => {
        expect(
            eventFor(
                { kind: 'button', label: '' },
                new URL('https://ksamods.gg/settings'),
            ),
        ).toEqual({ name: 'button', data: { page: '/settings' } });
    });

    it('says what a choice was set to, and where a form goes', () => {
        expect(
            eventFor(
                { kind: 'choice', label: 'Language', value: 'Deutsch' },
                here,
            ).data,
        ).toEqual({
            page: '/mods',
            label: 'Language',
            value: 'Deutsch',
        });
        expect(
            eventFor({ kind: 'form', label: '', target: '/logout' }, here),
        ).toEqual({
            name: 'form',
            data: { page: '/mods', to: '/logout' },
        });
    });
});

describe('fieldLabel', () => {
    it('names a select by its label, not by its options', () => {
        expect(
            fieldLabel(
                'Sort by RelevanceMost downloaded',
                'RelevanceMost downloaded',
            ),
        ).toBe('Sort by');
        expect(fieldLabel('Show all versions', '')).toBe('Show all versions');
        expect(fieldLabel(undefined, 'Install')).toBe('');
    });
});
