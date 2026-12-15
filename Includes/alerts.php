<?php foreach (take_flashes() as $f): ?>
  <div class="alert alert-<?= e($f['type']) ?> alert-dismissible fade show" role="alert">
    <?php if ($f['type'] === 'danger'): ?><i class="bi bi-x-octagon"></i><?php elseif ($f['type'] === 'success'): ?><i class="bi bi-check-circle"></i><?php else: ?><i class="bi bi-info-circle"></i><?php endif; ?>
    <?= nl2br(e($f['message'])) ?>
    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Fermer"></button>
  </div>
<?php endforeach; ?>
