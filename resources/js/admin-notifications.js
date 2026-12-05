// Lonceng notifikasi web admin: badge, daftar, dan pop-up browser untuk
// notifikasi baru (guru berhalangan, kelas belum dimulai, pengganti belum ditunjuk).
// Diperbarui tiap 20 detik selama tab terbuka.

const INTERVAL_MS = 20_000;
const SEEN_KEY = 'admin-notifications-last-id';

export function mountNotifications() {
    const root = document.querySelector('[data-notifications]');
    const toggle = root.querySelector('[data-notifications-toggle]');
    const panel = root.querySelector('[data-notifications-panel]');
    const badge = root.querySelector('[data-notifications-badge]');
    const list = root.querySelector('[data-notifications-list]');
    const permission = root.querySelector('[data-notifications-permission]');
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content
        ?? document.querySelector('input[name="_token"]')?.value;
    const baseTitle = document.title;

    // ID notifikasi terbaru yang sudah pernah dilihat, dibagi antar tab.
    let lastSeen = Number(localStorage.getItem(SEEN_KEY) ?? 0);
    let firstLoad = true;

    const render = ({ unread_count: unread, items }) => {
        badge.textContent = unread > 99 ? '99+' : String(unread);
        badge.classList.toggle('hidden', unread === 0);
        document.title = unread > 0 ? `(${unread}) ${baseTitle}` : baseTitle;

        list.replaceChildren(...(items.length ? items.map(item) : [empty()]));
    };

    const item = (n) => {
        const li = document.createElement('li');
        const a = document.createElement('a');
        a.href = n.open_url;
        a.className = `block px-4 py-3 hover:bg-latar ${n.read ? '' : 'bg-dongker-100/40'}`;
        const title = document.createElement('p');
        title.className = `text-sm ${n.read ? 'font-semibold' : 'font-bold text-dongker'}`;
        title.textContent = n.title;
        const body = document.createElement('p');
        body.className = 'mt-0.5 text-[13px] text-teks';
        body.textContent = n.body;
        const time = document.createElement('p');
        time.className = 'mt-1 text-[12px] text-redup';
        time.textContent = n.time;
        a.append(title, body, time);
        li.append(a);
        return li;
    };

    const empty = () => {
        const li = document.createElement('li');
        li.className = 'px-4 py-6 text-center text-sm text-redup';
        li.textContent = 'Belum ada notifikasi.';
        return li;
    };

    const announce = (items) => {
        const fresh = items.filter((n) => n.id > lastSeen && !n.read);
        const newest = Math.max(lastSeen, ...items.map((n) => n.id));
        // Muat pertama tidak memunculkan pop-up untuk notifikasi lama.
        if (!firstLoad && fresh.length) {
            beep();
            if ('Notification' in window && Notification.permission === 'granted') {
                for (const n of fresh.slice(0, 3)) {
                    const popup = new Notification(n.title, { body: n.body, tag: `admin-${n.id}` });
                    popup.onclick = () => { window.focus(); window.location.href = n.open_url; };
                }
            }
        }
        lastSeen = newest;
        localStorage.setItem(SEEN_KEY, String(newest));
        firstLoad = false;
    };

    const refresh = async () => {
        try {
            const response = await fetch(root.dataset.feedUrl, { headers: { Accept: 'application/json' } });
            if (!response.ok) return;
            const data = await response.json();
            render(data);
            announce(data.items);
        } catch {
            // Jaringan putus: coba lagi di putaran berikutnya.
        }
    };

    toggle.addEventListener('click', () => {
        const open = panel.classList.toggle('hidden') === false;
        toggle.setAttribute('aria-expanded', String(open));
        permission.classList.toggle('hidden', !('Notification' in window) || Notification.permission !== 'default');
    });
    document.addEventListener('click', (event) => {
        if (!root.contains(event.target)) {
            panel.classList.add('hidden');
            toggle.setAttribute('aria-expanded', 'false');
        }
    });
    permission.querySelector('button').addEventListener('click', async () => {
        await Notification.requestPermission();
        permission.classList.add('hidden');
    });
    root.querySelector('[data-notifications-read-all]').addEventListener('click', async () => {
        await fetch(root.dataset.readAllUrl, {
            method: 'POST',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf ?? '' },
        });
        refresh();
    });

    refresh();
    setInterval(refresh, INTERVAL_MS);
    document.addEventListener('visibilitychange', () => document.visibilityState === 'visible' && refresh());
}

// Bunyi singkat tanpa berkas audio. Browser bisa menahannya sebelum ada klik di halaman.
function beep() {
    try {
        const ctx = new AudioContext();
        const osc = ctx.createOscillator();
        const gain = ctx.createGain();
        osc.frequency.value = 880;
        gain.gain.setValueAtTime(0.15, ctx.currentTime);
        gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + 0.4);
        osc.connect(gain).connect(ctx.destination);
        osc.start();
        osc.stop(ctx.currentTime + 0.4);
    } catch {
        // Abaikan: bunyi hanya pelengkap.
    }
}
