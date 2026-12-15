/* ==========================================================================
   Flowborn shared behaviour
   - [data-password-toggle="inputId"]  show the password only while held
   - form[data-validate]               inline validation, loading state,
                                       duplicate-submit protection
   ========================================================================== */
(function () {
  'use strict';

  /* ---------- Password: visible while the eye is pressed or held ---------- */
  function initPasswordToggles(root) {
    root.querySelectorAll('[data-password-toggle]').forEach(function (btn) {
      var input = document.getElementById(btn.getAttribute('data-password-toggle'));
      if (!input || btn.dataset.ready) return;
      btn.dataset.ready = '1';

      var shown = false;
      function show() {
        if (shown) return;
        shown = true;
        input.type = 'text';
        btn.setAttribute('aria-pressed', 'true');
      }
      function hide() {
        if (!shown) return;
        shown = false;
        input.type = 'password';
        btn.setAttribute('aria-pressed', 'false');
      }

      // Mouse, touch and pen
      btn.addEventListener('pointerdown', function (e) {
        if (e.button !== 0) return;
        e.preventDefault(); // keep the caret in the input, avoid text selection
        show();
        // Keep receiving pointerup even if the finger/cursor slides off the button
        try { btn.setPointerCapture(e.pointerId); } catch (err) { /* not capturable; pointerup on the button still hides */ }
      });
      ['pointerup', 'pointercancel', 'pointerleave', 'lostpointercapture'].forEach(function (type) {
        btn.addEventListener(type, hide);
      });
      btn.addEventListener('contextmenu', function (e) { e.preventDefault(); }); // long-press menu on touch

      // Keyboard: hold Space or Enter
      btn.addEventListener('keydown', function (e) {
        if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); show(); }
      });
      btn.addEventListener('keyup', function (e) {
        if (e.key === ' ' || e.key === 'Enter') { e.preventDefault(); hide(); }
      });
      btn.addEventListener('click', function (e) { e.preventDefault(); });
      btn.addEventListener('blur', hide);
      window.addEventListener('blur', hide);
      if (input.form) input.form.addEventListener('submit', hide);
    });
  }

  /* ---------- Validation ---------- */
  function labelText(el) {
    var label = el.id && document.querySelector('label[for="' + el.id + '"]');
    return label ? label.textContent.trim().toLowerCase() : 'this field';
  }

  function messageFor(el) {
    var v = el.validity, d = el.dataset;
    if (v.customError) return el.validationMessage;
    if (v.valueMissing) {
      if (d.msgRequired) return d.msgRequired;
      return el.type === 'checkbox' ? 'Please tick this box to continue.' : 'Please enter your ' + labelText(el) + '.';
    }
    if (v.typeMismatch) {
      if (d.msgType) return d.msgType;
      return el.type === 'email' ? 'Enter a valid email address, like name@example.com.' : 'Please check this value.';
    }
    if (v.tooShort) return 'Use at least ' + el.minLength + ' characters.';
    if (v.tooLong) return 'Use no more than ' + el.maxLength + ' characters.';
    if (v.patternMismatch) return d.msgPattern || 'Please check the format.';
    return el.validationMessage || 'Please check this value.';
  }

  function setError(el, message) {
    var box = document.getElementById(el.id + '-error');
    if (message) el.setAttribute('aria-invalid', 'true');
    else el.removeAttribute('aria-invalid');
    if (box) {
      var text = box.querySelector('span') || box;
      text.textContent = message;
      box.hidden = !message;
    }
  }

  function validateField(el) {
    if (el.dataset.match) {
      var other = document.getElementById(el.dataset.match);
      var mismatch = other && el.value !== '' && el.value !== other.value;
      el.setCustomValidity(mismatch ? (el.dataset.msgMatch || 'Passwords do not match.') : '');
    }
    var message = el.checkValidity() ? '' : messageFor(el);
    setError(el, message);
    return !message;
  }

  function resetSubmitState(form) {
    delete form.dataset.submitting;
    form.querySelectorAll('[type="submit"].is-loading').forEach(function (btn) {
      btn.classList.remove('is-loading');
      btn.disabled = false;
      btn.removeAttribute('aria-busy');
      var label = btn.querySelector('.btn__label');
      if (label && btn.dataset.label) label.textContent = btn.dataset.label;
    });
  }

  function initForms(root) {
    root.querySelectorAll('form[data-validate]').forEach(function (form) {
      form.noValidate = true; // we show our own messages; without JS the browser validates natively
      var attempted = false;
      var fields = Array.prototype.filter.call(
        form.querySelectorAll('input, select, textarea'),
        function (el) { return el.willValidate && el.id; }
      );

      fields.forEach(function (el) {
        var live = (el.type === 'checkbox' || el.tagName === 'SELECT') ? 'change' : 'input';
        el.addEventListener(live, function () {
          if (attempted || el.hasAttribute('aria-invalid')) validateField(el);
          // Re-check fields that must match this one (e.g. confirm password)
          fields.forEach(function (dep) {
            if (dep.dataset.match === el.id && dep.value !== '') validateField(dep);
          });
        });
        el.addEventListener('blur', function () {
          if (el.type !== 'checkbox' && el.value !== '') validateField(el);
        });
      });

      form.addEventListener('submit', function (e) {
        if (form.dataset.submitting) { e.preventDefault(); return; } // duplicate submit
        if (e.defaultPrevented) return; // cancelled by a confirmation prompt
        attempted = true;

        var skip = e.submitter && e.submitter.formNoValidate;
        var firstInvalid = null;
        if (!skip) fields.forEach(function (el) {
          // Fields inside hidden sections are not checked
          if (el.closest('[hidden]')) return;
          if (!validateField(el) && !firstInvalid) firstInvalid = el;
        });
        if (firstInvalid) {
          e.preventDefault();
          firstInvalid.focus();
          return;
        }

        form.dataset.submitting = '1';
        var btn = e.submitter || form.querySelector('[type="submit"]');
        if (btn) {
          var label = btn.querySelector('.btn__label');
          if (label) {
            btn.dataset.label = label.textContent;
            if (btn.dataset.loadingText) label.textContent = btn.dataset.loadingText;
          }
          btn.classList.add('is-loading');
          btn.setAttribute('aria-busy', 'true');
          // Disable after the browser has captured the submission
          setTimeout(function () { btn.disabled = true; }, 0);
        }
      });

      // Restore buttons when the page is shown again from the back/forward cache
      window.addEventListener('pageshow', function (e) { if (e.persisted) resetSubmitState(form); });

      // Move focus to the first field the server flagged
      var serverInvalid = form.querySelector('[aria-invalid="true"]');
      if (serverInvalid) serverInvalid.focus();
    });
  }

  /* ---------- Password strength meter: .strength[data-strength-for="inputId"] ---------- */
  function initStrength(root) {
    root.querySelectorAll('[data-strength-for]').forEach(function (meter) {
      var input = document.getElementById(meter.getAttribute('data-strength-for'));
      if (!input) return;
      var tests = {
        length: function (v) { return v.length >= 8; },
        upper: function (v) { return /[A-Z]/.test(v); },
        lower: function (v) { return /[a-z]/.test(v); },
        digit: function (v) { return /\d/.test(v); },
        symbol: function (v) { return /[^A-Za-z0-9]/.test(v); }
      };
      var labels = ['Too weak', 'Weak', 'Fair', 'Good', 'Strong'];
      function update() {
        var v = input.value, passed = 0;
        Object.keys(tests).forEach(function (k) {
          var ok = tests[k](v);
          if (ok) passed++;
          var li = meter.querySelector('[data-rule="' + k + '"]');
          if (li) li.classList.toggle('is-met', ok);
        });
        if (v.length >= 12 && passed === 5) passed = 6;
        var level = v === '' ? 0 : Math.max(1, Math.min(5, passed - 1));
        meter.dataset.level = String(level);
        meter.querySelector('strong').textContent = v === '' ? '—' : labels[Math.min(4, level - 1)];
        // Block submit until every rule is met
        input.setCustomValidity(v !== '' && passed < 5 ? 'Your password does not meet every rule below yet.' : '');
      }
      input.addEventListener('input', update);
      update();
    });
  }

  function init() {
    initPasswordToggles(document);
    initStrength(document);
    initForms(document);
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();

  window.Flowborn = { initPasswordToggles: initPasswordToggles, initForms: initForms };
})();
