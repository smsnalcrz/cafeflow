<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="theme-color" content="#162318">
  <link rel="icon" type="image/svg+xml" href="assets/images/favicon.svg?v=<?= $ver('assets/images/favicon.svg') ?>">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=IBM+Plex+Mono:wght@500;600;700&family=Inter:wght@400;500;600;700;800&display=swap">
  <script>
    (function() {
      try {
        var s = localStorage.getItem('cafeflow_theme');
        var t = s || (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
        document.documentElement.setAttribute('data-theme', t);
        if (t === 'dark') document.documentElement.classList.add('dark-mode');
      } catch (e) {}
    })();
  </script>
  <title>CafeFlow · DK Cafe</title>
  <?php foreach ($cssModules as $css): ?>
  <link rel="stylesheet" href="<?= $css ?>?v=<?= $ver($css) ?>">
  <?php endforeach; ?>
</head>
<body>
