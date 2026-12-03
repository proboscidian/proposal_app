<?php
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_ui.php';

requireAuth();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_item') {
        $iid  = (int)($_POST['item_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');
        if (!$name) {
            $msg = 'err:Name is required.';
        } else {
            $vals = [
                $name,
                trim($_POST['description'] ?? ''),
                (float)($_POST['unit_price'] ?? 0),
                trim($_POST['unit_label'] ?? 'flat'),
                (float)($_POST['default_qty'] ?? 1),
                $_POST['recur'] ?? 'once',
                isset($_POST['is_optional_default']) ? 1 : 0,
                trim($_POST['category'] ?? ''),
                isset($_POST['active']) ? 1 : 0,
            ];
            if ($iid) {
                q('UPDATE catalog_items SET name=?,description=?,unit_price=?,unit_label=?,default_qty=?,recur=?,is_optional_default=?,category=?,active=? WHERE id=?',
                  [...$vals, $iid]);
            } else {
                q('INSERT INTO catalog_items (name,description,unit_price,unit_label,default_qty,recur,is_optional_default,category,active) VALUES (?,?,?,?,?,?,?,?,?)', $vals);
            }
            $msg = 'ok:Catalog item saved.';
        }
    }

    if ($action === 'delete_item') {
        q('DELETE FROM catalog_items WHERE id=?', [(int)$_POST['item_id']]);
        $msg = 'ok:Item deleted.';
    }
}

$items = rows('SELECT * FROM catalog_items ORDER BY category, name');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Catalog — IWW Proposals</title>
  <?= adminStyles() ?>
</head>
<body>
<?= adminNav('catalog') ?>

<div class="wrap" style="max-width:1000px">
  <div style="display:flex;align-items:center;gap:1rem;margin-bottom:.4rem">
    <h1 style="font-size:1.3rem;flex:1">Products &amp; Services</h1>
    <button class="btn btn-primary" onclick="editItem(null)">+ Add Item</button>
  </div>
  <p style="color:var(--gray);font-size:.84rem;margin-bottom:1.6rem">
    Standard items with default pricing — add them to any proposal's pricing table, then adjust quantity/hours per proposal.
  </p>

  <?php if ($msg): [$kind,$text] = explode(':', $msg, 2); ?>
    <div class="flash flash-<?= $kind ?>"><?= htmlspecialchars($text) ?></div>
  <?php endif; ?>

  <?php if (empty($items)): ?>
    <div style="text-align:center;padding:4rem;color:var(--gray)">No catalog items yet.</div>
  <?php else: ?>
    <div class="card" style="padding:0;overflow-x:auto">
      <table class="data">
        <thead><tr>
          <th>Item</th><th>Category</th><th>Price</th><th>Unit</th><th>Default Qty</th><th>Billing</th><th>Optional?</th><th>Active</th><th></th>
        </tr></thead>
        <tbody>
          <?php foreach ($items as $it): ?>
            <tr style="<?= !$it['active'] ? 'opacity:.45' : '' ?>">
              <td>
                <div style="font-weight:600"><?= htmlspecialchars($it['name']) ?></div>
                <?php if ($it['description']): ?>
                  <div style="font-size:.74rem;color:var(--gray)"><?= htmlspecialchars(mb_substr($it['description'], 0, 80)) ?></div>
                <?php endif; ?>
              </td>
              <td><?= htmlspecialchars($it['category']) ?></td>
              <td style="color:var(--teal);font-weight:700">$<?= number_format((float)$it['unit_price'], 2) ?></td>
              <td><?= htmlspecialchars($it['unit_label']) ?></td>
              <td style="text-align:center"><?= $it['default_qty'] ?></td>
              <td><?= $it['recur'] === 'once' ? 'One-time' : ucfirst($it['recur']) ?></td>
              <td style="text-align:center"><?= $it['is_optional_default'] ? '✓' : '—' ?></td>
              <td style="text-align:center"><?= $it['active'] ? '●' : '○' ?></td>
              <td style="white-space:nowrap">
                <button class="btn btn-ghost btn-sm" onclick='editItem(<?= json_encode($it, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>Edit</button>
                <form method="POST" style="display:inline" onsubmit="return confirm('Delete item?')">
                  <input type="hidden" name="action" value="delete_item">
                  <input type="hidden" name="item_id" value="<?= $it['id'] ?>">
                  <button type="submit" class="btn btn-danger btn-sm">Del</button>
                </form>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<!-- Edit modal -->
<div class="modal-bg" id="edit-modal" onclick="if(event.target===this)this.classList.remove('open')">
  <div class="modal">
    <h2 style="font-size:1.1rem;margin-bottom:1.2rem" id="edit-title">Add Catalog Item</h2>
    <form method="POST">
      <input type="hidden" name="action" value="save_item">
      <input type="hidden" name="item_id" id="i-id" value="0">
      <div class="field"><label>Name *</label><input type="text" name="name" id="i-name" required></div>
      <div class="field"><label>Description</label><textarea name="description" id="i-desc" rows="2"></textarea></div>
      <div style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:0 1rem">
        <div class="field"><label>Standard Price ($)</label><input type="number" name="unit_price" id="i-price" step="0.01" min="0" value="0"></div>
        <div class="field"><label>Unit</label>
          <select name="unit_label" id="i-unit">
            <option value="flat">flat</option><option value="hrs">hrs</option>
            <option value="qty">qty</option><option value="pages">pages</option><option value="mo">mo</option>
          </select></div>
        <div class="field"><label>Default Qty</label><input type="number" name="default_qty" id="i-qty" step="0.5" min="0" value="1"></div>
      </div>
      <div style="display:grid;grid-template-columns:1fr 1fr;gap:0 1rem">
        <div class="field"><label>Billing</label>
          <select name="recur" id="i-recur">
            <option value="once">One-time</option><option value="monthly">Monthly</option><option value="annual">Annual</option>
          </select></div>
        <div class="field"><label>Category</label><input type="text" name="category" id="i-cat" placeholder="e.g. Design, Hosting, SEO"></div>
      </div>
      <div style="display:flex;gap:1.4rem;margin-bottom:1.2rem">
        <label style="display:flex;align-items:center;gap:.45rem;font-size:.84rem;cursor:pointer">
          <input type="checkbox" name="is_optional_default" id="i-opt" style="width:15px;height:15px;accent-color:var(--amber)">
          Optional by default (client can toggle)
        </label>
        <label style="display:flex;align-items:center;gap:.45rem;font-size:.84rem;cursor:pointer">
          <input type="checkbox" name="active" id="i-active" checked style="width:15px;height:15px;accent-color:var(--blue)">
          Active
        </label>
      </div>
      <div style="display:flex;gap:.75rem;justify-content:flex-end">
        <button type="button" class="btn btn-ghost" onclick="document.getElementById('edit-modal').classList.remove('open')">Cancel</button>
        <button type="submit" class="btn btn-primary">Save Item</button>
      </div>
    </form>
  </div>
</div>

<script>
function editItem(it) {
  document.getElementById('edit-title').textContent = it ? 'Edit Catalog Item' : 'Add Catalog Item';
  document.getElementById('i-id').value    = it ? it.id : 0;
  document.getElementById('i-name').value  = it ? it.name : '';
  document.getElementById('i-desc').value  = it ? it.description : '';
  document.getElementById('i-price').value = it ? it.unit_price : 0;
  document.getElementById('i-unit').value  = it ? it.unit_label : 'flat';
  document.getElementById('i-qty').value   = it ? it.default_qty : 1;
  document.getElementById('i-recur').value = it ? it.recur : 'once';
  document.getElementById('i-cat').value   = it ? it.category : '';
  document.getElementById('i-opt').checked    = it ? !!Number(it.is_optional_default) : false;
  document.getElementById('i-active').checked = it ? !!Number(it.active) : true;
  document.getElementById('edit-modal').classList.add('open');
}
</script>
</body></html>
