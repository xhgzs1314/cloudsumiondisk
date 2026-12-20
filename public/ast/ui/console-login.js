/* 控制台登录/注册交互（P2 A-01：从旧页面内联脚本抽出并移除混淆，token 由服务端渲染注入 CSD_API_TOKEN） */
const mailcode = Math.random().toString(36).substr(2, 6).toUpperCase();
const display_code = document.getElementById('captcha-display');

document.addEventListener('DOMContentLoaded', function () {
  const loginForm = document.getElementById('login-form');
  const registerForm = document.getElementById('register-form');
  const toggleButtons = document.querySelectorAll('.ui-tab[data-target]');

  function switchForm(target) {
    const login = target === 'login';
    loginForm.hidden = !login;
    registerForm.hidden = login;
    const heading = document.getElementById('headery');
    if (heading) heading.textContent = login ? '登录' : '注册';
    toggleButtons.forEach(function (btn) {
      const active = btn.getAttribute('data-target') === target;
      btn.classList.toggle('active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
    });
  }

  toggleButtons.forEach(function (button) {
    button.addEventListener('click', function () { switchForm(this.getAttribute('data-target')); });
  });
});

function createCode() {
  const code = Math.random().toString(36).substr(2, 6).toUpperCase();
  if (display_code) display_code.textContent = code;
}

document.addEventListener('DOMContentLoaded', function () {
  createCode();
});

function createmailCode() {
  function validaemail(email) {
    const regex = /^[a-zA-Z0-9._%+-]+@[a-zA-Z0-9.-]+\.[a-zA-Z]{2,}$/;
    return regex.test(email);
  }
  var mail = document.getElementById('mail').value;
  var mailbu = document.getElementById('getmail');
  var mailcode_i = document.getElementById('mail_code');
  if (mail === '' || mail === null) {
    if (language_ischinese()) UI.toast('请输入您的邮箱地址.', 'error');
    else UI.toast('Please enter your email address.', 'error');
    return false;
  }
  if (!validaemail(mail)) {
    if (language_ischinese()) UI.toast('请输入有效的邮箱地址.', 'error');
    else UI.toast('Please enter a valid email address.', 'error');
    return false;
  }
  fetch('/sendmail/?to=' + encodeURIComponent(mail) + '&subject=codetoregister&message=' + encodeURIComponent('codetoregister:' + mailcode))
    .then(function (response) { return response.json(); })
    .then(function (data) {
      if (data.code === 400) {
        if (language_ischinese()) UI.toast('邮箱地址无效或已被注册.', 'error');
        else UI.toast('getmail error. Please try again later.', 'error');
      } else if (data.code === 429) {
        UI.toast('发送过于频繁，请稍后再试。', 'warning');
      } else {
        if (language_ischinese()) UI.toast('验证码已发送到您的邮箱，请查收并输入下面的代码。', 'success');
        else UI.toast('the code is posted to your email. Please check it and enter the code below.', 'success');
      }
    })
    .catch(function () {
      if (language_ischinese()) UI.toast('获取邮件失败，请稍后再试.', 'error');
      else UI.toast('getmail error. Please try again later.', 'error');
    });
  mailbu.style.display = 'none';
  mailcode_i.style.display = 'block';
  setTimeout(function () { mailbu.style.display = 'block'; }, 60000);
}

function subimt_request(url, data) {
  const form = document.createElement('form');
  form.setAttribute('method', 'POST');
  form.setAttribute('action', url);
  form.setAttribute('style', 'display:none;');
  for (const key in data) {
    const input = document.createElement('input');
    input.setAttribute('type', 'hidden');
    input.setAttribute('name', key);
    input.setAttribute('value', data[key]);
    form.appendChild(input);
  }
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
  if (score <= 3) {
    return { level: 1, message: language_ischinese() ? '密码太弱，建议增加复杂度。' : 'The password is too weak, it is recommended to increase complexity.' };
  }
  if (score <= 5) {
    return { level: 2, message: language_ischinese() ? '密码强度中等，建议增加复杂度。' : 'Passwords have medium strength, increasing complexity is recommended.' };
  }
  if (score <= 7) {
    return { level: 3, message: language_ischinese() ? '密码强度较高，很好。' : 'The password is strong, very good!' };
  }
  return { level: 4, message: language_ischinese() ? '密码强度很高，非常安全！' : 'The password is very strong and very secure!' };
}

function regzc() {
  var post_user = document.getElementById('zcuser').value;
  var post_pass = document.getElementById('zcpass').value;
  var accoutcode = document.getElementById('accoutcode').value;
  var mailcode2 = document.getElementById('mail_code').value;
  var mailz = document.getElementById('mail').value;
  if (post_user === '' || post_pass === '') {
    UI.toast(language_ischinese() ? '用户名或密码为空' : 'the username or password is empty', 'error');
    createCode();
    return false;
  }
  if (post_user.length < 4 || post_user.length > 10) {
    UI.toast(language_ischinese() ? '用户名长度不在4到10之间' : 'the username length is not between 4 and 10', 'error');
    return false;
  }
  if (post_pass.length < 6 || post_pass.length > 12) {
    UI.toast(language_ischinese() ? '密码长度不在6到12之间' : 'the password length is not between 6 and 12', 'error');
    return false;
  }
  const passwordsafeth_expr = regist_check_password_safe(post_pass);
  if (passwordsafeth_expr.level < 2) {
    UI.toast(passwordsafeth_expr.message, 'warning');
    return false;
  }
  if (accoutcode != display_code.textContent) {
    UI.toast(language_ischinese() ? '账号验证码错误' : 'the account code is wrong', 'error');
    createCode();
    return false;
  }
  if (mailcode2 === '' || mailcode2 != mailcode) {
    UI.toast(language_ischinese() ? '邮箱验证码错误或为空' : 'the email code is wrong or empty', 'error');
    createCode();
    return false;
  }
  if (!window.auth_game || !window.auth_game.auth_new) {
    UI.toast('robot check unavailable', 'error');
    return false;
  }
  auth_game.auth_new(1, 1).then(function (result) {
    if (result) {
      subimt_request('/callreg.php', {
        account: post_user,
        password: post_pass,
        mail: mailz,
        token: window.CSD_API_TOKEN
      });
    } else {
      UI.toast('robot auth failed, please try again', 'error');
    }
  });
  return true;
}

function logzc() {
  var post_userl = document.getElementById('louser').value;
  var post_passl = document.getElementById('lopass').value;
  if (post_userl === '' || post_passl === '') {
    UI.toast(language_ischinese() ? '用户名或密码为空' : 'the username or password is empty', 'error');
    createCode();
    return false;
  }
  if (!window.auth_game || !window.auth_game.auth_new) {
    UI.toast('robot check unavailable', 'error');
    return false;
  }
  auth_game.auth_new(1, 1).then(function (result) {
    if (result) {
      subimt_request('/calllog.php', {
        account2: post_userl,
        password2: post_passl,
        token: window.CSD_API_TOKEN
      });
    } else {
      UI.toast('robot auth failed, please try again', 'error');
    }
  });
  return true;
}
