/* 控制台登录 / 注册 / 找回密码交互（P3 F-01：服务端邮箱验证码，无前端伪验证码） */
(function () {
  'use strict';

  function zh() {
    return typeof window.language_ischinese === 'function' ? window.language_ischinese() : true;
  }

  function csrfFrom(form) {
    var input = form ? form.querySelector('input[name="csrf_token"]') : null;
    return input ? input.value : '';
  }

  function silentFields(form) {
    var out = {};
    ['sa_token', 'sa_hp', 'sa_dwell', 'sa_act'].forEach(function (name) {
      var input = form ? form.querySelector('input[name="' + name + '"]') : null;
      out[name] = input ? input.value : '';
    });
    return out;
  }

  function silentReady(form) {
    if (!window.SilentAuth || !window.SilentAuth.check(form)) {
      UI.toast('验证暂不可用，请刷新页面后重试。', 'error');
      return false;
    }
    return true;
  }

  function validateEmail(email) {
    return /^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/.test(String(email || '').trim());
  }

  function switchForm(target) {
    ['login', 'register', 'reset'].forEach(function (name) {
      var form = document.getElementById(name + '-form');
      if (form) form.hidden = name !== target;
    });
    var heading = document.getElementById('headery');
    if (heading) {
      heading.textContent = target === 'register' ? '注册' : (target === 'reset' ? '找回密码' : '登录');
    }
    document.querySelectorAll('.ui-tab[data-target]').forEach(function (btn) {
      var active = btn.getAttribute('data-target') === target;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
    });
  }

  function cooldown(button, seconds, label) {
    if (!button) return;
    var original = label || button.textContent;
    var left = seconds;
    button.disabled = true;
    button.textContent = left + 's 后重发';
    var timer = setInterval(function () {
      left -= 1;
      if (left <= 0) {
        clearInterval(timer);
        button.disabled = false;
        button.textContent = original;
      } else {
        button.textContent = left + 's 后重发';
      }
    }, 1000);
  }

  function requestEmailCode(purpose, email, form, button, onSuccess) {
    if (!email) {
      UI.toast('请输入邮箱地址', 'error');
      return;
    }
    if (!validateEmail(email)) {
      UI.toast('请输入有效的邮箱地址', 'error');
      return;
    }
    var payload = { purpose: purpose, email: email, csrf_token: csrfFrom(form) };
    fetch('/console/emailcode.php', {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(payload)
    }).then(function (response) {
      return response.json().catch(function () { return {}; });
    }).then(function (data) {
      if (data.success) {
        UI.toast(data.message || '验证码已发送', 'success');
        cooldown(button, 60);
        if (data.debug_code && typeof onSuccess === 'function') onSuccess(data.debug_code);
      } else {
        UI.toast(data.message || '发送失败，请稍后再试', 'error');
      }
    }).catch(function () {
      UI.toast('网络错误，请稍后再试', 'error');
    });
  }

  function subimt_request(url, data) {
    var form = document.createElement('form');
    form.setAttribute('method', 'POST');
    form.setAttribute('action', url);
    form.setAttribute('style', 'display:none;');
    Object.keys(data).forEach(function (key) {
      var input = document.createElement('input');
      input.setAttribute('type', 'hidden');
      input.setAttribute('name', key);
      input.setAttribute('value', data[key] == null ? '' : data[key]);
      form.appendChild(input);
    });
    document.body.appendChild(form);
    form.submit();
  }

  function regist_check_password_safe(password) {
    let score = 0;
    if (password.length >= 6 && password.length < 8) score += 1;
    else if (password.length >= 8 && password.length <= 12) score += 2;
    else score += 3;
    if (/[a-z]/.test(password)) score += 1;
    if (/[A-Z]/.test(password)) score += 1;
    if (/[0-9]/.test(password)) score += 1;
    if (/[\W_]/.test(password)) score += 1;
    if (/(.)\1{1,}/.test(password)) score -= 2;
    const sequentialChars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    for (let i = 0; i < sequentialChars.length - 2; i++) {
      if (password.includes(sequentialChars.slice(i, i + 3))) score -= 2;
    }
    if (score <= 3) return { level: 1, message: zh() ? '密码太弱，建议增加复杂度。' : 'The password is too weak.' };
    if (score <= 5) return { level: 2, message: zh() ? '密码强度中等，建议增加复杂度。' : 'Medium password strength.' };
    if (score <= 7) return { level: 3, message: zh() ? '密码强度：较高' : 'Strong password.' };
    return { level: 4, message: zh() ? '密码强度：高' : 'Very strong password.' };
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('.ui-tab[data-target]').forEach(function (button) {
      button.addEventListener('click', function () { switchForm(this.getAttribute('data-target')); });
    });
  });

  window.createmailCode = function () {
    var form = document.getElementById('register-form');
    var mail = document.getElementById('mail').value;
    var button = document.getElementById('getmail');
    requestEmailCode('register', mail, form, button, function (code) {
      var codeInput = document.getElementById('mail_code');
      if (codeInput) codeInput.value = code;
    });
  };

  window.createresetCode = function () {
    var form = document.getElementById('reset-form');
    var mail = document.getElementById('reset_mail').value;
    var button = document.getElementById('reset_code_btn');
    requestEmailCode('reset', mail, form, button, function (code) {
      var codeInput = document.getElementById('reset_code');
      if (codeInput) codeInput.value = code;
    });
  };

  window.regzc = function () {
    var form = document.getElementById('register-form');
    var post_user = document.getElementById('zcuser').value.trim();
    var post_pass = document.getElementById('zcpass').value;
    var mail = document.getElementById('mail').value.trim();
    var mailCode = document.getElementById('mail_code').value.trim();
    if (post_user === '' || post_pass === '') {
      UI.toast(zh() ? '用户名或密码为空' : 'username or password is empty', 'error');
      return false;
    }
    if (!/^[A-Za-z0-9_\-]{4,32}$/.test(post_user)) {
      UI.toast('用户名需为 4-32 位字母、数字、下划线或连字符', 'error');
      return false;
    }
    if (post_pass.length < 6 || post_pass.length > 72) {
      UI.toast('密码长度需为 6-72 位', 'error');
      return false;
    }
    var safe = regist_check_password_safe(post_pass);
    if (safe.level < 2) {
      UI.toast(safe.message, 'warning');
      return false;
    }
    if (!validateEmail(mail)) {
      UI.toast('请输入有效的邮箱地址', 'error');
      return false;
    }
    if (!/^\d{6}$/.test(mailCode)) {
      UI.toast('请输入 6 位邮箱验证码', 'error');
      return false;
    }
    if (!silentReady(form)) return false;
    var payload = {
      account: post_user,
      password: post_pass,
      mail: mail,
      mail_code: mailCode,
      token: window.CSD_API_TOKEN,
      csrf_token: csrfFrom(form)
    };
    var silent = silentFields(form);
    Object.keys(silent).forEach(function (key) { payload[key] = silent[key]; });
    subimt_request('/callreg.php', payload);
    return true;
  };

  window.resetzc = function () {
    var form = document.getElementById('reset-form');
    var mail = document.getElementById('reset_mail').value.trim();
    var code = document.getElementById('reset_code').value.trim();
    var pass = document.getElementById('reset_pass').value;
    if (!validateEmail(mail)) {
      UI.toast('请输入有效的注册邮箱', 'error');
      return false;
    }
    if (!/^\d{6}$/.test(code)) {
      UI.toast('请输入 6 位邮箱验证码', 'error');
      return false;
    }
    if (pass.length < 6 || pass.length > 72) {
      UI.toast('新密码长度需为 6-72 位', 'error');
      return false;
    }
    if (!silentReady(form)) return false;
    form.submit();
    return true;
  };

  window.logzc = function () {
    var post_userl = document.getElementById('louser').value;
    var post_passl = document.getElementById('lopass').value;
    if (post_userl === '' || post_passl === '') {
      UI.toast(zh() ? '用户名或密码为空' : 'the username or password is empty', 'error');
      return false;
    }
    var form = document.getElementById('login-form');
    if (!silentReady(form)) return false;
    var payload = {
      account2: post_userl,
      password2: post_passl,
      token: window.CSD_API_TOKEN
    };
    var silent = silentFields(form);
    Object.keys(silent).forEach(function (key) { payload[key] = silent[key]; });
    subimt_request('/calllog.php', payload);
    return true;
  };
})();
