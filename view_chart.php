<?php
/** Sales graph: daily (Sunday to Saturday) or weekly bars, with today / week comparison. */
declare(strict_types=1);

defined('APP') || exit;

$chartData = ['today' => date('Y-m-d'), 'currency' => $current['currency'], 'days' => (object) chart_days($pid, $current['currency'])];
?>
<section class="<?= UI_CARD ?>" id="sales-graph">
  <div class="flex items-center justify-between gap-2">
    <h2 class="text-sm font-semibold sm:text-base">Sales graph</h2>
    <div class="flex rounded-lg bg-white/[0.06] p-0.5 text-xs font-medium" role="group" aria-label="Graph type">
      <button type="button" data-mode="daily" class="rounded-md px-3 py-1.5">Daily</button>
      <button type="button" data-mode="weekly" class="rounded-md px-3 py-1.5">Weekly</button>
    </div>
  </div>

  <div class="mt-3 grid grid-cols-2 gap-2" data-compare></div>

  <div class="mt-4 flex items-center justify-between">
    <button type="button" data-move="-1" class="flex h-9 w-9 items-center justify-center rounded-lg bg-white/[0.06] text-lg disabled:opacity-30" aria-label="Older">‹</button>
    <p class="text-xs font-medium text-slate-300" data-range></p>
    <button type="button" data-move="1" class="flex h-9 w-9 items-center justify-center rounded-lg bg-white/[0.06] text-lg disabled:opacity-30" aria-label="Newer">›</button>
  </div>

  <div class="mt-4 flex gap-2">
    <div class="relative h-44 w-9 shrink-0 text-[10px] text-slate-500" data-axis aria-hidden="true"></div>
    <div class="min-w-0 flex-1">
      <div class="relative h-44">
        <div class="absolute inset-0" data-grid aria-hidden="true"></div>
        <div class="absolute inset-0 flex" data-bars></div>
      </div>
      <div class="mt-1.5 flex text-center text-[10px] text-slate-400" data-labels></div>
    </div>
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
  const sum = (from, to) => {
    const out = { total: 0, count: 0, sent: 0 };
    for (let t = from; t <= to; t += DAY) {
      const d = data.days[key(t)];
      if (d) { out.total += d[0]; out.count += d[1]; out.sent += d[2]; }
    }
    return out;
  };
  const weekStart = today - new Date(today).getUTCDay() * DAY;
  const first = Object.keys(data.days).sort()[0];
  const firstDay = first ? Date.parse(first + 'T00:00:00Z') : today;
  let mode = 'daily', offset = 0, selected = null;

  const el = (tag, cls, text) => {
    const node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined) node.textContent = text;
    return node;
  };

  const compareCard = (title, now, before, beforeLabel) => {
    const card = el('div', 'rounded-xl border border-white/10 bg-white/[0.03] p-2.5');
    card.appendChild(el('p', 'text-[10px] text-slate-400', title));
    const line = el('p', 'mt-0.5 flex flex-wrap items-baseline gap-x-1.5');
    line.appendChild(el('span', 'text-sm font-semibold text-white', money(now.total)));
    if (before.total > 0) {
      const change = Math.round((now.total - before.total) / before.total * 100);
      line.appendChild(el('span', 'text-[10px] font-semibold ' + (change >= 0 ? 'text-emerald-400' : 'text-red-400'), (change >= 0 ? '▲ ' : '▼ ') + Math.abs(change) + '%'));
    }
    card.appendChild(line);
    card.appendChild(el('p', 'mt-0.5 text-[10px] text-slate-500', beforeLabel + ': ' + money(before.total)));
    return card;
  };

  const buckets = () => {
    const list = [];
    for (let i = 0; i < 7; i++) {
      if (mode === 'daily') {
        const t = weekStart + (offset * 7 + i) * DAY;
        list.push({ from: t, to: t, label: 'SMTWTFS'[i], sub: String(new Date(t).getUTCDate()), title: fmt(t, { weekday: 'long', day: 'numeric', month: 'short' }) });
      } else {
        const from = weekStart + (offset * 7 + i - 6) * 7 * DAY;
        list.push({ from, to: from + 6 * DAY, label: String(new Date(from).getUTCDate()), sub: fmt(from, { month: 'short' }), title: short(from) + ' – ' + short(from + 6 * DAY) });
      }
    }
    return list.map((b) => ({ ...b, ...sum(b.from, b.to), future: b.from > today }));
  };

  const scale = (max) => {
    if (max <= 0) return { step: 250, top: 1000 };
    const raw = max / 5, pow = 10 ** Math.floor(Math.log10(raw));
    const step = [1, 2, 2.5, 5, 10].map((m) => m * pow).find((s) => s >= raw);
    return { step, top: Math.ceil(max / step) * step };
  };

  const detail = (b) => {
    q('detail-title').textContent = b.title;
    const list = q('detail');
    list.replaceChildren();
    [['Collection', money(b.total)], ['Transactions', String(b.count)], ['Sent to Meta', String(b.sent)], ['Average', money(b.count ? Math.round(b.total / b.count) : 0)]].forEach(([name, value]) => {
      const box = el('div');
      box.appendChild(el('dt', 'text-[10px] text-slate-500', name));
      box.appendChild(el('dd', 'text-sm font-semibold text-white', value));
      list.appendChild(box);
    });
  };

  const draw = () => {
    const list = buckets();
    const max = Math.max(...list.map((b) => b.total));
    const { step, top } = scale(max);
    const axis = q('axis'), grid = q('grid'), bars = q('bars'), labels = q('labels');
    [axis, grid, bars, labels].forEach((n) => n.replaceChildren());
    for (let v = 0; v <= top + step / 2; v += step) {
      const pct = v / top * 100;
      const tick = el('span', 'absolute right-0 translate-y-1/2', compact(v));
      tick.style.bottom = pct + '%';
      axis.appendChild(tick);
      const line = el('span', 'absolute inset-x-0 border-t border-white/[0.06]');
      line.style.bottom = pct + '%';
      grid.appendChild(line);
    }
    if (selected === null || selected > 6 || list[selected].future) {
      selected = -1;
      list.forEach((b, i) => { if (!b.future && (b.count > 0 || selected < 0)) selected = i; });
      if (selected < 0) selected = 0;
    }
    list.forEach((b, i) => {
      const on = i === selected;
      const button = el('button', 'flex h-full min-w-0 flex-1 items-end justify-center rounded-lg [-webkit-tap-highlight-color:transparent] ' + (on ? 'bg-white/[0.05]' : ''));
      button.type = 'button';
      button.disabled = b.future;
      button.setAttribute('aria-label', b.title + ': ' + money(b.total) + ', ' + b.count + ' transactions');
      const bar = el('span', 'block w-2.5 rounded-t-full transition-[height,background-color] duration-300 sm:w-3.5 ' + (on ? 'bg-emerald-400' : 'bg-[#15803d]'));
      bar.style.height = b.total > 0 ? Math.max(2, b.total / top * 100) + '%' : '0';
      button.appendChild(bar);
      button.addEventListener('click', () => { selected = i; draw(); });
      bars.appendChild(button);
      const label = el('span', 'min-w-0 flex-1 ' + (on ? 'text-emerald-300' : ''));
      label.appendChild(el('span', 'block font-semibold', b.label));
      label.appendChild(el('span', 'block text-[9px] text-slate-500', b.sub));
      labels.appendChild(label);
    });
    detail(list[selected]);
    q('range').textContent = short(list[0].from) + ' – ' + short(list[6].to);
    q('highest').textContent = (mode === 'daily' ? 'Highest day: ' : 'Highest week: ') + money(max);
    root.querySelector('[data-move="1"]').disabled = offset >= 0;
    root.querySelector('[data-move="-1"]').disabled = list[0].from <= firstDay;
    root.querySelectorAll('[data-mode]').forEach((b) => {
      b.classList.toggle('bg-[#15803d]', b.dataset.mode === mode);
      b.classList.toggle('text-white', b.dataset.mode === mode);
      b.classList.toggle('text-slate-400', b.dataset.mode !== mode);
    });
  };

  q('compare').append(
    compareCard('Today', sum(today, today), sum(today - DAY, today - DAY), 'Yesterday'),
    compareCard('This week', sum(weekStart, today), sum(weekStart - 7 * DAY, today - 7 * DAY), 'Last week, same days')
  );
  root.querySelectorAll('[data-mode]').forEach((b) => b.addEventListener('click', () => { mode = b.dataset.mode; offset = 0; selected = null; draw(); }));
  root.querySelectorAll('[data-move]').forEach((b) => b.addEventListener('click', () => { offset += (mode === 'daily' ? 1 : 7) * Number(b.dataset.move); offset = Math.min(0, offset); selected = null; draw(); }));
  draw();
})();
</script>
