/* 静默人机验证：不弹窗、不加载第三方库，只采集被动信号并回填隐藏域 */
(function () {
  'use strict';

  var startedAt = Date.now();
  var acted = false;

  function markActed() { acted = true; }
  document.addEventListener('pointerdown', markActed, true);
  document.addEventListener('keydown', markActed, true);

  function field(form, name) {
    return form ? form.querySelector('input[name="' + name + '"]') : null;
  }

  window.SilentAuth = {
    check: function (form) {
      var hp = field(form, 'sa_hp');
      var dwell = field(form, 'sa_dwell');
      var act = field(form, 'sa_act');
      var token = field(form, 'sa_token');
      if (hp) hp.value = '';
      if (dwell) dwell.value = String(Date.now() - startedAt);
      if (act) act.value = acted ? '1' : '0';
      return !!(token && token.value && hp && dwell && act);
    }
  };
})();
