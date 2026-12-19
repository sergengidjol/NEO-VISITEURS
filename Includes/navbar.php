<?php $u = current_user(); ?>
<header class="app-topbar">
  <button class="btn btn-link text-dark d-lg-none" type="button" data-toggle-sidebar aria-label="Menu"><i class="bi bi-list fs-4"></i></button>
  <div class="topbar-title"><i class="bi bi-<?= e($pageIcon ?? 'circle') ?>"></i> <?= e($pageTitle) ?></div>
  <?php if (can('movements.view', 'contractors.view', 'visits.view', 'spontaneous.view', 'identification.view', 'identification.capture')): ?>
  <form class="topbar-search d-none d-md-flex" action="index.php" method="get" role="search">
    <input type="hidden" name="page" value="search">
    <i class="bi bi-search"></i>
    <input class="form-control form-control-sm" name="q" placeholder="Nom, dossier, entreprise, badge, autorisation…" value="<?= e($_GET['q'] ?? '') ?>" autocomplete="off">
  </form>
  <?php endif; ?>
  <div class="ms-auto d-flex align-items-center gap-2">
    <a class="btn btn-light position-relative" href="<?= e(url('notifications')) ?>" title="Notifications">
      <i class="bi bi-bell"></i>
      <?php if ($unread > 0): ?><span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger"><?= $unread > 99 ? '99+' : $unread ?></span><?php endif; ?>
    </a>
    <div class="dropdown">
      <button class="btn btn-light dropdown-toggle" data-bs-toggle="dropdown"><i class="bi bi-person-circle"></i> <span class="d-none d-sm-inline"><?= e($u['full_name']) ?></span></button>
      <ul class="dropdown-menu dropdown-menu-end">
        <li><h6 class="dropdown-header"><?= e(implode(', ', array_map(fn ($r) => (string) val('SELECT name FROM roles WHERE code = ?', [$r]), $_SESSION['roles'] ?? []))) ?></h6></li>
        <li><a class="dropdown-item" href="<?= e(url('profile')) ?>"><i class="bi bi-key"></i> Mon compte / mot de passe</a></li>
        <li><hr class="dropdown-divider"></li>
        <li><form method="post" action="index.php?page=logout"><?= csrf_field() ?><button class="dropdown-item text-danger"><i class="bi bi-box-arrow-right"></i> Se déconnecter</button></form></li>
      </ul>
    </div>
  </div>
</header>
