<?php
/** @var string $message @var string $location @var string $type @var string $extraScript */
$type = $type ?? 'error';
$extraScript = $extraScript ?? '';
?>
  <main class="ui-main ui-container">
    <div class="ui-card" style="max-width:520px;margin:0 auto">
      <div class="ui-state">
        <div class="ui-state__icon" aria-hidden="true">i</div>
        <div class="ui-state__title">操作结果</div>
        <div class="ui-state__desc"><?= e($message) ?></div>
        <a class="ui-btn" href="<?= e($location) ?>">立即跳转</a>
        <p class="ui-muted ui-text-sm">若未自动跳转，请点击上方按钮。</p>
      </div>
    </div>
  </main>
  <script>
    <?= $extraScript ?>
    (function () {
      var noticeMessage = <?= json_encode($message, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      var noticeType = <?= json_encode($type) ?>;
      var noticeLocation = <?= json_encode($location, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
      function run() {
        if (window.UI && typeof UI.toast === 'function') UI.toast(noticeMessage, noticeType);
        setTimeout(function () { window.location.href = noticeLocation; }, 900);
      }
      if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run);
      else run();
    })();
  </script>
