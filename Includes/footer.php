    </main>
    <footer class="app-footer">
      <span>© <?= date('Y') ?> NEO INDUSTRY SA – <?= e(config('app_name')) ?> v<?= e(config('version')) ?></span>
      <span class="d-none d-md-inline"><?= e(config('app_tagline')) ?></span>
      <a href="<?= e(url('privacy')) ?>">Protection des données</a>
    </footer>
  </div>
</div>
<script src="Assets/vendor/jquery/jquery.min.js"></script>
<script src="Assets/vendor/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="Assets/vendor/datatables/dataTables.min.js"></script>
<script src="Assets/vendor/datatables/dataTables.bootstrap5.min.js"></script>
<script src="Assets/vendor/chartjs/chart.umd.min.js"></script>
<script src="Assets/vendor/sweetalert2/sweetalert2.all.min.js"></script>
<script src="Assets/js/app.js"></script>
<?php if (!empty($pageScripts)) foreach ($pageScripts as $s): ?><script src="<?= e($s) ?>"></script><?php endforeach; ?>
</body>
</html>
