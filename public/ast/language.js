/* Internationalization: dictionary + textContent only. Depends on /ast/ui/ui.js. */
(function (global) {
  'use strict';

  async function ill8_language_loading(lang) {
    try {
      var response = await fetch('/ast/language/' + encodeURIComponent(lang) + '.json');
      if (!response.ok) throw new Error('HTTP ' + response.status);
      return await response.json();
    } catch (error) {
      if (global.console) console.warn('[i18n] failed to load "' + lang + '"', error);
      return null;
    }
  }

  function applyTranslations(translations) {
    if (!translations) return;
    document.querySelectorAll('[data-i18n]').forEach(function (element) {
      var key = element.getAttribute('data-i18n');
      var value = translations[key];
      if (value === undefined) {
        if (global.console && global.location.hostname === 'localhost') console.warn('[i18n] missing key:', key);
        return;
      }
      if (element.tagName === 'INPUT' || element.tagName === 'TEXTAREA') element.placeholder = value;
      else element.textContent = value;
    });
  }

  function currentLang() {
    try { return global.localStorage.getItem('selectedLang') || (global.navigator.language.split('-')[0]) || 'en'; }
    catch (e) { return 'en'; }
  }

  async function applyCurrentLanguage() {
    var lang = currentLang();
    var translations = await ill8_language_loading(lang);
    if (translations) applyTranslations(translations);
    if (global.UI) global.UI.setLanguage(lang);
    else document.documentElement.setAttribute('lang', lang);
    return translations;
  }

  function openLanguagePicker() {
    var lang = currentLang();
    var next = lang.toLowerCase().indexOf('zh') === 0 ? 'en' : 'zh';
    if (global.UI) {
      global.UI.setLanguage(next);
      global.UI.toast(next === 'zh' ? '已切换为中文' : 'Switched to English', 'success');
    }
    applyCurrentLanguage();
    return next;
  }

  function language_ischinese() {
    return currentLang().toLowerCase().indexOf('zh') === 0;
  }

  global.ill8_language_loading = ill8_language_loading;
  global.applyTranslations = applyTranslations;
  global.applyCurrentLanguage = applyCurrentLanguage;
  global.openLanguagePicker = openLanguagePicker;
  global.language_ischinese = language_ischinese;

  document.addEventListener('DOMContentLoaded', function () {
    var trigger = document.getElementById('switch_language_choose_ili8_id');
    if (trigger) trigger.addEventListener('click', openLanguagePicker);
    applyCurrentLanguage();
  });
})(window);
