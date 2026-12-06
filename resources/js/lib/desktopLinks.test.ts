import { describe, expect, it } from 'vite-plus/test';
import { desktopLink, desktopSupported } from './desktop';

describe('desktopLink', () => {
    it('builds each kind the app opens', () => {
        expect(desktopLink('mod', 'Oxidizer.StarMap')).toBe(
            'ksamods://mod/Oxidizer.StarMap',
        );
        expect(desktopLink('pack', 'purrline-rocketworks')).toBe(
            'ksamods://pack/purrline-rocketworks',
        );
        expect(desktopLink('instance', 'a'.repeat(24))).toBe(
            `ksamods://instance/${'a'.repeat(24)}`,
        );
    });

    it('refuses an id the app would refuse', () => {
        for (const id of ['', 'a/b', 'a b', '../x', 'a'.repeat(65)]) {
            expect(desktopLink('mod', id)).toBeNull();
        }
    });
});

describe('desktopSupported', () => {
    it('offers the app on Windows, Linux and macOS, not on phones', () => {
        expect(
            desktopSupported('Mozilla/5.0 (Windows NT 10.0; Win64; x64)'),
        ).toBe(true);
        expect(
            desktopSupported('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0)'),
        ).toBe(true);
        expect(desktopSupported('Mozilla/5.0 (X11; Linux x86_64)')).toBe(true);
        expect(desktopSupported('Mozilla/5.0 (Linux; Android 14) Mobile')).toBe(
            false,
        );
        expect(
            desktopSupported('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0)'),
        ).toBe(false);
    });
});
