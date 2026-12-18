<?php
declare(strict_types=1);
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

$isCustom = ($_GET['branch'] ?? '') === 'userhosts';
$versions = [[
 'version'=>'2.8 (280)','date'=>'2026-11-30','size'=>'511.1 KB','sha256'=>'4384e90789c4098952ae06dc1862e4e731cc1622d393735bb0e1e254ec21a9de','file'=>'https://data.lbs.su/lchat-apps/LChat.apk?v=280','latest'=>true,'changes'=>['APK предоставлен владельцем и опубликован без пересборки.','Подпись сверена с предыдущей опубликованной версией.'],
]];
if ($isCustom) $versions = [[
 'version'=>'1.7-custom (2.8)','date'=>'2026-11-30','size'=>'521.9 KB','sha256'=>'2664a41cabec0271eab1d487c85e1fa1bdc5c502c70f85be7473833a4f6a82da','file'=>'https://data.lbs.su/lchat-apps/userhosts/LChatCustom.apk?v=17','latest'=>true,'changes'=>['Обновление версии для своего сервера, без пересборки.','Устанавливается отдельно от обычного LChat.'],
]];

?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
  <meta name="theme-color" content="#212121">
  <meta name="description" content="Application versions LChat for Android">
  <title>Appendix LChat</title>
  <link rel="icon" href="assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="assets/application.css?v=20261101-apps1">
<script src="assets/lhost-themes.js?v=20261218-minimal1"></script><script src="assets/lchatai-secondary-theme.js?v=20261111-1"></script><link rel="stylesheet" href="assets/lchatai-secondary.css?v=20261111-1"><link rel="stylesheet" href="assets/lhost-pages.css?v=20261205-1"></head>
<body class="lchat-secondary lchat-apps">
  <header class="topbar">
    <a class="back" href="index.php" aria-label="Return to LChat">←</a>
    <a class="brand" href="index.php"><span class="brand-mark">L</span><span>LChat<small>Appendix for Android</small></span></a>
  </header>
  <main>
    <section class="hero">
      <div class="app-icon" aria-hidden="true"><span>L</span></div>
      <div>
        <span class="eyebrow">OFFICIAL ASSEMBLY LCHAT</span>
        <h1>Appendix LChat</h1>
        <p>Native chats, groups, channels, voice messages and internet calls. Select version and download APK directly from this site.</p>
        <div class="requirements"><span>Android 7.0+</span><span><?= $isCustom ? 'Custom · 1.7 · code 17' : 'LChat · 2.8 · code 280' ?></span></div>
      </div>
    </section>

<nav aria-label="Application variants" style="display:flex;flex-wrap:wrap;gap:12px;margin:24px 0"><a class="download" href="application.php" <?= !$isCustom ? 'aria-current="page"' : '' ?>>Regular version</a><a class="download" href="application.php?branch=userhosts" <?= $isCustom ? 'aria-current="page"' : '' ?>>Your server</a></nav>
<section class="versions" aria-labelledby="versions-title">
      <div class="section-heading"><div><span class="eyebrow">VERSION HISTORY</span><h2 id="versions-title">Available assemblies</h2></div><span><?= count($versions) ?> versions</span></div>
      <?php foreach ($versions as $index => $item): ?>
        <article class="version-card<?= !empty($item['latest']) ? ' latest' : '' ?>">
          <div class="version-main">
            <div class="version-number"><span><?= htmlspecialchars($item['version']) ?></span><?php if (!empty($item['latest'])): ?><b>Last</b><?php else: ?><b class="archive">Archive</b><?php endif; ?></div>
            <p class="meta"><?= htmlspecialchars($item['date']) ?> · <?= htmlspecialchars($item['size']) ?></p>
            <ul><?php foreach ($item['changes'] as $change): ?><li><?= htmlspecialchars($change) ?></li><?php endforeach; ?></ul>
          </div>
          <div class="version-actions">
            <a class="download" href="<?= htmlspecialchars($item['file']) ?>" download>Download APK <span>↓</span></a>
            <button class="checksum" type="button" data-hash="<?= htmlspecialchars($item['sha256']) ?>" aria-label="Copy SHA-256 version <?= htmlspecialchars($item['version']) ?>">SHA-256</button>
          </div>
        </article>
      <?php endforeach; ?>
    </section>

<?php if (!$isCustom): ?><section class="versions" aria-labelledby="windows-title"><div class="section-heading"><h2 id="windows-title">LChat для Windows</h2></div><article class="version-card"><div class="version-main"><div class="version-number"><span>Windows 1.0.4 · установщик</span><b>Обновление</b></div><p class="meta">2026-11-30 · 107.9 MB</p><p>Распакуйте ZIP и запустите установщик EXE.</p></div><div class="version-actions"><a class="download" href="https://data.lbs.su/lchat-apps/windows/LChat-Windows-Setup.zip?v=20261130-v28" download>Скачать ZIP ↓</a><button class="checksum" type="button" data-hash="020d32be52959ac04a300b1338d6f69a585d02a377d5c197f829737e85a78900">SHA-256</button></div></article><article class="version-card"><div class="version-main"><div class="version-number"><span>Windows 1.0.4 · без установки</span><b>Обновление</b></div><p class="meta">2026-11-30 · 97.9 MB</p><p>Распакуйте ZIP и запустите EXE из полученной папки.</p></div><div class="version-actions"><a class="download" href="https://data.lbs.su/lchat-apps/windows/LChat-Windows-Portable.zip?v=20261130-v28" download>Скачать ZIP ↓</a><button class="checksum" type="button" data-hash="a50fac7ddd4620fb5bad47952102823bfc30cbabdfcddf8f1313288b96431184">SHA-256</button></div></article></section><?php endif; ?>
<?php if ($isCustom): ?><section class="versions" aria-labelledby="custom-windows-title"><div class="section-heading"><h2 id="custom-windows-title">LChat Custom для Windows</h2></div><article class="version-card"><div class="version-main"><div class="version-number"><span>Custom Windows 1.0.4 · установщик</span><b>Новая версия</b></div><p class="meta">2026-11-30 · 107.9 MB</p><p>Распакуйте ZIP и запустите EXE. Адрес сервера выбирается при первом запуске; смена сервера доступна через трей.</p></div><div class="version-actions"><a class="download" href="https://data.lbs.su/lchat-apps/userhosts/windows/LChatCustom-Windows-Setup.zip?v=20261130-v28" download>Скачать ZIP ↓</a><button class="checksum" type="button" data-hash="c2860637099081509156c645bb02ba2fe62a7bf1dd25b1e464a3f6ae3982f491">SHA-256</button></div></article><article class="version-card"><div class="version-main"><div class="version-number"><span>Custom Windows 1.0.4 · без установки</span><b>Новая версия</b></div><p class="meta">2026-11-30 · 97.9 MB</p><p>Распакуйте ZIP и запустите EXE. Адрес сервера выбирается при первом запуске; смена сервера доступна через трей.</p></div><div class="version-actions"><a class="download" href="https://data.lbs.su/lchat-apps/userhosts/windows/LChatCustom-Windows-Portable.zip?v=20261130-v28" download>Скачать ZIP ↓</a><button class="checksum" type="button" data-hash="44d6d6c0556dbdc682cf920958fa6e124b1f8a6c946aeae4c43f650f473e709a">SHA-256</button></div></article></section><?php endif; ?>
<?php if ($isCustom): ?><section class="versions" aria-labelledby="custom-source-title"><h2 id="custom-source-title">Исходники LChat Custom</h2><article class="version-card"><div class="version-main"><div class="version-number"><span>Android 1.7 + Windows 1.0.4</span></div><p>Читаемые исходники Custom, предоставленные сборщиком. GPL-3.0-only. Для сборки Android нужен свой ключ подписи. Соответствие опубликованным бинарникам пересборкой не проверялось.</p></div><div class="version-actions"><a class="download" href="https://data.lbs.su/lchat-apps/userhosts/LChatCustom-src.zip?v=1.7-1.0.4" download>Скачать исходники ZIP</a><button class="checksum" type="button" data-hash="51f58079cb1ca64b2ef84a7e145ae3eca10a687c4fc8db03d1bafc333ff4fdfe">SHA-256</button></div></article></section><?php endif; ?>
    <section class="install">
      <h2>How to install</h2>
      <ol><li>Download the latest version APK.</li><li>Open the file on your phone.</li><li>If Android will ask for permission, allow installation from this source.</li><li><?php if ($isCustom): ?>Custom is a separate Android application and can be installed alongside regular LChat.<?php else: ?>This regular APK uses a different signing key from retired builds. Preserve needed local data before uninstalling an older app.<?php endif; ?></li></ol>
      <p>Old versions are left for diagnostic purposes. For normal use, select the build marked ”Latest”».</p>
    </section>
  </main>
  <div id="toast" role="status" aria-live="polite" hidden>SHA-256 copied</div>
  <script>
  document.querySelectorAll('.checksum').forEach(button => button.addEventListener('click', async () => {
    try {
      await navigator.clipboard.writeText(button.dataset.hash);
      const toast = document.getElementById('toast'); toast.hidden = false;
      clearTimeout(window.lchatToastTimer); window.lchatToastTimer = setTimeout(() => toast.hidden = true, 1800);
    } catch { window.prompt('SHA-256', button.dataset.hash); }
  }));
  </script>
</body>
</html>
