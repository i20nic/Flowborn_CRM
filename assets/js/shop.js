/* Flowborn storefront: mobile menu, product gallery, quantity steppers, checkout totals */
(function () {
  'use strict';
  function $$(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }

  // Mobile menu
  var menuBtn = document.querySelector('[data-shop-menu]');
  var nav = document.getElementById('shop-nav');
  if (menuBtn && nav) {
    menuBtn.addEventListener('click', function () {
      var open = !nav.classList.contains('is-open');
      nav.classList.toggle('is-open', open);
      menuBtn.setAttribute('aria-expanded', String(open));
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && nav.classList.contains('is-open')) { nav.classList.remove('is-open'); menuBtn.setAttribute('aria-expanded', 'false'); menuBtn.focus(); }
    });
  }

  // Product gallery
  var main = document.querySelector('[data-gallery-main]');
  $$('[data-gallery-src]').forEach(function (thumb, i, all) {
    thumb.addEventListener('click', function () {
      if (!main) return;
      main.src = thumb.getAttribute('data-gallery-src');
      all.forEach(function (t) { t.classList.remove('is-active'); t.removeAttribute('aria-current'); });
      thumb.classList.add('is-active');
      thumb.setAttribute('aria-current', 'true');
    });
  });

  // Quantity steppers
  $$('[data-qty]').forEach(function (box) {
    var input = box.querySelector('input');
    $$('[data-qty-step]', box).forEach(function (btn) {
      btn.addEventListener('click', function () {
        var step = parseInt(btn.getAttribute('data-qty-step'), 10);
        var min = parseInt(input.min || '1', 10), max = parseInt(input.max || '99', 10);
        var v = Math.min(max, Math.max(min, (parseInt(input.value, 10) || min) + step));
        input.value = v;
      });
    });
  });

  // Catalogue filters: submit when "in stock only" changes
  $$('[data-autosubmit-check]').forEach(function (cb) { cb.addEventListener('change', function () { cb.form.submit(); }); });

  // Checkout: show the address field and update the total for delivery
  var radios = $$('input[name="fulfillment"]');
  var feeEl = document.querySelector('[data-delivery-fee]');
  var totalEl = document.querySelector('[data-total]');
  var peso = new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP' });
  function syncFulfilment() {
    var chosen = radios.filter(function (r) { return r.checked; })[0];
    var delivery = chosen && chosen.value === 'delivery';
    var box = document.getElementById('delivery-fields');
    if (box) {
      box.hidden = !delivery;
      var addr = box.querySelector('textarea');
      if (addr) addr.required = delivery;
    }
    if (feeEl && totalEl) {
      var fee = delivery ? parseInt(feeEl.getAttribute('data-delivery-fee'), 10) : 0;
      var sub = parseInt(totalEl.getAttribute('data-subtotal'), 10);
      feeEl.textContent = peso.format(fee / 100);
      totalEl.textContent = peso.format((sub + fee) / 100);
    }
  }
  if (radios.length) { radios.forEach(function (r) { r.addEventListener('change', syncFulfilment); }); syncFulfilment(); }
})();
