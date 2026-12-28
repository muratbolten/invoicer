// Fatura satırları: operatör satırındaki + ile o operatörün oyun satırlarını aç/kapat; "Tümünü aç/kapat".
(() => {
  const set = (btn, open) => {
    btn.textContent = open ? '−' : '+';
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    document.querySelectorAll('tr.' + btn.dataset.group).forEach(tr => { tr.hidden = !open; });
  };
  document.querySelectorAll('button.tgl').forEach(btn => btn.addEventListener('click', () => set(btn, btn.getAttribute('aria-expanded') !== 'true')));
  document.querySelectorAll('[data-toggle-all]').forEach(all => all.addEventListener('click', () => {
    const open = all.textContent.includes('aç');
    document.querySelectorAll('button.tgl').forEach(btn => set(btn, open));
    all.textContent = open ? 'Tümünü kapat' : 'Tümünü aç';
  }));
})();
