// UniFi Spec – all JavaScript ligger her (ingen inline-skript, slik at CSP kan være streng)
document.addEventListener('click', (e) => {
  const copy = e.target.closest('[data-copy]');
  if (copy) {
    const src = document.getElementById(copy.dataset.copy);
    if (!src) return;
    navigator.clipboard.writeText(src.value).then(() => {
      const o = copy.textContent;
      copy.textContent = 'Kopiert ✓';
      setTimeout(() => { copy.textContent = o; }, 1500);
    });
  }
  if (e.target.closest('[data-print]')) window.print();
});

document.addEventListener('submit', (e) => {
  const msg = e.target.dataset.confirm;
  if (msg && !window.confirm(msg)) e.preventDefault();
});

const typeSel = document.getElementById('newtype');
if (typeSel) {
  const sync = () => {
    document.getElementById('presetrow').hidden = typeSel.value !== 'choice';
    document.getElementById('unitrow').hidden = typeSel.value !== 'number';
  };
  typeSel.addEventListener('change', sync);
  sync();
}

document.getElementById('oppsummering')?.scrollIntoView({ behavior: 'smooth' });

// Lys/mørk-bryter (samme oppførsel som UniFi Billing)
const themeBtn = document.getElementById('theme');
if (themeBtn) {
  themeBtn.addEventListener('click', () => {
    const r = document.documentElement;
    const dark = r.dataset.theme ? r.dataset.theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
    r.dataset.theme = dark ? 'light' : 'dark';
    try { localStorage.setItem('us-theme', r.dataset.theme); } catch (e) {}
  });
}

// Målere (PoE-kontroll): bredde fra data-w – settes her fordi CSP ikke tillater inline style
document.querySelectorAll('.meter i[data-w]').forEach((el) => { el.style.width = Math.min(100, +el.dataset.w || 0) + '%'; });
