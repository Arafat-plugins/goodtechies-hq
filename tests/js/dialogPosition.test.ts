// 31 Dec 2026: the image viewer opened in the lower half of the screen. A rule in app.css set the
// `top` of every dialog, and a rule outside a layer beats every Tailwind class, so the viewer's own
// `top-0` did nothing. Where a dialog sits belongs in its classes, where `cn()` lets one win.
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { twMerge } from 'tailwind-merge';

const read = (path: string): string => readFileSync(new URL(`../../${path}`, import.meta.url), 'utf8');

test('a dialog is placed by its classes, never by app.css', () => {
    const rules = read('resources/css/app.css').replace(/\/\*[\s\S]*?\*\//g, '');

    for (const [, body] of rules.matchAll(/\[data-slot="dialog-content"\][^{]*\{([^}]*)\}/g)) {
        assert.doesNotMatch(body, /(^|[\s;])(top|left|right|bottom|inset|translate|transform)\s*:/);
    }
});

test('the image viewer covers the whole screen', () => {
    const base = /'(bg-background [^']*fixed [^']*)'/.exec(read('resources/js/Components/ui/dialog/DialogContent.vue'))?.[1];
    const viewer = /class="(inset-0 [^"]*)"/.exec(read('resources/js/Components/Messages/ImageLightbox.vue'))?.[1];

    assert.ok(base && viewer);

    const classes = twMerge(base, viewer).split(' ');

    for (const wanted of ['top-0', 'left-0', 'translate-x-0', 'translate-y-0', 'h-svh', 'w-screen']) {
        assert.ok(classes.includes(wanted), `${wanted} is missing`);
    }

    assert.deepEqual(classes.filter((name) => /^(top|left|translate-[xy])-\[/.test(name)), []);
});
