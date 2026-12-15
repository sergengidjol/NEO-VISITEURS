<?php
$menuRoutes = array_filter(require APP_ROOT . '/Config/routes.php', fn ($r) => $r[4] !== null && ($r[1] === null || can(...$r[1])));
uasort($menuRoutes, fn ($a, $b) => $a[4] <=> $b[4]);
?>
<aside class="app-sidebar" id="sidebar">
  <a class="sidebar-brand" href="<?= e(url('dashboard')) ?>">
    <img src="Assets/images/logo-neo-white.svg" alt="NEO" height="34">
    <span><strong>NEO</strong> VISITEURS</span>
  </a>
  <nav class="sidebar-nav">
    <?php foreach ($menuRoutes as $key => [$f, $p, $title, $icon]): ?>
      <a class="sidebar-link<?= $page === $key ? ' active' : '' ?>" href="<?= e(url($key)) ?>">
        <i class="bi bi-<?= e($icon) ?>"></i><span><?= e($title) ?></span>
        <?php if ($key === 'notifications' && $unread > 0): ?><span class="badge rounded-pill bg-danger ms-auto"><?= $unread ?></span><?php endif; ?>
      </a>
    <?php endforeach; ?>
  </nav>
  <div class="sidebar-foot small">
    <i class="bi bi-shield-check"></i> <?= is_internal_network() ? 'Réseau interne' : 'Accès distant sécurisé' ?>
  </div>
</aside>
