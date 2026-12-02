<?php
require_once __DIR__ . '/functions/portal_auth.php';
$actor = portal_require_permission('pricing_view');
require_once __DIR__ . '/app/Services/PricingService.php';
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow');
header('Referrer-Policy: no-referrer');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { http_response_code(405); header('Allow: GET'); exit('Method not allowed.'); }
$rows = [];
$error = false;
try {
    $rows = \App\Services\PricingService::rimMarkups(\App\Db\Db::pdo());
} catch (Throwable $e) {
    $error = true;
    http_response_code(503);
    error_log('LTC pricing configuration unavailable: ' . get_class($e));
}
function pricing_h($value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function pricing_money($value): string {
    return $value === null || $value === '' || !is_numeric($value) ? 'Not set' : '£' . number_format((float)$value, 2, '.', ',');
}
function pricing_warnings(array $row): array {
    $warnings = [];
    if ($row['rimDesc'] === null || trim((string)$row['rimDesc']) === '') $warnings[] = 'Missing rim size';
    if ((int)$row['RimMatches'] > 1) $warnings[] = 'Duplicate rim size';
    foreach (['rimMarkupTrade'=>'Trade', 'rimMarkupMailOrder'=>'Mail order'] as $key=>$label) {
        if ($row[$key] === null || $row[$key] === '' || !is_numeric($row[$key])) $warnings[] = $label . ' markup not set';
        elseif ((float)$row[$key] < 0) $warnings[] = $label . ' markup negative';
    }
    return $warnings;
}
$flagged = count(array_filter($rows, static function ($row) { return (bool)pricing_warnings($row); }));
?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>LTC Portal – Pricing configuration</title><link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link rel="stylesheet" href="css/staff-dashboard.css?v=20261128-2a"></head>
<body class="staff-body">
<?php include __DIR__ . '/functions/menu.php'; ?>
<main class="staff-main">
<header class="staff-heading"><div><p class="staff-eyebrow">LTC STAFF PORTAL</p><h1>Pricing configuration</h1><p>Existing rim-based markups · Review and simulation</p></div><div class="d-flex flex-wrap gap-2"><a class="btn btn-primary" href="staff-pricing-preview.php">Pricing rule preview</a><a class="btn btn-outline-primary" href="staff-pricing.php">Refresh</a></div></header>
<section class="staff-panel mb-3"><h2>Current Trade pricing</h2><p>Unit selling price excluding VAT = supplier unit buy price + Trade markup for the rim size, rounded to two decimal places in the database.</p><p class="mb-0">Search, add to basket and checkout use the same calculation. The existing <code>tblrim</code> table remains the source of the markups. Existing prices are unchanged by this update. Use the rule preview to compare proposed methods without affecting live prices.</p></section>
<section class="staff-panel"><h2>Existing rim markup records</h2>
<p>The example column assumes a £50.00 unit buy price (ex VAT). It is illustrative only, not a live tyre quotation. The mail order column displays the existing stored markup; the legacy retail selling-price formula has not been verified.</p>
<?php if ($error): ?><p class="staff-error" role="alert">Pricing configuration could not be loaded. Please try again.</p>
<?php elseif (!$rows): ?><p role="alert">No rim markup records found. Check the existing database configuration.</p>
<?php else: ?>
<p><?= count($rows) ?> records · <?= $flagged ?> records flagged for review. A flag does not change the current pricing rules.</p>
<div class="staff-table-scroll" tabindex="0" aria-label="Existing rim markups"><table style="min-width:750px"><thead><tr><th scope="col">Reference</th><th scope="col">Rim size</th><th scope="col">Type</th><th scope="col" class="num">Trade markup</th><th scope="col" class="num">Mail order markup</th><th scope="col" class="num">Example Trade ex VAT</th><th scope="col">Review</th><?php if ($actor['role_code']==='system_admin'): ?><th scope="col">Maintenance</th><?php endif; ?></tr></thead><tbody>
<?php foreach ($rows as $row): $warnings = pricing_warnings($row); ?>
<tr><td><?= pricing_h($row['rimRef']) ?></td><th scope="row"><?= pricing_h($row['rimDesc'] ?? 'Not set') ?></th><td><?= pricing_h($row['rimType'] ?? 'Not set') ?></td><td class="num"><?= pricing_h(pricing_money($row['rimMarkupTrade'])) ?></td><td class="num"><?= pricing_h(pricing_money($row['rimMarkupMailOrder'])) ?></td><td class="num"><?= pricing_h(pricing_money($row['ExampleTrade'])) ?></td><td><?php if ($warnings): ?><span class="staff-error"><?= pricing_h(implode('; ', $warnings)) ?></span><?php else: ?><span class="staff-muted">—</span><?php endif; ?></td><?php if ($actor['role_code']==='system_admin'): ?><td><a class="btn btn-sm btn-outline-primary" href="staff-pricing-edit.php?id=<?= pricing_h($row['rimRef']) ?>">Review / edit</a></td><?php endif; ?></tr>
<?php endforeach; ?></tbody></table></div>
<?php endif; ?></section>
<section class="staff-panel staff-transition"><h2>Next steps</h2><p>Rule previews do not affect live prices. Live maintenance is disabled by default, restricted to System Administrators and requires explicit approval. Legacy retail pricing remains unverified; the original Admin application still shares this table.</p></section>
</main></body></html>
