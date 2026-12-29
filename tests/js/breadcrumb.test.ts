import assert from 'node:assert/strict';
import { registerHooks } from 'node:module';
import { test } from 'node:test';
import { isKeyboardOpen } from '../../resources/js/lib/phoneKeyboard.ts';

// `@/` is Vite's; Node is told here where it points.
registerHooks({
    resolve: (specifier, context, next) =>
        next(specifier.startsWith('@/') ? new URL(`../../resources/js/${specifier.slice(2)}.ts`, import.meta.url).href : specifier, context),
});

const { buildBreadcrumbs } = await import('../../resources/js/lib/breadcrumb.ts');

const icon = {} as never;
const nav = [
    { label: 'Workforce', items: [{ label: 'Employees', href: '/admin/employees', icon }] },
    { label: 'Admin', items: [{ label: 'Users & Roles', href: '/admin/employees?view=access', icon }] },
    { label: 'Reports', items: [{ label: 'Reports', href: '/admin/reports', icon }, { label: 'Task', title: 'Task report', href: '/admin/reports/task', icon }] },
];
const last = (url: string) => buildBreadcrumbs(nav, url).at(-1)?.label;

test('the top bar names the page that is open (decision 13-18)', () => {
    assert.equal(last('/admin/employees'), 'Employees');
    assert.equal(last('/admin/employees?search=tapu'), 'Employees');
    assert.equal(last('/admin/employees?view=access'), 'Users & Roles');
    assert.equal(last('/admin/employees?search=tapu&view=access'), 'Users & Roles');
    assert.equal(last('/admin/employees/3'), '#3');
    assert.equal(last('/admin/reports/task?month=2026-12'), 'Task report');
});

test('a keyboard is told from a toolbar', () => {
    assert.equal(isKeyboardOpen(840, 500), true);
    assert.equal(isKeyboardOpen(840, 790), false);
});
