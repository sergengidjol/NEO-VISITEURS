<?php
declare(strict_types=1);

/** MODULE 17 – Notifications internes (22) */

$uid = user_id();

if (is_post()) {
    switch ($action) {
        case 'read':
            q('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE id = ? AND user_id = ? AND is_read = 0', [input_int('id'), $uid]);
            $link = val('SELECT link FROM notifications WHERE id = ? AND user_id = ?', [input_int('id'), $uid]);
            if ($link && str_starts_with((string) $link, 'index.php?')) {
                header('Location: ' . $link);
                exit;
            }
            redirect('notifications');
        case 'read_all':
            $n = q('UPDATE notifications SET is_read = 1, read_at = NOW() WHERE user_id = ? AND is_read = 0', [$uid])->rowCount();
            flash('success', $n . ' notification(s) marquée(s) comme lue(s).');
            redirect('notifications');
    }
    abort(404);
}

$filter = input('filter', 'unread');
$cat = input('category');
$where = ['user_id = ?'];
$params = [$uid];
if ($filter === 'unread') {
    $where[] = 'is_read = 0';
}
if ($cat && isset(LABELS['notif_category'][$cat])) {
    $where[] = 'category = ?';
    $params[] = $cat;
}
$rows = all('SELECT * FROM notifications' . where_sql($where) . ' ORDER BY created_at DESC, id DESC LIMIT 300', $params);
$unread = (int) val('SELECT COUNT(*) FROM notifications WHERE user_id = ? AND is_read = 0', [$uid]);

echo page_header('Notifications', $unread ? post_button(url('notifications', ['action' => 'read_all']), 'Tout marquer comme lu', [], 'btn-outline-secondary', null, 'check2-all') : '', $unread . ' non lue(s)');
echo '<ul class="nav nav-pills mb-3">';
foreach (['unread' => 'Non lues', 'all' => 'Toutes'] as $k => $t) {
    echo '<li class="nav-item"><a class="nav-link ' . ($filter === $k ? 'active' : '') . '" href="' . e(url('notifications', ['filter' => $k, 'category' => $cat])) . '">' . e($t) . '</a></li>';
}
foreach (LABELS['notif_category'] as $k => [$t]) {
    echo '<li class="nav-item"><a class="nav-link ' . ($cat === $k ? 'active' : '') . '" href="' . e(url('notifications', ['filter' => $filter, 'category' => $cat === $k ? null : $k])) . '">' . e($t) . '</a></li>';
}
echo '</ul>';
if (!$rows) {
    echo empty_state('Aucune notification.', 'bell-slash');
    return;
}
echo '<div class="list-group shadow-sm">';
foreach ($rows as $n) {
    $icon = ['validation' => 'check2-square', 'expiration' => 'hourglass-split', 'sortie' => 'box-arrow-right', 'incident' => 'exclamation-octagon', 'info' => 'info-circle'][$n['category']] ?? 'bell';
    echo '<form method="post" action="' . e(url('notifications', ['action' => 'read'])) . '" class="list-group-item ' . ($n['is_read'] ? '' : 'list-group-item-light fw-semibold') . '">' . csrf_field()
        . '<input type="hidden" name="id" value="' . (int) $n['id'] . '"><div class="d-flex gap-3 align-items-start"><i class="bi bi-' . $icon . ' fs-4 text-' . e(LABELS['notif_category'][$n['category']][1]) . '"></i>'
        . '<div class="flex-grow-1"><div class="d-flex justify-content-between"><span>' . e($n['title']) . '</span><small class="text-muted text-nowrap ms-2">' . fmt_dt($n['created_at']) . '</small></div>'
        . ($n['message'] ? '<div class="small fw-normal">' . e($n['message']) . '</div>' : '') . '</div>'
        . '<button class="btn btn-sm btn-outline-primary text-nowrap">' . ($n['link'] ? 'Ouvrir' : 'Marquer lu') . '</button></div></form>';
}
echo '</div>';
