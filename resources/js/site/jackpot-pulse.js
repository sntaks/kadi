// The side menu's "Jackpots" link (components/site/side-menu) pulses until this browser has seen the newest open
// jackpot: the menu gives that jackpot's id, and opening the jackpot page remembers it. Per browser, guests included.
const KEY = 'kadi.jackpots.seen';

function seenId() {
    try {
        return Number(localStorage.getItem(KEY)) || 0;
    } catch {
        return 0;
    }
}

function remember(id) {
    try {
        localStorage.setItem(KEY, String(id));
    } catch {
        // Private mode or storage full: the link keeps pulsing, nothing breaks.
    }
}

function sync() {
    const row = document.querySelector('[data-jackpot-latest]');
    if (!row) return;

    const latest = Number(row.dataset.jackpotLatest) || 0;
    const link = row.querySelector('a[href]');
    const onJackpotPage = link && new URL(link.href, window.location.href).pathname === window.location.pathname;

    if (onJackpotPage && latest > seenId()) remember(latest);

    row.classList.toggle('nt-pulse', latest > seenId());
}

document.addEventListener('DOMContentLoaded', sync);
document.addEventListener('livewire:navigated', sync);
