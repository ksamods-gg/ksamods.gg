// What visitors use on the site, sent to Umami as events: every link, button, choice and form.
// Listening starts only once Umami's script has loaded, which happens only after the visitor
// allowed statistics (see lib/consent.ts). Text typed into fields is never read.

type Data = Record<string, string>;

// One thing the visitor used, reduced to what an event may say about it.
export type Used = {
    kind: 'link' | 'button' | 'choice' | 'form';
    // The text shown on it. Empty on private pages, whose texts stay out of statistics.
    label: string;
    // Where a link or a form leads.
    target?: string;
    download?: boolean;
    // What a choice was set to.
    value?: string;
};

// Parts of the page that statistics leave out: session recordings skip them (rrweb's own class
// name), and events from inside them carry no texts.
export const PRIVATE = 'rr-block';

export function eventFor(used: Used, here: URL): { name: string; data: Data } {
    const data: Data = { page: here.pathname };

    if (used.label) {
        data.label = used.label;
    }

    if (used.value) {
        data.value = used.value;
    }

    if (!used.target) {
        return { name: used.kind, data };
    }

    // Addresses go without their query, which can carry search words and tokens.
    const to = new URL(used.target, here);

    if (to.origin !== here.origin) {
        return {
            name: 'outbound-link',
            data: { ...data, to: to.origin + to.pathname },
        };
    }

    data.to = to.pathname;

    const download =
        used.kind === 'link' &&
        (used.download || /\/downloads?(\/|$)/.test(to.pathname));

    return { name: download ? 'download' : used.kind, data };
}

export function track(name: string, data?: Data): void {
    (
        window as unknown as {
            umami?: { track: (name: string, data?: Data) => void };
        }
    ).umami?.track(name, data);
}

function text(value: string | null | undefined): string {
    return (value ?? '').replace(/\s+/g, ' ').trim().slice(0, 80);
}

function labelOf(element: Element): string {
    if (element.closest(`.${PRIVATE}`)) {
        return '';
    }

    const named =
        element.getAttribute('aria-label') || element.getAttribute('title');

    if (named) {
        return text(named);
    }

    return (
        fieldLabel(
            element.closest('label')?.textContent,
            element.textContent,
        ) || text(element.textContent || element.getAttribute('name'))
    );
}

// The text of the label around a field, without the field's own text: a select's options.
export function fieldLabel(
    label: string | null | undefined,
    own: string | null | undefined,
): string {
    return text((label ?? '').replace(own ?? '', ''));
}

function send(used: Used): void {
    const { name, data } = eventFor(used, new URL(location.href));
    track(name, data);
}

let listening = false;

export function listen(): void {
    if (listening) {
        return;
    }

    listening = true;

    document.addEventListener(
        'click',
        (event) => {
            const element = (event.target as Element | null)?.closest(
                'a[href], button, [role="button"], summary, input[type="submit"], input[type="button"]',
            );

            // Umami counts elements that name their own event.
            if (!element || element.closest('[data-umami-event]')) {
                return;
            }

            if (element instanceof HTMLAnchorElement) {
                send({
                    kind: 'link',
                    label: labelOf(element),
                    target: element.href,
                    download: element.hasAttribute('download'),
                });
            } else {
                send({ kind: 'button', label: labelOf(element) });
            }
        },
        true,
    );

    document.addEventListener(
        'change',
        (event) => {
            const element = event.target;
            const hidden =
                element instanceof Element && element.closest(`.${PRIVATE}`);

            if (element instanceof HTMLSelectElement) {
                send({
                    kind: 'choice',
                    label: labelOf(element),
                    value: hidden
                        ? undefined
                        : text(element.selectedOptions[0]?.textContent),
                });
            } else if (
                element instanceof HTMLInputElement &&
                (element.type === 'checkbox' || element.type === 'radio')
            ) {
                send({
                    kind: 'choice',
                    label: labelOf(element),
                    value: element.checked ? 'on' : 'off',
                });
            }
        },
        true,
    );

    document.addEventListener(
        'submit',
        (event) => {
            const form = event.target;

            if (form instanceof HTMLFormElement) {
                send({
                    kind: 'form',
                    label: text(form.getAttribute('aria-label')),
                    target: form.getAttribute('action') ?? undefined,
                });
            }
        },
        true,
    );
}
