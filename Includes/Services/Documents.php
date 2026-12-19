<?php
declare(strict_types=1);

/**
 * Production documentaire : note officielle d'autorisation (PDF), exports PDF / Excel / CSV.
 */

function pdf_available(): bool
{
    $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
    if (is_file($autoload)) {
        require_once $autoload;
    }
    return class_exists(\Dompdf\Dompdf::class);
}

function render_pdf(string $html, string $orientation = 'portrait'): string
{
    if (!pdf_available()) {
        throw new BusinessRuleException('La bibliothèque PDF (dompdf) n\'est pas installée : exécutez « composer install ».');
    }
    $opts = new \Dompdf\Options();
    $opts->set('isRemoteEnabled', false);
    $opts->set('defaultFont', 'DejaVu Sans');
    $opts->setChroot(dirname(__DIR__, 2) . '/Assets');
    $pdf = new \Dompdf\Dompdf($opts);
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4', $orientation);
    $pdf->render();
    return $pdf->output();
}

function logo_data_uri(): string
{
    $file = dirname(__DIR__, 2) . '/Assets/images/logo-neo.png';
    return is_file($file) ? 'data:image/png;base64,' . base64_encode((string) file_get_contents($file)) : '';
}

/** HTML de la note officielle d'autorisation (7.6). */
function visit_note_html(array $v, string $noteRef): string
{
    $prest = array_map(fn ($p) => PRESTATIONS[$p] ?? $p, visit_prestations($v));
    $services = all('SELECT DISTINCT d.name FROM visit_services_tasks t JOIN departments d ON d.id = t.department_id WHERE t.visit_request_id = ? ORDER BY d.name', [$v['id']]);
    $derogs = all('SELECT approval_step, conditions, valid_until FROM visit_derogations WHERE visit_request_id = ?', [$v['id']]);
    $zones = all('SELECT z.name FROM access_permissions ap JOIN zones z ON z.id = ap.zone_id WHERE ap.visit_request_id = ? AND ap.revoked_at IS NULL', [$v['id']]);
    $decider = val('SELECT full_name FROM users WHERE id = ?', [$v['decision_by']]);
    $logo = logo_data_uri();
    $company = setting('company_name', 'NEO INDUSTRY SA');
    ob_start();
    ?>
<!doctype html><html lang="fr"><head><meta charset="utf-8"><style>
  body { font-family: 'DejaVu Sans', sans-serif; font-size: 10.5pt; color: #2e221b; }
  .head { border-bottom: 3px solid #8a3815; padding-bottom: 8px; margin-bottom: 14px; }
  .head table { width: 100%; } .co { font-size: 9pt; color: #555; }
  h1 { font-size: 15pt; text-align: center; color: #8a3815; margin: 10px 0 2px; letter-spacing: 1px; }
  .sub { text-align: center; font-size: 9pt; color: #666; margin-bottom: 14px; }
  table.grid { width: 100%; border-collapse: collapse; margin-bottom: 10px; }
  table.grid th { background: #f6ebe1; text-align: left; width: 32%; font-weight: bold; }
  table.grid th, table.grid td { border: 1px solid #e6c9b3; padding: 5px 7px; vertical-align: top; }
  .decision { border: 2px solid #1e7d3c; color: #1e7d3c; font-weight: bold; text-align: center; padding: 6px; font-size: 12pt; margin: 8px 0 12px; }
  h2 { font-size: 11pt; color: #8a3815; border-bottom: 1px solid #e6c9b3; margin: 12px 0 6px; }
  .sign { margin-top: 24px; width: 100%; } .sign td { width: 50%; vertical-align: top; }
  .box { border: 1px dashed #9a8a7c; height: 95px; margin-top: 6px; text-align: center; color: #99a; font-size: 8.5pt; padding-top: 4px; }
  .foot { position: fixed; bottom: -10px; left: 0; right: 0; font-size: 7.5pt; color: #888; text-align: center; border-top: 1px solid #ddd; padding-top: 3px; }
</style></head><body>
<div class="head"><table><tr>
  <td><?php if ($logo): ?><img src="<?= $logo ?>" height="48"><?php else: ?><strong style="font-size:16pt;color:#8a3815">NEO INDUSTRY SA</strong><?php endif; ?></td>
  <td style="text-align:right" class="co"><strong><?= e($company) ?></strong><br><?= e(setting('company_address', '')) ?><br>Direction Générale</td>
</tr></table></div>
<table style="width:100%"><tr><td>Réf. : <strong><?= e($noteRef) ?></strong><br>Dossier : <?= e($v['reference']) ?></td>
<td style="text-align:right">Émise le <?= date('d/m/Y') ?></td></tr></table>
<h1>NOTE D'AUTORISATION DE VISITE</h1>
<div class="sub">Objet : <?= e(mb_strimwidth((string) $v['purpose'], 0, 160, '…')) ?></div>
<table class="grid">
  <tr><th>Organisation</th><td><?= e($v['organization']) ?></td></tr>
  <tr><th>Catégorie de visiteurs</th><td><?= e($v['category_name']) ?></td></tr>
  <tr><th>Représentant</th><td><?= e($v['representative_name']) ?> – <?= e($v['representative_phone']) ?></td></tr>
  <tr><th>Date et heure de la visite</th><td><?= fmt_d(visit_effective_date($v)) ?> à <?= e(substr($v['desired_time'], 0, 5)) ?></td></tr>
  <tr><th>Nombre de participants autorisé</th><td><?= (int) $v['authorized_count'] ?> (annoncé : <?= (int) $v['announced_count'] ?>)</td></tr>
  <?php if ($v['host_department']): ?><tr><th>Service d'accueil</th><td><?= e($v['host_department']) ?></td></tr><?php endif; ?>
  <?php if ($zones): ?><tr><th>Zones autorisées</th><td><?= e(implode(', ', array_column($zones, 'name'))) ?></td></tr><?php endif; ?>
</table>
<div class="decision">DÉCISION DE LA DIRECTION GÉNÉRALE : VISITE AUTORISÉE</div>
<h2>Prestations accordées</h2>
<p><?= $prest ? e(implode(' • ', $prest)) : 'Aucune prestation particulière.' ?></p>
<h2>Instructions particulières</h2>
<p><?= nl2br(e($v['special_instructions'] ?: 'Respect strict des consignes de sécurité et QHSE du site. Port des EPI fournis obligatoire dans les zones concernées.')) ?></p>
<?php if ($derogs): ?><h2>Conditions liées à dérogation</h2><ul>
<?php foreach ($derogs as $d): ?><li><?= e(label('approval_step', $d['approval_step'])) ?> : <?= e($d['conditions']) ?> (valable jusqu'au <?= fmt_dt($d['valid_until']) ?>)</li><?php endforeach; ?></ul><?php endif; ?>
<h2>Services destinataires</h2>
<p><?= $services ? e(implode(' • ', array_column($services, 'name'))) : '—' ?></p>
<table class="sign"><tr>
  <td>Décision prise le <?= fmt_dt($v['decision_at']) ?><br>par <?= e($decider ?: 'la Direction Générale') ?></td>
  <td><strong>Le Directeur Général</strong><div class="box">Signature et cachet</div></td>
</tr></table>
<div class="foot"><?= e($company) ?> – NEO VISITEURS – Note <?= e($noteRef) ?> – Document généré électroniquement, valable revêtu de la signature et du cachet.</div>
</body></html>
    <?php
    return (string) ob_get_clean();
}

/** Génère et archive la note officielle. Retourne le chemin relatif du fichier. */
function visit_generate_note(int $id, int $userId): string
{
    return tx(function () use ($id, $userId) {
        $v = visit_get($id);
        if ($v['status'] !== 'autorisee') {
            throw new BusinessRuleException('La note officielle ne peut être générée que pour une visite autorisée.');
        }
        $ref = $v['note_reference'] ?: next_reference('NA');
        $pdf = render_pdf(visit_note_html($v, $ref));
        $rel = 'documents/notes/' . date('Y') . '/' . random_filename('pdf');
        $abs = config('upload_dir') . '/' . $rel;
        if (!is_dir(dirname($abs))) {
            mkdir(dirname($abs), 0750, true);
        }
        file_put_contents($abs, $pdf);
        update('visit_requests', ['note_reference' => $ref, 'note_path' => $rel, 'note_generated_at' => now()], 'id = ?', [$id]);
        audit('generation_note', 'Visites programmées', 'visit_request', $id, ['note_path' => $v['note_path']], ['note_reference' => $ref, 'note_path' => $rel]);
        return $rel;
    });
}

// ---------------------------------------------------------------------
// Exports tabulaires
// ---------------------------------------------------------------------

function export_csv(string $filename, array $headers, array $rows): never
{
    begin_raw_output();
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.csv"');
    header('X-Content-Type-Options: nosniff');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ';');
    foreach ($rows as $r) {
        fputcsv($out, array_map(fn ($v) => csv_safe((string) ($v ?? '')), array_values($r)), ';');
    }
    fclose($out);
    exit;
}

/** Neutralise l'injection de formules dans les tableurs. */
function csv_safe(string $v): string
{
    return ($v !== '' && in_array($v[0], ['=', '+', '-', '@', "\t", "\r"], true) && !is_numeric($v)) ? "'" . $v : $v;
}

function xlsx_col(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

/** Génération XLSX native (Office Open XML) sans dépendance. */
function build_xlsx(string $title, array $headers, array $rows): string
{
    $x = fn ($v) => htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    $sheet = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews><cols>';
    foreach ($headers as $i => $h) {
        $sheet .= '<col min="' . ($i + 1) . '" max="' . ($i + 1) . '" width="22" customWidth="1"/>';
    }
    $sheet .= '</cols><sheetData>';
    $all = array_merge([$headers], array_map('array_values', $rows));
    foreach ($all as $ri => $row) {
        $sheet .= '<row r="' . ($ri + 1) . '">';
        foreach ($row as $ci => $val) {
            $ref = xlsx_col($ci) . ($ri + 1);
            $style = $ri === 0 ? ' s="1"' : '';
            if ($ri > 0 && is_numeric($val) && !preg_match('/^0\d/', (string) $val) && strlen((string) $val) < 15) {
                $sheet .= '<c r="' . $ref . '"><v>' . $x($val) . '</v></c>';
            } else {
                $sheet .= '<c r="' . $ref . '" t="inlineStr"' . $style . '><is><t xml:space="preserve">' . $x($val) . '</t></is></c>';
            }
        }
        $sheet .= '</row>';
    }
    $sheet .= '</sheetData>' . (count($headers) ? '<autoFilter ref="A1:' . xlsx_col(count($headers) - 1) . max(1, count($all)) . '"/>' : '') . '</worksheet>';

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx');
    $zip = new ZipArchive();
    $zip->open($tmp, ZipArchive::OVERWRITE);
    $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/><Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/></Types>');
    $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="' . $x(mb_substr(preg_replace('/[\\\\\/\?\*\[\]:]/', ' ', $title), 0, 31)) . '" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/><Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>');
    $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><color rgb="FFFFFFFF"/><name val="Calibri"/></font></fonts><fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF0B4F8A"/></patternFill></fill></fills><borders count="1"><border/></borders><cellStyleXfs count="1"><xf/></cellStyleXfs><cellXfs count="2"><xf/><xf fontId="1" fillId="2" applyFont="1" applyFill="1"/></cellXfs></styleSheet>');
    $zip->addFromString('xl/worksheets/sheet1.xml', $sheet);
    $zip->close();
    $data = (string) file_get_contents($tmp);
    unlink($tmp);
    return $data;
}

function export_xlsx(string $filename, string $title, array $headers, array $rows): never
{
    $data = build_xlsx($title, $headers, $rows);
    begin_raw_output();
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="' . $filename . '.xlsx"');
    header('Content-Length: ' . strlen($data));
    echo $data;
    exit;
}

function report_html(string $title, string $period, array $headers, array $rows): string
{
    $logo = logo_data_uri();
    $h = '<!doctype html><html><head><meta charset="utf-8"><style>
      body{font-family:"DejaVu Sans",sans-serif;font-size:8pt;color:#2e221b}
      .t{width:100%;border-bottom:2px solid #8a3815;margin-bottom:8px} h1{font-size:13pt;color:#8a3815;margin:0}
      table.d{width:100%;border-collapse:collapse} table.d th{background:#8a3815;color:#fff;padding:4px;text-align:left}
      table.d td{border-bottom:1px solid #ebe2d4;padding:3px 4px} table.d tr:nth-child(even) td{background:#faf6ef}
      .f{margin-top:8px;color:#777;font-size:7pt}</style></head><body>';
    $h .= '<table class="t"><tr><td>' . ($logo ? '<img src="' . $logo . '" height="34">' : '<strong>NEO INDUSTRY SA</strong>') . '</td>'
        . '<td style="text-align:right"><h1>' . e($title) . '</h1>' . e($period) . '</td></tr></table>';
    $h .= '<table class="d"><thead><tr>';
    foreach ($headers as $c) {
        $h .= '<th>' . e($c) . '</th>';
    }
    $h .= '</tr></thead><tbody>';
    foreach ($rows as $r) {
        $h .= '<tr>';
        foreach ($r as $v) {
            $h .= '<td>' . e($v) . '</td>';
        }
        $h .= '</tr>';
    }
    if (!$rows) {
        $h .= '<tr><td colspan="' . count($headers) . '">Aucune donnée sur la période.</td></tr>';
    }
    $h .= '</tbody></table><div class="f">' . count($rows) . ' ligne(s) – édité le ' . date('d/m/Y H:i') . ' par ' . e(current_user()['full_name'] ?? 'système') . ' – NEO VISITEURS</div></body></html>';
    return $h;
}

function export_pdf(string $filename, string $title, string $period, array $headers, array $rows): never
{
    $pdf = render_pdf(report_html($title, $period, $headers, $rows), count($headers) > 6 ? 'landscape' : 'portrait');
    begin_raw_output();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . $filename . '.pdf"');
    header('Content-Length: ' . strlen($pdf));
    echo $pdf;
    exit;
}
