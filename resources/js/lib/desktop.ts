// Links that open the ksamods desktop app, as its own parser takes them (crates/core/src/deeplink.rs
// in ksamods-desktop): ksamods://<kind>/<id>. The app opens mod links today; packs, vehicles, saves
// and shared instances from its next release on.

export const DESKTOP_RELEASES_URL =
    'https://github.com/ksamods-gg/ksamods-desktop/releases/latest';

export type DesktopLinkKind = 'mod' | 'pack' | 'vehicle' | 'save' | 'instance';

// RFC 0031 ids: 1 to 64 ASCII letters, digits, '-', '_' or '.'.
const ID = /^[A-Za-z0-9._-]{1,64}$/;

export function desktopLink(kind: DesktopLinkKind, id: string): string | null {
    return ID.test(id) ? `ksamods://${kind}/${id}` : null;
}

// The app runs on Windows, Linux and macOS, never on a phone or tablet. Pass the browser's user
// agent from the page props, not navigator's, so a server-side render decides the same way.
export function desktopSupported(userAgent: string): boolean {
    return (
        /Windows|Linux|Macintosh|Mac OS X/.test(userAgent) &&
        !/Android|iPhone|iPad|iPod|Mobi/.test(userAgent)
    );
}
