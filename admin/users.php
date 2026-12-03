<?php
require_once dirname(__DIR__) . '/_auth.php';
require_once dirname(__DIR__) . '/_db.php';
require_once dirname(__DIR__) . '/_ui.php';

requireAdmin();

$msg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'create_user') {
        $email = trim($_POST['email'] ?? '');
        $name  = trim($_POST['name'] ?? '');
        $pw    = $_POST['password'] ?? '';
        if ($email && $name && strlen($pw) >= 6) {
            if (row('SELECT id FROM users WHERE email=?', [$email])) {
                $msg = 'err:A user with that email already exists.';
            } else {
                q('INSERT INTO users (name,email,password_hash,role,phone) VALUES (?,?,?,?,?)',
                  [$name, $email, password_hash($pw, PASSWORD_DEFAULT),
                   $_POST['role'] === 'admin' ? 'admin' : 'creator', trim($_POST['phone'] ?? '')]);
                $msg = 'ok:User created.';
            }
        } else {
            $msg = 'err:Name, email, and a password of 6+ characters are required.';
        }
    }

    if ($action === 'update_user') {
        $uid = (int)$_POST['user_id'];
        $u = row('SELECT * FROM users WHERE id=?', [$uid]);
        if ($u) {
            q('UPDATE users SET name=?, role=?, phone=?, active=? WHERE id=?',
              [trim($_POST['name'] ?? $u['name']),
               $_POST['role'] === 'admin' ? 'admin' : 'creator',
               trim($_POST['phone'] ?? ''),
               isset($_POST['active']) ? 1 : 0,
               $uid]);
            if (!empty($_POST['password']) && strlen($_POST['password']) >= 6) {
                q('UPDATE users SET password_hash=? WHERE id=?',
                  [password_hash($_POST['password'], PASSWORD_DEFAULT), $uid]);
            }
            $msg = 'ok:User updated.';
        }
    }

    if ($action === 'delete_user') {
        $uid = (int)$_POST['user_id'];
        if ($uid === currentUserId()) {
            $msg = 'err:You cannot delete your own account.';
        } else {
            q('DELETE FROM users WHERE id=?', [$uid]);
            $msg = 'ok:User deleted.';
        }
    }
}

$users = rows('SELECT * FROM users ORDER BY created_at');
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <title>Users — IWW Proposals</title>
  <?= adminStyles() ?>
</head>
<body>
<?= adminNav('users') ?>

<div class="wrap" style="max-width:860px">
  <h1 style="font-size:1.3rem;margin-bottom:.3rem">Users</h1>
  <p style="color:var(--gray);font-size:.84rem;margin-bottom:1.6rem">Manage who can sign in and create proposals.</p>

  <?php if ($msg):
    [$kind, $text] = explode(':', $msg, 2); ?>
    <div style="padding:.7rem 1rem;border-radius:8px;margin-bottom:1.2rem;font-size:.85rem;
                background:<?= $kind==='ok'?'rgba(34,197,94,.12)':'rgba(239,68,68,.12)' ?>;
                color:<?= $kind==='ok'?'#22c55e':'#ef4444' ?>;
                border:1px solid <?= $kind==='ok'?'rgba(34,197,94,.25)':'rgba(239,68,68,.25)' ?>">
      <?= htmlspecialchars($text) ?>
    </div>
  <?php endif; ?>

  <!-- User list -->
  <?php foreach ($users as $u): ?>
    <div class="card" style="margin-bottom:1rem">
      <form method="POST" style="display:grid;grid-template-columns:1fr 1fr;gap:.9rem 1.2rem">
        <input type="hidden" name="action" value="update_user">
        <input type="hidden" name="user_id" value="<?= $u['id'] ?>">
        <div class="field" style="margin:0">
          <label>Name</label>
          <input type="text" name="name" value="<?= htmlspecialchars($u['name']) ?>">
        </div>
        <div class="field" style="margin:0">
          <label>Email (login)</label>
          <input type="email" value="<?= htmlspecialchars($u['email']) ?>" disabled style="opacity:.6">
        </div>
        <div class="field" style="margin:0">
          <label>Role</label>
          <select name="role">
            <option value="creator" <?= $u['role']!=='admin'?'selected':'' ?>>Creator</option>
            <option value="admin"   <?= $u['role']==='admin'?'selected':'' ?>>Admin</option>
          </select>
        </div>
        <div class="field" style="margin:0">
          <label>Phone</label>
          <input type="text" name="phone" value="<?= htmlspecialchars($u['phone']) ?>">
        </div>
        <div class="field" style="margin:0">
          <label>New Password (blank = keep)</label>
          <input type="password" name="password" placeholder="••••••">
        </div>
        <div style="display:flex;align-items:flex-end;gap:1rem">
          <label style="display:flex;align-items:center;gap:.45rem;font-size:.83rem;color:var(--light);cursor:pointer">
            <input type="checkbox" name="active" <?= $u['active']?'checked':'' ?> style="width:16px;height:16px;accent-color:var(--blue)"> Active
          </label>
        </div>
        <div style="grid-column:1/-1;display:flex;gap:.75rem;align-items:center">
          <button type="submit" class="btn btn-primary btn-sm">Save</button>
          <?php if ($u['id'] !== currentUserId()): ?>
            <button type="submit" name="action" value="delete_user" class="btn btn-danger btn-sm"
                    onclick="return confirm('Delete user <?= htmlspecialchars($u['email']) ?>?')">Delete</button>
          <?php else: ?>
            <span style="font-size:.72rem;color:var(--gray)">(you)</span>
          <?php endif; ?>
          <span style="font-size:.72rem;color:var(--gray);margin-left:auto">
            Added <?= date('M j, Y', strtotime($u['created_at'])) ?>
          </span>
        </div>
      </form>
    </div>
  <?php endforeach; ?>

  <!-- Add user -->
  <div class="card" style="margin-top:2rem">
    <div style="font-size:.75rem;font-weight:700;text-transform:uppercase;letter-spacing:.11em;color:var(--teal);margin-bottom:1.1rem">+ Add User</div>
    <form method="POST" style="display:grid;grid-template-columns:1fr 1fr;gap:.9rem 1.2rem">
      <input type="hidden" name="action" value="create_user">
      <div class="field" style="margin:0"><label>Name *</label><input type="text" name="name" required></div>
      <div class="field" style="margin:0"><label>Email *</label><input type="email" name="email" required></div>
      <div class="field" style="margin:0"><label>Password * (6+ chars)</label><input type="password" name="password" required minlength="6"></div>
      <div class="field" style="margin:0"><label>Role</label>
        <select name="role"><option value="creator">Creator</option><option value="admin">Admin</option></select>
      </div>
      <div class="field" style="margin:0"><label>Phone</label><input type="text" name="phone"></div>
      <div style="display:flex;align-items:flex-end">
        <button type="submit" class="btn btn-primary">Create User →</button>
      </div>
    </form>
  </div>
</div>
</body></html>
