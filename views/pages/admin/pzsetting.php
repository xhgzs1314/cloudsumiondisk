<?php
/** @var string $s @var array<string,mixed> $section */
$tabs = ['mail' => '邮箱', 'redis' => 'Redis', 'oss' => '对象存储', 'space' => '存储限制', 'personal' => '站点', 'upload' => '上传限制', 'download' => '下载速度'];
?>
<div class="section-head"><span class="section-head__num">02 — 配置文件</span><h2>配置文件</h2><span class="section-head__note">SETTINGS</span></div>
<div class="dossier dossier--accent">
  <nav class="admin-tabs" aria-label="分区">
<?php foreach ($tabs as $key => $label): ?>
    <a href="?s=<?= e($key) ?>" class="<?= $s === $key ? 'active' : '' ?>"><?= e($label) ?></a>
<?php endforeach; ?>
  </nav>
  <section class="ui-stack" aria-label="配置表单">
    <div class="section-head"><span class="section-head__num"><?= e(strtoupper($s)) ?></span><h2><?= e($tabs[$s]) ?>配置</h2></div>
<?php if ($s === 'mail'): ?>
    <form action="plugin/call/smtp.php" method="post" class="ui-form ui-form-grid">
      <?= csrf_field() ?>
      <div class="ui-field"><label class="ui-field__label" for="smtp_host">smtp服务器</label><input class="ui-field__control" type="text" id="smtp_host" name="smtp_host" value="<?= e($section['smtp_host']) ?>" placeholder="请输入smtp服务器"></div>
      <div class="ui-field"><label class="ui-field__label" for="smtp_port">端口号</label><input class="ui-field__control" type="number" id="smtp_port" name="smtp_port" value="<?= e((string)$section['smtp_port']) ?>" placeholder="请输入端口号"></div>
      <div class="ui-field"><label class="ui-field__label" for="smtp_secure">协议</label><input class="ui-field__control" type="text" id="smtp_secure" name="smtp_secure" value="<?= e($section['smtp_secure']) ?>" placeholder="TLS 或者 ssl"></div>
      <div class="ui-field"><label class="ui-field__label" for="smtp_user">邮箱用户</label><input class="ui-field__control" type="text" id="smtp_user" name="smtp_user" value="<?= e($section['smtp_user']) ?>" placeholder="请输入邮箱用户名"></div>
      <div class="ui-field"><label class="ui-field__label" for="smtp_pass">邮箱授权码</label><input class="ui-field__control" type="text" id="smtp_pass" name="smtp_pass" value="<?= e($section['smtp_pass']) ?>" placeholder="请输入邮箱鉴权码"></div>
      <div class="ui-field"><label class="ui-field__label" for="imap_host">IMAP服务器</label><input class="ui-field__control" type="text" id="imap_host" name="imap_host" value="<?= e($section['imap_host']) ?>" placeholder="请输入IMAP服务器"><small class="help-block">仅用于后台登录时邮箱验证</small></div>
      <div class="ui-row" style="grid-column:1/-1"><button type="submit" class="ui-btn">保存</button></div>
    </form>
<?php elseif ($s === 'redis'): ?>
    <form action="plugin/call/redis.php" method="post" class="ui-form ui-form-grid">
      <?= csrf_field() ?>
      <div class="ui-field"><label class="ui-field__label" for="redis_host">Redis IP</label><input class="ui-field__control" type="text" id="redis_host" name="title" value="<?= e($section['host']) ?>" placeholder="redis ip"></div>
      <div class="ui-field"><label class="ui-field__label" for="redis_port">Redis Port</label><input class="ui-field__control" type="number" id="redis_port" name="admin" value="<?= e((string)$section['port']) ?>" placeholder="redis port"></div>
      <div class="ui-field"><label class="ui-field__label" for="redis_pass">Redis Password</label><input class="ui-field__control" type="text" id="redis_pass" name="call" value="<?= e($section['password']) ?>" placeholder="redis password"></div>
      <div class="ui-row" style="grid-column:1/-1"><button type="submit" class="ui-btn">保存</button></div>
    </form>
<?php elseif ($s === 'oss'): ?>
    <form action="plugin/call/oss.php" method="post" class="ui-form ui-form-grid">
      <?= csrf_field() ?>
      <div class="ui-field"><label class="ui-field__label" for="oss_key">Access Key</label><input class="ui-field__control" type="text" id="oss_key" name="smtp_host" value="<?= e($section['access_key_id']) ?>" placeholder="请输入Access KEY"></div>
      <div class="ui-field"><label class="ui-field__label" for="oss_secret">Access Secret</label><input class="ui-field__control" type="text" id="oss_secret" name="smtp_port" value="<?= e($section['access_key_secret']) ?>" placeholder="请输入Access Secret"></div>
      <div class="ui-field"><label class="ui-field__label" for="oss_bucket">存储桶名</label><input class="ui-field__control" type="text" id="oss_bucket" name="smtp_secure" value="<?= e($section['bucket']) ?>" placeholder="Bucket"></div>
      <div class="ui-field"><label class="ui-field__label" for="oss_endpoint">端点</label><input class="ui-field__control" type="text" id="oss_endpoint" name="smtp_user" value="<?= e($section['endpoint']) ?>" placeholder="请输入端点"></div>
      <div class="ui-field"><label class="ui-field__label" for="oss_region">区域</label><input class="ui-field__control" type="text" id="oss_region" name="region" value="<?= e($section['region']) ?>" placeholder="region"></div>
      <div class="ui-row" style="grid-column:1/-1"><button type="submit" class="ui-btn">保存</button></div>
    </form>
<?php elseif ($s === 'space'): ?>
    <form action="plugin/call/space.php" method="post" class="ui-form ui-form-grid">
      <?= csrf_field() ?>
      <div class="ui-field"><label class="ui-field__label" for="reg_capacity">注册赠送存储容量</label><input class="ui-field__control" type="text" id="reg_capacity" name="title" value="<?= e($section['capacity']) ?>"><small class="help-block">单位：GB</small></div>
      <div class="ui-field"><label class="ui-field__label" for="reg_rate">注册赠送每日下载流量</label><input class="ui-field__control" type="text" id="reg_rate" name="admin" value="<?= e($section['rate']) ?>"><small class="help-block">单位：GB</small></div>
      <div class="ui-row" style="grid-column:1/-1"><button type="submit" class="ui-btn">保存</button></div>
    </form>
<?php elseif ($s === 'personal'): ?>
    <form action="plugin/call/personal.php" method="post" class="ui-form ui-form-grid">
      <?= csrf_field() ?>
      <div class="ui-field"><label class="ui-field__label" for="admin_path">后台登录地址</label><input class="ui-field__control" type="text" id="admin_path" name="title" value="<?= e($section['admin']) ?>"><small class="help-block">改动后请使用新地址访问后台</small></div>
      <div class="ui-field"><label class="ui-field__label" for="quascode">准站码</label><input class="ui-field__control" type="text" id="quascode" name="admin" value="<?= e($section['quascode']) ?>"><small class="help-block">不要泄露给其他人</small></div>
      <div class="ui-field"><label class="ui-field__label" for="visitor_limit">下载大小限制（访客 MB）</label><input class="ui-field__control" type="number" id="visitor_limit" name="visitor" value="<?= (int)$section['notlogined'] ?>"></div>
      <div class="ui-field"><label class="ui-field__label" for="visitor_upload">上传大小限制（访客 MB）</label><input class="ui-field__control" type="number" id="visitor_upload" name="visitor2" value="<?= (int)$section['notlogined2'] ?>"></div>
      <div class="ui-row" style="grid-column:1/-1"><button type="submit" class="ui-btn">保存</button></div>
    </form>
<?php elseif ($s === 'upload'): ?>
    <form action="plugin/call/upload.php" method="post" class="ui-form ui-form-grid">
      <?= csrf_field() ?>
      <div class="ui-field"><label class="ui-field__label" for="max_upload_mb">单文件上传大小上限</label><input class="ui-field__control" type="number" id="max_upload_mb" name="max_mb" min="1" max="10240" step="1" value="<?= (int)$section['max_mb'] ?>"><small class="help-block">单位 MB，范围 1 ~ 10240，默认 100。同时约束浏览器分片直传、代理分片上传与 WebDAV PUT/COPY；访客上传仍受站点配置中的访客上限限制。</small></div>
      <div class="ui-row" style="grid-column:1/-1"><button type="submit" class="ui-btn">保存</button></div>
    </form>
<?php else: ?>
    <form action="plugin/call/download.php" method="post" class="ui-form ui-form-grid">
      <?= csrf_field() ?>
      <?php foreach (['a' => '小于等于1MB', 'b' => '小于等于5MB', 'c' => '小于等于10MB', 'd' => '小于等于50MB', 'e' => '小于等于100MB', 'f' => '小于等于500MB', 'g' => '大于500MB'] as $key => $label): ?>
      <div class="ui-field"><label class="ui-field__label" for="speed_<?= e($key) ?>"><?= e($label) ?></label><input class="ui-field__control" type="number" id="speed_<?= e($key) ?>" name="<?= e($key) ?>" value="<?= (int)($section[$key] ?? 0) ?>"><small class="help-block">单位：字节/秒</small></div>
      <?php endforeach; ?>
      <div class="ui-row" style="grid-column:1/-1"><button type="submit" class="ui-btn">保存</button></div>
    </form>
<?php endif; ?>
  </section>
</div>
