<?php
/** Shared look of the dashboard: avatars and CSS class names. */
declare(strict_types=1);

defined('APP') || exit;

const UI_CARD  = 'rounded-2xl border border-slate-200 bg-white p-5 shadow-sm sm:p-6';
const UI_INPUT = 'mt-1 w-full rounded-xl border border-slate-300 bg-white px-3 py-2 text-sm focus:border-indigo-500 focus:outline-none focus:ring-2 focus:ring-indigo-200';
const UI_BTN   = 'inline-block rounded-xl bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-sm hover:bg-indigo-700';
const UI_BTN2  = 'inline-block rounded-xl border border-slate-300 bg-white px-4 py-2 text-sm font-semibold hover:bg-slate-50';
const UI_PRE   = 'max-h-72 overflow-auto rounded-xl bg-slate-900 p-3 text-xs text-slate-100';

/** The 10 profile pictures: [name, background, skin, hair colour, extra drawing]. */
function avatar_list(): array
{
    $hair = static fn (string $d): string => '<path d="' . $d . '" fill="HAIR"/>';
    $short = $hair('M17 29c0-12 7-17 15-17s15 5 15 17c-3-6-7-9-10-10-4 4-12 6-20 4z');
    $long  = $hair('M15 46V29c0-11 7-18 17-18s17 7 17 18v17h-6V28c-6 0-12-3-15-8-2 4-4 7-7 8v18z');
    $glass = '<g fill="none" stroke="#1f2937" stroke-width="1.8"><circle cx="26" cy="31" r="4.5"/><circle cx="38" cy="31" r="4.5"/><path d="M30.5 31h3"/></g>';

    return [
        ['Aarav',   '#c7d2fe', '#f2c29b', '#2b2118', $short],
        ['Diya',    '#fbcfe8', '#f5cba7', '#3b2314', $long],
        ['Kabir',   '#bbf7d0', '#d9a066', '#111827', $short . '<path d="M22 37c2 10 18 10 20 0-4 3-6 1-10 1s-6 2-10-1z" fill="#111827"/>'],
        ['Meera',   '#fde68a', '#e8b48a', '#4a2c2a', $long . $glass . '<circle cx="32" cy="23" r="1.6" fill="#dc2626"/>'],
        ['Rohan',   '#bae6fd', '#f2c29b', '#7c4a21', $short . $glass],
        ['Simran',  '#ddd6fe', '#d9a066', '#1f130c', '<circle cx="32" cy="11" r="7" fill="HAIR"/>' . $short],
        ['Arjun',   '#fecaca', '#c98e5a', '#111827', '<path d="M15 27c0-21 34-21 34 0l-4-2c-8-4-18-4-26 0z" fill="#ea580c"/><path d="M24 14l8 8 8-8" stroke="#c2410c" stroke-width="2" fill="none"/>'],
        ['Zoya',    '#a7f3d0', '#f5cba7', '#0f766e', '<path d="M14 48V28c0-23 36-23 36 0v20l-7-3V30c0-16-22-16-22 0v15z" fill="HAIR"/>'],
        ['Vikram',  '#e2e8f0', '#e8b48a', '#6b7280', $hair('M17 30c-1-9 3-14 7-15l2 5 4-7 3 6 5-5 1 7 6-2c2 3 3 7 2 11-3-5-6-7-9-8-5 4-13 6-21 8z')],
        ['Robo',    '#fed7aa', '#cbd5e1', '#475569', '<path d="M32 17V8" stroke="HAIR" stroke-width="2.5"/><circle cx="32" cy="7" r="3.5" fill="#ef4444"/><rect x="21" y="26" width="22" height="10" rx="5" fill="#1e293b"/><circle cx="27" cy="31" r="2.2" fill="#22d3ee"/><circle cx="37" cy="31" r="2.2" fill="#22d3ee"/>'],
    ];
}

/** Inline SVG of avatar number 0-9. */
function avatar_svg(int $index, string $class = 'h-10 w-10'): string
{
    $list = avatar_list();
    [$name, $bg, $skin, $hairColour, $extra] = $list[(($index % 10) + 10) % 10];

    return '<svg viewBox="0 0 64 64" class="' . $class . ' shrink-0 rounded-full" role="img" aria-label="' . $name . '">'
        . '<circle cx="32" cy="32" r="32" fill="' . $bg . '"/>'
        . '<path d="M10 64c2-14 11-19 22-19s20 5 22 19z" fill="#4f46e5"/>'
        . '<circle cx="32" cy="31" r="15" fill="' . $skin . '"/>'
        . '<circle cx="26" cy="31" r="1.8" fill="#1f2937"/><circle cx="38" cy="31" r="1.8" fill="#1f2937"/>'
        . '<path d="M27 39q5 4 10 0" stroke="#7f1d1d" stroke-width="1.8" fill="none" stroke-linecap="round"/>'
        . str_replace('HAIR', $hairColour, $extra)
        . '</svg>';
}
