// Scanner Quartett: Verhalten der Seite (Farbmodus-Schalter, Karten auf Touch-Geräten,
// Zeitstrahl-Scrollen und Tooltip, IP-Filter im Detail-Modal). Wird mit defer geladen.
// Den Farbmodus vor dem ersten Rendern setzt ein kleines Inline-Skript im <head> von page.php.

// Farbmodus-Schalter wie in den Docs: System → Hell → Dunkel → System
(() => {
    const button = document.querySelector('.theme-toggle');
    const root = document.documentElement;
    const next = { auto: 'light', light: 'dark', dark: 'auto' };
    const label = { auto: 'Switch to light mode', light: 'Switch to dark mode', dark: 'Switch to system preference' };
    const show = (mode) => {
        button.dataset.mode = mode;
        button.title = label[mode];
    };
    show(root.dataset.theme ?? 'auto');
    button.addEventListener('click', () => {
        const mode = next[button.dataset.mode];
        if (mode === 'auto') delete root.dataset.theme; else root.dataset.theme = mode;
        try {
            if (mode === 'auto') localStorage.removeItem('cthorny-theme'); else localStorage.setItem('cthorny-theme', mode);
        } catch (e) {}
        show(mode);
    });
})();

// Nur auf Touch-Geräten (ohne Hover): Tippen irgendwo auf eine Karte öffnet ihr
// Detail-Modal wie der "More"-Knopf. Nicht bei Knöpfen/Links und nicht bei markiertem Text.
const touchOnly = matchMedia('(hover: none)');
document.addEventListener('click', (ev) => {
    const card = ev.target.closest('.card');
    if (!touchOnly.matches || !card || ev.target.closest('button, a') || getSelection().toString() !== '') return;
    card.querySelector('.more')?.click();
});

// Zeitstrahl horizontal so scrollen, dass der gewählte Tag mittig steht; liegt er außerhalb, ans Ende (heute).
// Die Track ist position: relative, offsetLeft der Tage zählt also ab ihrem Anfang.
(() => {
    const track = document.querySelector('.track');
    if (!track || track.scrollWidth <= track.clientWidth) return;
    const sel = track.querySelector('.selected');
    track.scrollLeft = sel ? sel.offsetLeft - track.clientWidth / 2 : track.scrollWidth;
})();

// Tooltip im Zeitstrahl (wie in Grafana): Tag und genaue Werte beim Überfahren oder Fokussieren eines Tages
(() => {
    const track = document.querySelector('.track');
    const tip = document.querySelector('.chart-tip');
    const source = document.getElementById('timeline-data');
    if (!track || !tip || !source) return;
    const data = JSON.parse(source.textContent);
    // Direkt unter <body>: .timeline hat backdrop-filter und wäre sonst der Bezugsrahmen für position: fixed,
    // der Tooltip säße dann um den Abstand der Timeline zum Fensterrand verschoben
    document.body.appendChild(tip);
    // Ersetzt die title-Tooltips des Browsers, sonst erscheinen beide
    for (const el of track.querySelectorAll('.day[title]')) el.removeAttribute('title');

    const num = new Intl.NumberFormat('en-US');
    const weekday = new Intl.DateTimeFormat('en-US', { weekday: 'short', timeZone: 'UTC' });
    const esc = (s) => String(s).replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' })[c]);
    const row = (key, label, value, cls = '') =>
        `<tr class="${cls}"><td>${key}${esc(label)}</td><td>${num.format(value)}</td></tr>`;

    const render = (i) => {
        const d = data.days[i];
        const head = `<div class="tip-date">${esc(d.date)} <span>${weekday.format(new Date(d.date + 'T00:00:00Z'))}</span></div>`;
        if (!d.values) return head + '<p class="tip-empty">No data</p>';
        const [total, halfOpen, groups] = d.values;
        const groupRows = data.types.map((t, k) => row(
            `<span class="line-key ${esc(t.cls)}"></span>`, t.name, groups[k],
            (groups[k] === 0 ? 'zero' : '') + (t.name === data.filter ? ' active' : ''),
        )).join('');
        return head
            + '<table><tbody>'
            + row('', 'Connections', total, 'sum')
            + row('<span class="swatch conn-full"></span>', 'Full', total - halfOpen)
            + row('<span class="swatch conn-half"></span>', 'Half-open', halfOpen)
            + row('', 'Scanner groups', groups.reduce((a, b) => a + b, 0), 'sum')
            + groupRows
            + '</tbody></table>';
    };

    // neben dem Zeiger, am Fensterrand auf die andere Seite
    const place = (x, y) => {
        tip.hidden = false;
        const r = tip.getBoundingClientRect();
        let left = x + 14, top = y + 14;
        if (left + r.width > innerWidth - 8) left = x - 14 - r.width;
        if (top + r.height > innerHeight - 8) top = y - 14 - r.height;
        tip.style.left = Math.max(8, left) + 'px';
        tip.style.top = Math.max(8, top) + 'px';
    };
    let current = -1;
    const show = (day) => {
        const i = Number(day.dataset.i);
        if (i !== current) {
            tip.innerHTML = render(i);
            current = i;
        }
    };
    const hide = () => {
        tip.hidden = true;
        current = -1;
    };

    track.addEventListener('mousemove', (ev) => {
        const day = ev.target.closest('.day');
        if (!day) return hide();
        show(day);
        place(ev.clientX, ev.clientY);
    });
    track.addEventListener('mouseleave', hide);
    track.addEventListener('scroll', hide);
    track.addEventListener('focusin', (ev) => {
        const day = ev.target.closest('.day');
        if (!day) return;
        show(day);
        const r = day.getBoundingClientRect();
        place(r.right, r.top);
    });
    track.addEventListener('focusout', hide);
})();

// IP-Tabelle im Detail-Modal nach Text filtern
document.addEventListener('input', (ev) => {
    const input = ev.target.closest('.ip-filter input');
    const table = input && document.getElementById(input.dataset.table);
    if (!table) return;
    const q = input.value.trim().toLowerCase();
    let shown = 0;
    for (const row of table.tBodies[0].rows) {
        row.hidden = q !== '' && !row.textContent.toLowerCase().includes(q);
        shown += row.hidden ? 0 : 1;
    }
    input.nextElementSibling.textContent = q === '' ? '' : `${shown} / ${table.tBodies[0].rows.length}`;
});
