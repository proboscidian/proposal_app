<?php
/**
 * IWW Proposals — multi-user authentication
 * Include at the top of every admin page, then call requireAuth().
 * Access current user via currentUser(), currentUserId(), isAdmin().
 */
if (session_status() === PHP_SESSION_NONE) session_start();

require_once __DIR__ . '/_db.php';

define('AUTH_SESSION_KEY', 'iww_proposals_user');

function requireAuth(): void {
    if (!empty($_SESSION[AUTH_SESSION_KEY]['id'])) return;

    // Handle login POST (email + password, with legacy pw-only fallback)
    if (isset($_POST['pw'])) {
        $email = trim($_POST['email'] ?? '');
        $pw    = $_POST['pw'];

        $user = null;
        if ($email) {
            $user = row('SELECT * FROM users WHERE email=? AND active=1', [$email]);
        } else {
            // Legacy single-password login: match against sole admin
            $user = row('SELECT * FROM users WHERE role="admin" AND active=1 ORDER BY id LIMIT 1');
        }

        if ($user && password_verify($pw, $user['password_hash'])) {
            $_SESSION[AUTH_SESSION_KEY] = [
                'id'    => (int)$user['id'],
                'name'  => $user['name'],
                'email' => $user['email'],
                'role'  => $user['role'],
            ];
            header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
            exit;
        }
        loginPage('Invalid email or password.');
    }

    loginPage();
}

function requireAdmin(): void {
    requireAuth();
    if (!isAdmin()) {
        http_response_code(403);
        die('<h2 style="font-family:sans-serif;color:#ef4444;padding:3rem;text-align:center">403 — Admin access required</h2>');
    }
}

function currentUser(): array {
    return $_SESSION[AUTH_SESSION_KEY] ?? ['id'=>0,'name'=>'','email'=>'','role'=>''];
}

function currentUserId(): int {
    return (int)(currentUser()['id'] ?? 0);
}

function isAdmin(): bool {
    return (currentUser()['role'] ?? '') === 'admin';
}

function logout(): void {
    unset($_SESSION[AUTH_SESSION_KEY]);
    session_destroy();
}

function loginPage(string $error = ''): never {
    $err = $error ? '<p class="err">' . htmlspecialchars($error) . '</p>' : '';
    echo <<<HTML
    <!DOCTYPE html><html lang="en"><head>
    <meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1">
    <title>IWW Proposals — Sign In</title>
    <style>
      *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
      body{background:#0a0d14;color:#fff;font-family:'Segoe UI',system-ui,sans-serif;
           display:flex;align-items:center;justify-content:center;min-height:100vh}
      .card{background:#111827;border:1px solid #1e293b;border-radius:14px;
            padding:2.5rem 2rem;width:340px;text-align:center}
      .logo{font-size:.72rem;letter-spacing:.15em;text-transform:uppercase;
            color:#3b82f6;margin-bottom:1.5rem}
      h1{font-size:1.4rem;margin-bottom:.4rem}
      p{font-size:.85rem;color:#6b7280;margin-bottom:1.8rem}
      input{width:100%;padding:.75rem 1rem;border-radius:8px;border:1px solid #1e293b;
            background:#0a0d14;color:#fff;font-size:1rem;margin-bottom:1rem}
      button{width:100%;padding:.75rem;border-radius:8px;background:#3b82f6;
             color:#fff;font-weight:700;font-size:1rem;border:none;cursor:pointer}
      button:hover{background:#2563eb}
      .err{color:#f97316;font-size:.82rem;margin-bottom:.8rem}
    </style></head><body>
    <div class="card">
      <div class="logo">⚙ Industrial Web Works</div>
      <h1>Proposals Admin</h1>
      <p>Sign in to manage proposals</p>
      $err
      <form method="POST">
        <input type="email" name="email" placeholder="Email" autofocus>
        <input type="password" name="pw" placeholder="Password">
        <button type="submit">Sign In →</button>
      </form>
    </div></body></html>
    HTML;
    exit;
}
