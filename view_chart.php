<?php
/** Sales graph: line chart by hour, day, week or month, with an optional line for the period before. */
declare(strict_types=1);

defined('APP') || exit;

$chartData = [
    'today'    => date('Y-m-d'),
    'hour'     => (int) date('G'),
    'currency' => $current['currency'],
    'days'     => (object) chart_days($pid, $current['currency']),
    'hours'    => chart_hours($pid, $current['currency']),
];
?>
<section class="<?= UI_CARD ?>" id="sales-graph">
  <div class="flex flex-wrap items-center justify-between gap-2">
    <h2 class="text-sm font-semibold sm:text-base">Sales graph</h2>
    <div class="flex w-full rounded-lg bg-white/[0.06] p-0.5 text-xs font-medium sm:w-auto" role="group" aria-label="Graph period">
      <?php foreach (['hourly' => 'Today', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly'] as $mode => $label): ?>
        <button type="button" data-mode="<?= $mode ?>" class="flex-1 rounded-md px-3 py-1.5 sm:flex-none"><?= $label ?></button>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="mt-3 grid grid-cols-2 gap-2" data-compare></div>

  <div class="mt-3 flex items-center justify-between">
    <button type="button" data-move="-1" class="flex h-9 w-9 items-center justify-center rounded-lg bg-white/[0.06] text-lg disabled:invisible" aria-label="Older">‹</button>
    <p class="text-xs font-medium text-slate-300" data-range></p>
    <button type="button" data-move="1" class="flex h-9 w-9 items-center justify-center rounded-lg bg-white/[0.06] text-lg disabled:invisible" aria-label="Newer">›</button>
  </div>

  <div class="mt-3 touch-pan-y select-none" data-plot></div>

  <div class="mt-1 flex items-center justify-center gap-4 text-[10px] text-slate-400" data-legend>
    <span class="flex items-center gap-1.5"><i class="block h-0.5 w-5 rounded bg-emerald-400"></i><span data-legend-now></span></span>
    <span class="flex items-center gap-1.5" data-legend-before><i class="block w-5 border-t-2 border-dashed border-slate-500"></i><span></span></span>
  </div>

  <div class="mt-3 rounded-xl border border-white/10 bg-white/[0.03] p-3" aria-live="polite">
    <p class="text-xs font-medium text-slate-300" data-detail-title></p>
    <dl class="mt-2 grid grid-cols-2 gap-x-3 gap-y-2 sm:grid-cols-4" data-detail></dl>
  </div>
  <p class="mt-2 text-[11px] text-slate-500" data-highest></p>
</section>
<script type="application/json" id="sales-data"><?= json_encode($chartData, JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script nonce="<?= csp_nonce() ?>">
(() => {
  const root = document.getElementById('sales-graph');
  const data = JSON.parse(document.getElementById('sales-data').textContent);
  const q = (name) => root.querySelector('[data-' + name + ']');
  const DAY = 86400000;
  const today = Date.parse(data.today + 'T00:00:00Z');
  const key = (t) => new Date(t).toISOString().slice(0, 10);
  const fmt = (t, opts) => new Date(t).toLocaleDateString('en-GB', { timeZone: 'UTC', ...opts });
  const short = (t) => fmt(t, { day: 'numeric', month: 'short' });
  const symbol = data.currency === 'INR' ? '₹' : data.currency + ' ';
  const money = (n) => symbol + n.toLocaleString(data.currency === 'INR' ? 'en-IN' : 'en-US', { maximumFractionDigits: 2 });
  const compact = (n) => n >= 100000 && data.currency === 'INR' ? +(n / 100000).toFixed(1) + 'L' : n >= 1000 ? +(n / 1000).toFixed(1) + 'k' : String(+n.toFixed(1));
  const add = (out, d) => { if (d) { out.total += d[0]; out.count += d[1]; out.sent += d[2]; } return out; };
  const zero = () => ({ total: 0, count: 0, sent: 0 });
  const sum = (from, to) => {
    const out = zero();
    for (let t = from; t <= to; t += DAY) add(out, data.days[key(t)]);
    return out;
  };
  const hour = (t, h) => add(zero(), (data.hours[key(t)] || [])[h]);
  const clock = (h) => (h % 12 || 12) + (h < 12 ? ' am' : ' pm');
  const weekStart = today - new Date(today).getUTCDay() * DAY;
  const month = (n) => { const d = new Date(today); return Date.UTC(d.getUTCFullYear(), d.getUTCMonth() + n, 1); };
  const first = Object.keys(data.days).sort()[0];
  const firstDay = first ? Date.parse(first + 'T00:00:00Z') : today;
  let mode = 'daily', offset = 0, selected = null;
  const compareOn = () => { try { return localStorage.getItem('spt-compare') !== '0'; } catch (e) { return true; } };

  const el = (tag, cls, text) => {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined) node.textContent = text;
    return node;
  };
  const svg = (tag, attrs, parent) => {
    const node = document.createElementNS('http://www.w3.org/2000/svg', tag);
    for (const k in attrs) node.setAttribute(k, attrs[k]);
    if (parent) parent.appendChild(node);
    return node;
  };

  const compareCard = (title, now, before, beforeLabel) => {
    const card = el('div', 'rounded-xl border border-white/10 bg-white/[0.03] p-2.5');
    card.appendChild(el('p', 'text-[10px] text-slate-400', title));
    const line = el('p', 'mt-0.5 flex flex-wrap items-baseline gap-x-1.5');
    line.appendChild(el('span', 'text-sm font-semibold text-white', money(now.total)));
    if (compareOn() && before.total > 0) {
      const change = Math.round((now.total - before.total) / before.total * 100);
      line.appendChild(el('span', 'text-[10px] font-semibold ' + (change >= 0 ? 'text-emerald-400' : 'text-red-400'), (change >= 0 ? '▲ ' : '▼ ') + Math.abs(change) + '%'));
    }
    card.appendChild(line);
    card.appendChild(el('p', 'mt-0.5 text-[10px] text-slate-500', compareOn() ? beforeLabel + ': ' + money(before.total) : now.count + (now.count === 1 ? ' transaction' : ' transactions')));
    return card;
  };

  // Each point: its own figures, the matching point of the period before, and whether it has happened yet.
  const series = () => {
    const list = [];
    if (mode === 'hourly') {
      for (let h = 0; h < 24; h++) list.push({ label: h % 6 === 0 ? clock(h) : '', title: 'Today, ' + clock(h) + ' – ' + clock((h + 1) % 24), ...hour(today, h), before: hour(today - DAY, h), future: h > data.hour });
    } else if (mode === 'daily') {
      for (let i = 0; i < 7; i++) {
        const t = weekStart + (offset * 7 + i) * DAY;
        list.push({ from: t, to: t, label: 'SMTWTFS'[i], sub: String(new Date(t).getUTCDate()), title: fmt(t, { weekday: 'long', day: 'numeric', month: 'short' }), ...sum(t, t), before: sum(t - 7 * DAY, t - 7 * DAY), future: t > today });
      }
    } else if (mode === 'weekly') {
      for (let i = 0; i < 7; i++) {
        const t = weekStart + (offset * 7 + i - 6) * 7 * DAY;
        list.push({ from: t, to: t + 6 * DAY, label: String(new Date(t).getUTCDate()), sub: fmt(t, { month: 'short' }), title: short(t) + ' – ' + short(t + 6 * DAY), ...sum(t, t + 6 * DAY), before: sum(t - 49 * DAY, t - 43 * DAY), future: t > today });
      }
    } else {
      for (let i = 0; i < 6; i++) {
        const n = offset * 6 + i - 5, from = month(n), to = month(n + 1) - DAY;
        list.push({ from, to, label: fmt(from, { month: 'short' }), sub: fmt(from, { year: '2-digit' }), title: fmt(from, { month: 'long', year: 'numeric' }), ...sum(from, to), before: sum(month(n - 6), month(n - 5) - DAY), future: from > today });
      }
    }
    return list;
  };

  const scale = (max) => {
    if (max <= 0) return { step: 250, top: 1000 };
    const raw = max / 5, pow = 10 ** Math.floor(Math.log10(raw));
    const step = [1, 2, 2.5, 5, 10].map((m) => m * pow).find((s) => s >= raw);
    return { step, top: Math.ceil(max / step) * step };
  };

  const detail = (p) => {
    q('detail-title').textContent = p.title;
    const list = q('detail');
    list.replaceChildren();
    const rows = [['Collection', money(p.total)], ['Transactions', String(p.count)], ['Sent to Meta', String(p.sent)]];
    rows.push(compareOn() ? ['Before', money(p.before.total)] : ['Average', money(p.count ? Math.round(p.total / p.count) : 0)]);
    rows.forEach(([name, value]) => {
      const box = el('div');
      box.appendChild(el('dt', 'text-[10px] text-slate-500', name));
      box.appendChild(el('dd', 'text-sm font-semibold text-white', value));
      list.appendChild(box);
    });
  };

  const path = (pts) => pts.map((p, i) => {
    if (i === 0) return 'M' + p[0] + ' ' + p[1];
    const mid = (pts[i - 1][0] + p[0]) / 2;
    return 'C' + mid + ' ' + pts[i - 1][1] + ' ' + mid + ' ' + p[1] + ' ' + p[0] + ' ' + p[1];
  }).join('');

  const draw = () => {
    const list = series();
    const compare = compareOn();
    const max = Math.max(...list.map((p) => Math.max(p.future ? 0 : p.total, compare ? p.before.total : 0)));
    const { step, top } = scale(max);
    if (selected === null || !list[selected] || list[selected].future) {
      selected = 0;
      list.forEach((p, i) => { if (!p.future && p.count > 0) selected = i; });
    }

    const plot = q('plot');
    const W = Math.max(240, plot.clientWidth), H = 220;
    const L = 34, R = 12, T = 10, B = 38, w = W - L - R, h = H - T - B;
    const x = (i) => L + 6 + (w - 12) * i / (list.length - 1);
    const y = (v) => T + h - v / top * h;
    const chart = svg('svg', { width: W, height: H, role: 'img', 'aria-label': 'Sales graph', style: 'display:block;cursor:crosshair' });
    const defs = svg('defs', {}, chart);
    const grad = svg('linearGradient', { id: 'spt-fill', x1: 0, y1: 0, x2: 0, y2: 1 }, defs);
    svg('stop', { offset: 0, 'stop-color': '#34d399', 'stop-opacity': .38 }, grad);
    svg('stop', { offset: 1, 'stop-color': '#34d399', 'stop-opacity': 0 }, grad);

    for (let v = 0; v <= top + step / 2; v += step) {
      svg('line', { x1: L, x2: W - R, y1: y(v), y2: y(v), stroke: '#ffffff', 'stroke-opacity': .07 }, chart);
      svg('text', { x: L - 6, y: y(v) + 3, 'text-anchor': 'end', 'font-size': 10, fill: '#64748b' }, chart).textContent = compact(v);
    }
    list.forEach((p, i) => {
      if (!p.label) return;
      svg('line', { x1: x(i), x2: x(i), y1: T, y2: T + h, stroke: '#ffffff', 'stroke-opacity': .04 }, chart);
      svg('text', { x: x(i), y: T + h + 17, 'text-anchor': 'middle', 'font-size': 10, 'font-weight': 600, fill: i === selected ? '#6ee7b7' : '#94a3b8' }, chart).textContent = p.label;
      if (p.sub) svg('text', { x: x(i), y: T + h + 30, 'text-anchor': 'middle', 'font-size': 9, fill: '#64748b' }, chart).textContent = p.sub;
    });

    if (compare) {
      svg('path', { d: path(list.map((p, i) => [x(i), y(p.before.total)])), fill: 'none', stroke: '#64748b', 'stroke-width': 1.5, 'stroke-dasharray': '4 4', 'stroke-linecap': 'round' }, chart);
    }
    const now = list.map((p, i) => [x(i), y(p.total)]).filter((_, i) => !list[i].future);
    if (now.length > 1) {
      svg('path', { d: path(now) + 'L' + now[now.length - 1][0] + ' ' + (T + h) + 'L' + now[0][0] + ' ' + (T + h) + 'Z', fill: 'url(#spt-fill)' }, chart);
      svg('path', { d: path(now), fill: 'none', stroke: '#34d399', 'stroke-width': 2.2, 'stroke-linecap': 'round', 'stroke-linejoin': 'round' }, chart);
    }
    if (mode !== 'hourly' || now.length === 1) now.forEach((pt) => svg('circle', { cx: pt[0], cy: pt[1], r: 2.6, fill: '#34d399' }, chart));

    const sel = list[selected];
    svg('line', { x1: x(selected), x2: x(selected), y1: T, y2: T + h, stroke: '#34d399', 'stroke-opacity': .45 }, chart);
    if (compare) svg('circle', { cx: x(selected), cy: y(sel.before.total), r: 3.5, fill: '#19191b', stroke: '#94a3b8', 'stroke-width': 1.5 }, chart);
    if (!sel.future) svg('circle', { cx: x(selected), cy: y(sel.total), r: 5, fill: '#34d399', stroke: '#19191b', 'stroke-width': 2 }, chart);
    plot.replaceChildren(chart);

    detail(sel);
    const names = { hourly: ['Today', 'Yesterday'], daily: ['This week', 'Week before'], weekly: ['These weeks', '7 weeks before'], monthly: ['These months', '6 months before'] }[mode];
    q('legend-now').textContent = offset === 0 ? names[0] : 'Selected';
    q('legend-before').style.display = compare ? '' : 'none';
    q('legend-before').lastElementChild.textContent = names[1];
    q('range').textContent = mode === 'hourly' ? short(today) : short(list[0].from) + ' – ' + short(list[list.length - 1].to);
    const best = Math.max(...list.map((p) => p.future ? 0 : p.total));
    q('highest').textContent = { hourly: 'Highest hour: ', daily: 'Highest day: ', weekly: 'Highest week: ', monthly: 'Highest month: ' }[mode] + money(best);
    root.querySelector('[data-move="1"]').disabled = mode === 'hourly' || offset >= 0;
    root.querySelector('[data-move="-1"]').disabled = mode === 'hourly' || list[0].from <= firstDay;
    root.querySelectorAll('[data-mode]').forEach((b) => {
      b.classList.toggle('bg-[#15803d]', b.dataset.mode === mode);
      b.classList.toggle('text-white', b.dataset.mode === mode);
      b.classList.toggle('text-slate-400', b.dataset.mode !== mode);
    });
  };

  const pick = (event) => {
    const chart = q('plot').firstElementChild, box = chart.getBoundingClientRect();
    const list = series(), ratio = (event.clientX - box.left - 40) / (box.width - 58);
    const i = Math.max(0, Math.min(list.length - 1, Math.round(ratio * (list.length - 1))));
    if (i !== selected && !list[i].future) { selected = i; draw(); }
  };
  q('plot').addEventListener('pointerdown', pick);
  q('plot').addEventListener('pointermove', (e) => { if (e.pointerType === 'mouse' || e.buttons) pick(e); });

  const cards = () => q('compare').replaceChildren(
    compareCard('Today', sum(today, today), sum(today - DAY, today - DAY), 'Yesterday'),
    compareCard('This week', sum(weekStart, today), sum(weekStart - 7 * DAY, today - 7 * DAY), 'Last week, same days')
  );
  root.querySelectorAll('[data-mode]').forEach((b) => b.addEventListener('click', () => { mode = b.dataset.mode; offset = 0; selected = null; draw(); }));
  root.querySelectorAll('[data-move]').forEach((b) => b.addEventListener('click', () => { offset = Math.min(0, offset + (mode === 'weekly' ? 7 : 1) * Number(b.dataset.move)); selected = null; draw(); }));
  cards();
  draw();
  let width = q('plot').clientWidth;
  new ResizeObserver(() => { if (q('plot').clientWidth !== width) { width = q('plot').clientWidth; draw(); } }).observe(q('plot'));
  window.addEventListener('pageshow', () => { cards(); draw(); });
})();
</script>
