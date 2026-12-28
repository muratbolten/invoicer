// data-confirm="Soru?" olan düğmeler: onay alınmadan form gönderilmez
document.addEventListener('click', function (e) {
  var b = e.target.closest('[data-confirm]');
  if (b && !confirm(b.getAttribute('data-confirm'))) e.preventDefault();
});
