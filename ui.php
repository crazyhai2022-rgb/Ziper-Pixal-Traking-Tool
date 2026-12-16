<?php
/** Shared look of the dashboard: avatars and CSS class names. */
declare(strict_types=1);

defined('APP') || exit;

const UI_CARD  = 'rounded-2xl border border-white/10 bg-[#19191b] p-4 sm:p-5';
const UI_INPUT = 'mt-1 w-full rounded-xl border border-white/15 bg-white/[0.06] px-3 py-2.5 text-sm text-white placeholder:text-slate-400 focus:border-emerald-400 focus:outline-none focus:ring-2 focus:ring-emerald-400/30';
const UI_BTN   = 'inline-block rounded-lg bg-[#15803d] px-4 py-2.5 text-center text-sm font-medium text-white hover:bg-[#166534]';
const UI_BTN2  = 'inline-block rounded-xl border border-white/15 bg-white/[0.06] px-4 py-2.5 text-center text-sm font-semibold text-slate-200 hover:bg-white/10';
const UI_PRE   = 'max-h-72 overflow-auto rounded-xl bg-black/50 p-3 text-xs text-slate-200';

function brand(string $size = 'text-lg'): string
{
    return '<span class="inline-flex items-center gap-2 font-extrabold tracking-tight ' . $size . '">'
        . '<img src="logo.png" alt="" class="h-[2.1em] w-[2.1em] rounded-xl bg-white">'
        . '<span class="text-white">SkyPay<span class="text-[#4ade80]">Track</span></span></span>';
}

/** Outline icons for the menu (24px, stroke = current text colour). */
function icon(string $name, string $class = 'h-5 w-5'): string
{
    $paths = [
        'home'     => '<path d="M4 10.5 12 4l8 6.5V19a1 1 0 0 1-1 1h-4v-5H9v5H5a1 1 0 0 1-1-1z"/>',
        'settings' => '<circle cx="12" cy="12" r="3.2"/><path d="M12 2.8v2.4M12 18.8v2.4M21.2 12h-2.4M5.2 12H2.8M18.5 5.5l-1.7 1.7M7.2 16.8l-1.7 1.7M18.5 18.5l-1.7-1.7M7.2 7.2 5.5 5.5"/>',
        'logs'     => '<path d="M7 3h7l5 5v13H7a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2z"/><path d="M14 3v5h5M9 13h6M9 17h6"/>',
        'admin'    => '<path d="M12 3 5 6v5c0 4.5 3 8.3 7 10 4-1.7 7-5.5 7-10V6z"/><path d="m9 12 2 2 4-4"/>',
        'plus'     => '<path d="M12 4.5v15M4.5 12h15"/>',
        'logout'   => '<path d="M10 4H6a1 1 0 0 0-1 1v14a1 1 0 0 0 1 1h4M15 8l4 4-4 4M19 12H9"/>',
    ];

    return '<svg viewBox="0 0 24 24" class="' . $class . '" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}

/** Profile pictures by group. A picture's number is its position in the whole list: avatars/<number>.jpg */
function avatar_groups(): array
{
    return [
        'Cute Girls'  => ['Riya', 'Anaya', 'Myra', 'Kiara', 'Saanvi', 'Aadhya', 'Pihu', 'Ira', 'Navya', 'Tara'],
        'Style Girls' => ['Isha', 'Sara', 'Nisha', 'Tanya', 'Pooja'],
        'Style Boys'  => ['Aarav', 'Kabir', 'Rohan', 'Arjun', 'Vivaan'],
        'Business'    => ['Tower', 'Twin', 'Plaza', 'Dome', 'Mall', 'Slope', 'City', 'Sky', 'Studio', 'Peak'],
    ];
}

/** All picture names, numbered from 0. */
function avatar_list(): array
{
    return array_merge(...array_values(avatar_groups()));
}

function avatar_svg(int $index, string $class = 'h-10 w-10'): string
{
    $list  = avatar_list();
    $index = isset($list[$index]) ? $index : 0;

    return '<img src="avatars/' . $index . '.jpg" alt="" aria-label="' . $list[$index] . '" loading="lazy" decoding="async" class="' . $class . ' shrink-0 rounded-full bg-white object-cover">';
}
