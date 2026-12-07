// IPC アサイン — 画面の動き(確認・自動送信・メニュー・契約の計算の表示)
(function () {
  'use strict';
  function $all(sel, root) { return Array.prototype.slice.call((root || document).querySelectorAll(sel)); }
  function num(v) { v = String(v || '').replace(/[０-９．]/g, function (c) { return String.fromCharCode(c.charCodeAt(0) - 0xFEE0); }).replace(/[,，円\s]/g, ''); var n = parseFloat(v); return isNaN(n) ? 0 : n; }
  function yen(n) { return Math.round(n).toLocaleString('ja-JP') + '円'; }

  document.addEventListener('DOMContentLoaded', function () {
    // 確認(フォームの送信・ボタン)
    document.addEventListener('submit', function (e) {
      var f = e.target;
      if (f.dataset && f.dataset.confirm && !f.dataset.ok && !window.confirm(f.dataset.confirm)) { e.preventDefault(); }
    }, true);
    $all('button[data-confirm]').forEach(function (b) {
      b.addEventListener('click', function (e) { if (!window.confirm(b.dataset.confirm)) { e.preventDefault(); } });
    });
    // 選択したら送信
    $all('[data-autosubmit]').forEach(function (el) {
      el.addEventListener('change', function () { if (el.form) { if (el.form.requestSubmit) { el.form.requestSubmit(); } else { el.form.submit(); } } });
    });
    // スマホのメニュー
    $all('[data-nav]').forEach(function (b) { b.addEventListener('click', function () { document.body.classList.toggle('nav-open'); }); });
    // すべて選択
    $all('[data-checkall]').forEach(function (c) {
      c.addEventListener('change', function () { $all('input[type=checkbox][name="party[]"]', c.closest('form')).forEach(function (x) { x.checked = c.checked; }); });
    });
    // 印刷
    $all('[data-print]').forEach(function (b) { b.addEventListener('click', function () { window.print(); }); });

    // 人材:区分で所属・原価の欄を切り替える
    var kind = document.querySelector('[data-kind]');
    if (kind) {
      var applyKind = function () {
        var emp = kind.value === 'employee';
        $all('[data-company]').forEach(function (x) { x.classList.toggle('is-hidden', emp); });
        $all('[data-cost]').forEach(function (x) { x.classList.toggle('is-hidden', !emp); });
      };
      kind.addEventListener('change', applyKind); applyKind();
    }

    // 契約:単価の種類で欄を切り替え、超過・控除単価と粗利を表示する
    var form = document.querySelector('.assign-form');
    if (form) {
      var unit = parseInt(form.dataset.rateRound, 10) || 10;
      var ctype = form.querySelector('[data-ctype]');
      var applyType = function () { $all('[data-dispatch]', form).forEach(function (x) { x.classList.toggle('is-hidden', ctype.value !== 'dispatch'); }); };
      ctype.addEventListener('change', applyType); applyType();
      var sides = $all('[data-side]', form);
      var refresh = function () {
        var vals = {};
        sides.forEach(function (card) {
          var type = card.querySelector('[data-type]').value;
          var rate = num(card.querySelector('[data-rate]').value);
          var min = num(card.querySelector('[data-min]').value), max = num(card.querySelector('[data-max]').value);
          var calc = card.querySelector('[data-calc]').value;
          card.querySelector('[data-range]').classList.toggle('is-hidden', type !== 'monthly');
          card.querySelector('[data-manual]').classList.toggle('is-hidden', calc !== 'manual');
          var note = card.querySelector('[data-note]');
          var f = function (h) { return h > 0 ? Math.floor(rate / h / unit) * unit : 0; };
          var txt = '';
          if (type === 'monthly' && rate && (min > 0 || max > 0) && calc !== 'manual') {
            var over = calc === 'middle' ? f((min + max) / 2) : f(max);
            var under = calc === 'middle' ? f((min + max) / 2) : f(min);
            txt = '超過単価 ' + over.toLocaleString('ja-JP') + '円/h(' + max + 'h を超えた分) · 控除単価 ' + under.toLocaleString('ja-JP') + '円/h(' + min + 'h に満たない分)';
          }
          note.textContent = txt;
          vals[card.dataset.side] = { type: type, rate: rate };
        });
        var m = form.querySelector('[data-margin]');
        if (vals.s && vals.b && vals.s.type === vals.b.type && vals.s.type !== 'hourly' && vals.s.rate) {
          var g = vals.s.rate - vals.b.rate;
          m.textContent = yen(g) + '(' + (g * 100 / vals.s.rate).toFixed(1) + '%)';
        } else if (vals.s && vals.b && vals.s.type === 'hourly' && vals.b.type === 'hourly' && vals.s.rate) {
          m.textContent = '時間あたり ' + yen(vals.s.rate - vals.b.rate);
        } else { m.textContent = '―'; }
      };
      form.addEventListener('input', refresh); form.addEventListener('change', refresh); refresh();
    }
  });
})();
