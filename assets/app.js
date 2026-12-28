// Ortak: açık/koyu tema düğmesi. Seçim tarayıcıda saklanır; değişince 'themechange' olayı (grafikler yeniden çizilir).
(function () {
  var root = document.documentElement;
  var btn = document.getElementById('theme-toggle');
  if (!btn) return;
  btn.addEventListener('click', function () {
    var dark = root.dataset.theme ? root.dataset.theme === 'dark' : matchMedia('(prefers-color-scheme: dark)').matches;
    root.dataset.theme = dark ? 'light' : 'dark';
    try { localStorage.setItem('theme', root.dataset.theme); } catch (e) {}
    document.dispatchEvent(new Event('themechange'));
  });
})();

// Yapışık tablo başlığında ikinci satır (ör. genel toplam) başlık satırının hemen altında dursun
(function () {
  function update() {
    document.querySelectorAll('table.tbl').forEach(function (t) {
      var row = t.tHead && t.tHead.rows[0];
      if (row) t.style.setProperty('--head-row-h', row.getBoundingClientRect().height + 'px');
    });
  }
  update();
  window.addEventListener('resize', update);
})();
