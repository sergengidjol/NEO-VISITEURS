<?php
declare(strict_types=1);

/** MODULE 19 – Journal d'audit (24, 28) : consultation seule, aucune modification possible. */

$id = input_int('id');
if ($action === 'view' && $id) {
    $a = one('SELECT * FROM audit_logs WHERE id = ?', [$id]) ?? abort(404);
    $pretty = function (?string $json): string {
        if (!$json) {
            return '<span class="text-muted">—</span>';
        }
        $d = json_decode($json, true);
        return '<pre class="small bg-light p-2 rounded mb-0">' . e($d === null ? $json : json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '</pre>';
    };
    echo page_header('Événement d\'audit n° ' . (int) $a['id'], btn_link(url('audit'), 'Journal', 'arrow-left', 'btn-light'));
    echo card('Détail', kv([
        'Date' => fmt_dt($a['created_at'], 'd/m/Y H:i:s'), 'Utilisateur' => e($a['username'] ?? 'système'), 'Action' => e($a['action']),
        'Module' => e($a['module']), 'Objet' => e(($a['entity_type'] ?? '') . ' #' . ($a['entity_id'] ?? '')), 'Adresse IP' => e($a['ip_address']),
        'Navigateur' => '<small>' . e($a['user_agent']) . '</small>', 'Valeurs avant' => $pretty($a['old_values']), 'Valeurs après' => $pretty($a['new_values']),
    ]));
    return;
}

$where = [];
$params = [];
period_filter('a.created_at', $where, $params, date('Y-m-d', strtotime('-7 days')));
foreach (['module' => 'a.module', 'username' => 'a.username', 'action_name' => 'a.action', 'entity_type' => 'a.entity_type', 'entity_id' => 'a.entity_id'] as $k => $col) {
    if (($v = input($k)) !== null && $v !== '') {
        $where[] = "$col = ?";
        $params[] = $v;
    }
}
if ($ip = input('ip')) {
    $where[] = 'a.ip_address = ?';
    $params[] = $ip;
}
$rows = all('SELECT a.id, a.created_at, a.username, a.action, a.module, a.entity_type, a.entity_id, a.ip_address FROM audit_logs a' . where_sql($where) . ' ORDER BY a.id DESC LIMIT 2000', $params);
if (input('format') === 'csv') {
    require_perm('reports.export');
    audit('export_csv', 'Audit', 'audit_logs', null, null, ['lignes' => count($rows)]);
    export_csv('neo-audit-' . date('Ymd-His'), ['N°', 'Date', 'Utilisateur', 'Action', 'Module', 'Objet', 'Id', 'IP'], $rows);
}
$modules = all('SELECT DISTINCT module FROM audit_logs ORDER BY module');
$opt = options(array_combine(array_column($modules, 'module'), array_column($modules, 'module')) ?: [], input('module'), true, 'Tous');
$qs = $_GET;
unset($qs['page']);
echo page_header('Journal d\'audit', can('reports.export') ? btn_link(url('audit', ['format' => 'csv'] + $qs), 'Export CSV', 'filetype-csv', 'btn-outline-secondary') : '',
    'Traçabilité des actions – lecture seule, les entrées ne peuvent être ni modifiées ni supprimées.');
echo filter_bar([
    ffield('date_from', 'Du', 'date'), ffield('date_to', 'Au', 'date'),
    ffield('module', 'Module', 'select', $opt), ffield('username', 'Utilisateur'), ffield('action_name', 'Action'),
    ffield('entity_type', 'Objet'), ffield('entity_id', 'Id objet'), ffield('ip', 'Adresse IP'),
], 'audit');
$h = '<table class="table table-sm table-hover datatable" data-order=\'[[0,"desc"]]\'><thead><tr><th>N°</th><th>Date</th><th>Utilisateur</th><th>Action</th><th>Module</th><th>Objet</th><th>IP</th></tr></thead><tbody>';
foreach ($rows as $r) {
    $h .= '<tr><td><a href="' . e(url('audit', ['action' => 'view', 'id' => $r['id']])) . '">' . (int) $r['id'] . '</a></td><td data-order="' . e($r['created_at']) . '">' . fmt_dt($r['created_at'], 'd/m/Y H:i:s') . '</td><td>' . e($r['username'] ?? 'système') . '</td>'
        . '<td>' . e($r['action']) . '</td><td>' . e($r['module']) . '</td><td>' . e(($r['entity_type'] ?? '') . ($r['entity_id'] ? ' #' . $r['entity_id'] : '')) . '</td><td>' . e($r['ip_address']) . '</td></tr>';
}
echo card(count($rows) . ' événement(s)' . (count($rows) >= 2000 ? ' (limité à 2000, affinez les filtres)' : ''), $h . '</tbody></table>');
