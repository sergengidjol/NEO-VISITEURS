<?php
/** @var string $pageTitle */
/** @var string $page */
$unread = (int) val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [user_id()]);
?>
<!doctype html>
<html lang="fr">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= e(csrf_token()) ?>">
  <title><?= e($pageTitle) ?> – <?= e(config('app_name')) ?></title>
  <link rel="icon" href="<?= e(asset('favicon.ico')) ?>" sizes="any">
  <link rel="icon" href="<?= e(asset('Assets/images/favicon.png')) ?>" type="image/png">
  <link rel="apple-touch-icon" href="<?= e(asset('Assets/images/apple-touch-icon.png')) ?>">
  <meta name="theme-color" content="#8a3815">
  <link rel="stylesheet" href="<?= e(asset('Assets/vendor/bootstrap/css/bootstrap.min.css')) ?>">
  <link rel="stylesheet" href="<?= e(asset('Assets/vendor/bootstrap-icons/font/bootstrap-icons.min.css')) ?>">
  <link rel="stylesheet" href="<?= e(asset('Assets/vendor/datatables/dataTables.bootstrap5.min.css')) ?>">
  <link rel="stylesheet" href="<?= e(asset('Assets/css/app.css')) ?>">
</head>
<body>
<div class="app-shell">
  <?php require __DIR__ . '/sidebar.php'; ?>
  <div class="app-main">
    <?php require __DIR__ . '/navbar.php'; ?>
    <main class="app-content container-fluid">
      <?php require __DIR__ . '/alerts.php'; ?>
