<?php
declare(strict_types=1);

/**
 * Composants d'interface réutilisables (formulaires, cartes, boutons d'action).
 */

function page_header(string $title, string $actions = '', ?string $subtitle = null): string
{
    return '<div class="page-head"><div><h1 class="h4 mb-0">' . e($title) . '</h1>'
        . ($subtitle ? '<div class="text-muted small">' . $subtitle . '</div>' : '') . '</div>'
        . '<div class="page-actions">' . $actions . '</div></div>';
}

function btn_link(string $href, string $label, string $icon = '', string $class = 'btn-neo'): string
{
    return '<a class="btn ' . e($class) . '" href="' . e($href) . '">' . ($icon ? '<i class="bi bi-' . e($icon) . '"></i> ' : '') . e($label) . '</a>';
}

/** Bouton soumettant un POST (avec CSRF et confirmation SweetAlert2 optionnelle). */
function post_button(string $action, string $label, array $hidden = [], string $class = 'btn-outline-secondary btn-sm', ?string $confirm = null, string $icon = ''): string
{
    $h = '<form method="post" action="' . e($action) . '" class="d-inline"' . ($confirm ? ' data-confirm="' . e($confirm) . '"' : '') . '>' . csrf_field();
    foreach ($hidden as $k => $v) {
        $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return $h . '<button class="btn ' . e($class) . '" type="submit">' . ($icon ? '<i class="bi bi-' . e($icon) . '"></i> ' : '') . e($label) . '</button></form>';
}

function attrs(array $a): string
{
    $s = '';
    foreach ($a as $k => $v) {
        if ($v === false || $v === null) {
            continue;
        }
        $s .= $v === true ? ' ' . e($k) : ' ' . e($k) . '="' . e($v) . '"';
    }
    return $s;
}

function field(string $name, string $label, mixed $value = null, array $opt = []): string
{
    $type = $opt['type'] ?? 'text';
    $req = !empty($opt['required']);
    $col = $opt['col'] ?? 'col-md-6';
    $id = 'f_' . preg_replace('/[^a-z0-9_]/i', '_', $name);
    $value = $value ?? old($name, $opt['default'] ?? '');
    $help = isset($opt['help']) ? '<div class="form-text">' . e($opt['help']) . '</div>' : '';
    $lbl = '<label class="form-label" for="' . $id . '">' . e($label) . ($req ? ' <span class="text-danger">*</span>' : '') . '</label>';
    $common = ['id' => $id, 'name' => $name, 'required' => $req] + ($opt['attrs'] ?? []);
    if ($type === 'textarea') {
        $input = '<textarea class="form-control"' . attrs($common + ['rows' => $opt['rows'] ?? 3]) . '>' . e($value) . '</textarea>';
    } elseif ($type === 'select') {
        $multi = !empty($opt['multiple']);
        $input = '<select class="form-select"' . attrs($common + ['multiple' => $multi, 'name' => $multi ? $name . '[]' : $name]) . '>' . $opt['options'] . '</select>';
    } elseif ($type === 'checkbox') {
        return '<div class="' . e($col) . '"><div class="form-check mt-md-4"><input class="form-check-input" type="checkbox" value="1"'
            . attrs($common + ['checked' => (bool) $value]) . '><label class="form-check-label" for="' . $id . '">' . e($label) . '</label></div>' . $help . '</div>';
    } else {
        $input = '<input class="form-control" type="' . e($type) . '"' . attrs($common + ['value' => (string) $value]) . '>';
    }
    return '<div class="' . e($col) . '">' . $lbl . $input . $help . '</div>';
}

function card(string $title, string $body, string $actions = '', string $class = ''): string
{
    return '<div class="card shadow-sm mb-3 ' . e($class) . '"><div class="card-header d-flex align-items-center"><strong>' . $title . '</strong>'
        . '<div class="ms-auto">' . $actions . '</div></div><div class="card-body">' . $body . '</div></div>';
}

function kv(array $items): string
{
    $h = '<dl class="row mb-0 dl-compact">';
    foreach ($items as $k => $v) {
        $h .= '<dt class="col-sm-5">' . e($k) . '</dt><dd class="col-sm-7">' . ($v === null || $v === '' ? '<span class="text-muted">—</span>' : $v) . '</dd>';
    }
    return $h . '</dl>';
}

function empty_state(string $text, string $icon = 'inbox'): string
{
    return '<div class="empty-state"><i class="bi bi-' . e($icon) . '"></i><p>' . e($text) . '</p></div>';
}

function kpi(string $label, int|string $value, string $icon, string $color = 'primary', ?string $href = null): string
{
    $inner = '<div class="kpi kpi-' . e($color) . '"><div class="kpi-icon"><i class="bi bi-' . e($icon) . '"></i></div>'
        . '<div><div class="kpi-value">' . e($value) . '</div><div class="kpi-label">' . e($label) . '</div></div></div>';
    return $href ? '<a class="kpi-link" href="' . e($href) . '">' . $inner . '</a>' : $inner;
}

function filter_bar(array $fields, string $page, array $extra = []): string
{
    $h = '<form class="filter-bar row g-2 align-items-end mb-3" method="get" action="index.php"><input type="hidden" name="page" value="' . e($page) . '">';
    foreach ($extra as $k => $v) {
        $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    foreach ($fields as $f) {
        $h .= $f;
    }
    return $h . '<div class="col-auto"><button class="btn btn-neo"><i class="bi bi-funnel"></i> Filtrer</button> '
        . '<a class="btn btn-light" href="' . e(url($page, $extra)) . '">Réinitialiser</a></div></form>';
}

function ffield(string $name, string $label, string $type = 'text', string $options = '', string $col = 'col-sm-6 col-md-3 col-xl-2'): string
{
    $v = $_GET[$name] ?? '';
    if ($type === 'select') {
        return '<div class="' . $col . '"><label class="form-label small mb-0">' . e($label) . '</label><select class="form-select form-select-sm" name="' . e($name) . '">' . $options . '</select></div>';
    }
    return '<div class="' . $col . '"><label class="form-label small mb-0">' . e($label) . '</label><input class="form-control form-control-sm" type="' . e($type) . '" name="' . e($name) . '" value="' . e($v) . '"></div>';
}

/** Construit les conditions SQL de période (date_from / date_to) sur une colonne. */
function period_filter(string $column, array &$where, array &$params, ?string $defaultFrom = null, ?string $defaultTo = null): void
{
    $from = input_date('date_from') ?? $defaultFrom;
    $to = input_date('date_to') ?? $defaultTo;
    if ($from) {
        $where[] = "$column >= ?";
        $params[] = $from . ' 00:00:00';
    }
    if ($to) {
        $where[] = "$column <= ?";
        $params[] = $to . ' 23:59:59';
    }
}

function where_sql(array $where): string
{
    return $where ? ' WHERE ' . implode(' AND ', $where) : '';
}
