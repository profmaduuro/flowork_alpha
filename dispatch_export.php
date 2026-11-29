<?php
session_start();
require_once "includes/auth.php";
require_once "includes/conn.php";
require_login();

// Dispatch Export: every truck load (dispatch destination) of this selling point,
// any date, with its totals and the same PDF / CSV / TPZ (.v) files the Dispatch
// page makes for today's loads. The files come from dispatch.php's own exports.
$page_title  = "Dispatch Export";
$active_page = "dispatch_export";
$spid        = (int)($_SESSION['selling_pointid'] ?? 0);
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES);

$valid_date = fn($d) => (is_string($d) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d)) ? $d : null;
$to   = $valid_date($_GET['to'] ?? '')   ?? date('Y-m-d');
$from = $valid_date($_GET['from'] ?? '') ?? date('Y-m-d', strtotime("$to -30 days"));
if ($from > $to) [$from, $to] = [$to, $from];
$q     = trim((string)($_GET['q'] ?? ''));
$state = in_array($_GET['state'] ?? '', ['open', 'closed'], true) ? $_GET['state'] : '';

$loads = [];
$ok = $conn->query("SHOW TABLES LIKE 'dispatch_destination'")->num_rows > 0
   && $conn->query("SHOW TABLES LIKE 'selling_point_dispatch'")->num_rows > 0
   && $conn->query("SHOW TABLES LIKE 'dispatch'")->num_rows > 0;

if ($ok && $spid) {
    // Older databases keep created_at as text (sometimes blank) and the real time in `datetime`
    $has_dt = $conn->query("SHOW COLUMNS FROM dispatch_destination LIKE 'datetime'")->num_rows > 0;
    $when = $has_dt ? "IF(dd.created_at REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2}', dd.created_at, dd.`datetime`)" : "dd.created_at";
    $where = "b.selling_pointid = ? AND DATE($when) BETWEEN ? AND ?";
    $types = 'iss'; $args = [$spid, $from, $to];
    if ($state !== '') { $where .= ' AND dd.open_close = ?'; $types .= 'i'; $args[] = $state === 'open' ? 1 : 0; }
    if ($q !== '') {
        $where .= " AND (spd.destination LIKE ? OR b.name LIKE ? OR dd.horse_num LIKE ? OR dd.trailer_num LIKE ?
                         OR CONCAT(dd.driver_name,' ',dd.driver_surname) LIKE ?)";
        $like = '%' . $q . '%';
        $types .= 'sssss'; array_push($args, $like, $like, $like, $like, $like);
    }
    $sql = "SELECT dd.id, $when AS created_at, dd.open_close, dd.horse_num, dd.trailer_num,
                   dd.driver_name, dd.driver_surname,
                   spd.destination, b.name AS buyer_name, b.buyer_code,
                   COUNT(sb.id) AS bales,
                   COALESCE(SUM(bm.mass), 0) AS mass,
                   COALESCE(SUM(bm.mass * IF(sb.price > 10, sb.price / 100, sb.price)), 0) AS value
            FROM dispatch_destination dd
            JOIN selling_point_dispatch spd ON spd.id = dd.selling_point_dispatchid
            JOIN buyer b                    ON b.id   = spd.buyerid
            LEFT JOIN dispatch d            ON d.dispatch_destinationid = dd.id
            LEFT JOIN sold_bales sb         ON sb.id  = d.sold_baleid
            LEFT JOIN tickets t             ON t.id   = sb.ticketsid
            LEFT JOIN bale_junus bj         ON bj.id  = t.bale_junusid
            LEFT JOIN bale_mass bm          ON bm.id  = bj.bale_massid
            WHERE $where
            GROUP BY dd.id
            ORDER BY 2 DESC, dd.id DESC
            LIMIT 500";
    $st = $conn->prepare($sql);
    if ($st) {
        $st->bind_param($types, ...$args);
        if ($st->execute()) $loads = $st->get_result()->fetch_all(MYSQLI_ASSOC);
        else error_log('dispatch_export: ' . $st->error);
    } else {
        error_log('dispatch_export: ' . $conn->error);
    }
}

$t_bales = array_sum(array_column($loads, 'bales'));
$t_mass  = array_sum(array_column($loads, 'mass'));
$t_value = array_sum(array_column($loads, 'value'));

include "includes/layout.php";
?>

<div class="page-header">
  <div class="page-header-left">
    <h2>Dispatch Export</h2>
    <p>Every truck load, any date: print the dispatch note or download CSV / TPZ files</p>
  </div>
  <a href="dispatch.php" class="btn btn-ghost btn-sm">← Back to Dispatch</a>
</div>

<?php if (!$spid): ?>
<div class="alert alert-gold" style="margin-bottom:1rem">No selling point selected. Sign out, choose a floor when you sign in again, and reload this page.</div>
<?php endif; ?>

<div class="card" style="margin-bottom:1rem">
  <form method="get" class="card-body" style="display:flex;gap:.75rem;flex-wrap:wrap;align-items:flex-end">
    <div><label style="display:block;font-size:.75rem;color:var(--muted);margin-bottom:.2rem">From</label><input type="date" name="from" class="form-control" value="<?=$h($from)?>"></div>
    <div><label style="display:block;font-size:.75rem;color:var(--muted);margin-bottom:.2rem">To</label><input type="date" name="to" class="form-control" value="<?=$h($to)?>"></div>
    <div><label style="display:block;font-size:.75rem;color:var(--muted);margin-bottom:.2rem">Status</label>
      <select name="state" class="form-control">
        <option value="">All</option>
        <option value="open"   <?=$state==='open'?'selected':''?>>Open</option>
        <option value="closed" <?=$state==='closed'?'selected':''?>>Closed</option>
      </select></div>
    <div style="flex:1;min-width:180px"><label style="display:block;font-size:.75rem;color:var(--muted);margin-bottom:.2rem">Search</label>
      <input type="text" name="q" class="form-control" value="<?=$h($q)?>" placeholder="Destination, buyer, truck or driver"></div>
    <button class="btn btn-primary">Show</button>
  </form>
</div>

<div class="kpi-grid" style="margin-bottom:1rem">
  <div class="kpi-card"><div class="kpi-label">Truck loads</div><div class="kpi-value"><?=number_format(count($loads))?></div></div>
  <div class="kpi-card"><div class="kpi-label">Bales</div><div class="kpi-value"><?=number_format($t_bales)?></div></div>
  <div class="kpi-card"><div class="kpi-label">Mass</div><div class="kpi-value"><?=number_format($t_mass, 0)?> kg</div></div>
  <div class="kpi-card"><div class="kpi-label">Value</div><div class="kpi-value">$<?=number_format($t_value, 2)?></div></div>
</div>

<div class="card">
  <div class="card-head"><h3>Truck loads <?=$h(date('d M Y', strtotime($from)))?> – <?=$h(date('d M Y', strtotime($to)))?></h3>
    <span class="badge badge-gray"><?=count($loads)?></span></div>
  <?php if ($loads): ?>
  <div class="table-wrap"><table>
    <thead><tr>
      <th>Date</th><th>Destination</th><th>Buyer</th><th>Truck</th><th>Driver</th>
      <th class="text-right">Bales</th><th class="text-right">Mass (kg)</th><th class="text-right">Value</th>
      <th>Status</th><th>Export</th>
    </tr></thead>
    <tbody>
    <?php foreach ($loads as $r):
      $d = date('Y-m-d', strtotime($r['created_at']));
      $x = 'dispatch.php?dest_id=' . (int)$r['id'] . '&date=' . $d . '&export=';
      $empty = (int)$r['bales'] === 0; ?>
      <tr>
        <td class="td-mono" style="white-space:nowrap"><?=$h(date('d M Y H:i', strtotime($r['created_at'])))?></td>
        <td style="font-weight:500"><?=$h($r['destination'])?></td>
        <td><?=$h($r['buyer_name'])?><?php if ($r['buyer_code']): ?> <span class="td-muted">(<?=$h($r['buyer_code'])?>)</span><?php endif; ?></td>
        <td class="td-mono"><?=$h($r['horse_num'])?><?php if ($r['trailer_num']): ?> / <?=$h($r['trailer_num'])?><?php endif; ?></td>
        <td><?=$h(trim($r['driver_name'] . ' ' . $r['driver_surname']))?></td>
        <td class="td-mono text-right"><?=number_format((int)$r['bales'])?></td>
        <td class="td-mono text-right"><?=number_format((float)$r['mass'], 1)?></td>
        <td class="td-mono text-right">$<?=number_format((float)$r['value'], 2)?></td>
        <td><span class="badge <?=$r['open_close'] ? 'badge-green' : 'badge-gray'?>"><?=$r['open_close'] ? 'Open' : 'Closed'?></span></td>
        <td style="white-space:nowrap">
          <?php if ($empty): ?><span class="td-muted" style="font-size:.75rem">no bales</span>
          <?php else: ?>
          <a class="btn btn-ghost btn-sm" target="_blank" href="<?=$h($x . 'pdf')?>">🖨 Note</a>
          <a class="btn btn-ghost btn-sm" href="<?=$h($x . 'csv')?>">⬇ CSV</a>
          <a class="btn btn-ghost btn-sm" href="<?=$h($x . 'tpz')?>" title="TPZ Virtual Warehouse file">⬇ .v</a>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php else: ?>
  <div class="card-body text-center text-muted" style="padding:2.5rem">
    No truck loads in this period<?=$q !== '' || $state !== '' ? ' that match the filter' : ''?>.
    Loads are created on the <a href="dispatch.php">Dispatch</a> page.
  </div>
  <?php endif; ?>
</div>

<?php include "includes/layout_end.php"; ?>
