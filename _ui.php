<?php
/**
 * IWW Proposals — shared admin UI helpers (styles + nav bar)
 */

function adminStyles(): string {
    return <<<'CSS'
  <style>
    *,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
    :root{--bg:#0a0d14;--card:#111827;--card2:#0f172a;--border:#1e293b;
          --blue:#3b82f6;--teal:#06c4b0;--coral:#f97316;--amber:#f5c842;
          --green:#22c55e;--gray:#6b7280;--light:#e2e8f0;--white:#fff;
          --font:'Segoe UI',system-ui,sans-serif}
    body{background:var(--bg);color:var(--white);font-family:var(--font);font-size:.93rem;line-height:1.5}
    nav.admin-nav{background:var(--card);border-bottom:1px solid var(--border);padding:.7rem 1.5rem;
        display:flex;align-items:center;gap:1.4rem;position:sticky;top:0;z-index:100;flex-wrap:wrap}
    .nav-brand{font-weight:800;font-size:.95rem;color:var(--white);text-decoration:none;margin-right:.5rem}
    .nav-brand span{color:var(--blue)}
    .nav-tabs{display:flex;gap:.2rem;flex:1;flex-wrap:wrap}
    .nav-tab{color:var(--gray);text-decoration:none;font-size:.82rem;font-weight:600;
             padding:.4rem .8rem;border-radius:6px;transition:color .15s,background .15s}
    .nav-tab:hover{color:var(--light);background:rgba(255,255,255,.04)}
    .nav-tab.active{color:var(--blue);background:rgba(59,130,246,.1)}
    .nav-user{font-size:.78rem;color:var(--gray)}
    .nav-user a{color:var(--gray);text-decoration:none;margin-left:.8rem}
    .nav-user a:hover{color:var(--white)}
    .wrap{max-width:1200px;margin:0 auto;padding:2rem}
    .card{background:var(--card);border:1px solid var(--border);border-radius:12px;padding:1.5rem}
    .btn{display:inline-flex;align-items:center;gap:.4rem;padding:.5rem 1rem;
         border-radius:7px;font-size:.82rem;font-weight:600;cursor:pointer;
         border:none;text-decoration:none;transition:opacity .15s;line-height:1.4}
    .btn-primary{background:var(--blue);color:#fff}.btn-primary:hover{opacity:.88}
    .btn-teal{background:var(--teal);color:#0a0d14}.btn-teal:hover{opacity:.88}
    .btn-ghost{background:transparent;color:var(--gray);border:1px solid var(--border)}
    .btn-ghost:hover{color:var(--white);border-color:var(--gray)}
    .btn-danger{background:rgba(239,68,68,.12);color:#ef4444;border:1px solid rgba(239,68,68,.2)}
    .btn-danger:hover{background:rgba(239,68,68,.22)}
    .btn-sm{padding:.3rem .7rem;font-size:.75rem}
    .field{margin-bottom:1.1rem}
    .field label{display:block;font-size:.72rem;font-weight:700;text-transform:uppercase;
                 letter-spacing:.09em;color:var(--teal);margin-bottom:.35rem}
    .field input,.field textarea,.field select{
      width:100%;padding:.6rem .85rem;background:var(--bg);border:1px solid var(--border);
      border-radius:7px;color:var(--white);font-size:.9rem;font-family:var(--font);resize:vertical}
    .field input:focus,.field textarea:focus,.field select:focus{outline:none;border-color:var(--blue)}
    .field-hint{font-size:.72rem;color:var(--gray);margin-top:.3rem}
    table.data{width:100%;border-collapse:collapse;font-size:.84rem}
    table.data th{text-align:left;padding:.5rem .7rem;font-size:.68rem;font-weight:700;
                  text-transform:uppercase;letter-spacing:.09em;color:var(--gray);
                  border-bottom:1px solid var(--border)}
    table.data td{padding:.55rem .7rem;border-bottom:1px solid rgba(30,41,59,.5);vertical-align:middle}
    table.data tr:hover td{background:rgba(15,23,42,.4)}
    .flash{padding:.7rem 1rem;border-radius:8px;margin-bottom:1.2rem;font-size:.85rem}
    .flash-ok{background:rgba(34,197,94,.12);color:#22c55e;border:1px solid rgba(34,197,94,.25)}
    .flash-err{background:rgba(239,68,68,.12);color:#ef4444;border:1px solid rgba(239,68,68,.25)}
    .modal-bg{display:none;position:fixed;inset:0;background:rgba(0,0,0,.72);
              z-index:300;align-items:center;justify-content:center}
    .modal-bg.open{display:flex}
    .modal{background:var(--card);border:1px solid var(--border);border-radius:14px;
           padding:2rem;width:520px;max-width:95vw;max-height:88vh;overflow-y:auto}
  </style>
CSS;
}

function adminNav(string $active = ''): string {
    $user  = currentUser();
    $name  = htmlspecialchars($user['name'] ?: 'User');
    $admin = isAdmin();

    $tabs = [
        'dashboard' => ['index.php',    'Proposals'],
        'clients'   => ['clients.php',  'Clients'],
        'library'   => ['library.php',  'Library'],
        'catalog'   => ['catalog.php',  'Catalog'],
    ];
    if ($admin) {
        $tabs['users']    = ['users.php',    'Users'];
        $tabs['settings'] = ['settings.php', 'Settings'];
    }

    $html = '<nav class="admin-nav">';
    $html .= '<a href="index.php" class="nav-brand">IWW <span>Proposals</span></a>';
    $html .= '<div class="nav-tabs">';
    foreach ($tabs as $key => [$url, $label]) {
        $cls = $key === $active ? 'nav-tab active' : 'nav-tab';
        $html .= "<a href=\"$url\" class=\"$cls\">$label</a>";
    }
    $html .= '</div>';
    $html .= "<div class=\"nav-user\">$name<a href=\"index.php?logout=1\">Sign out</a></div>";
    $html .= '</nav>';
    return $html;
}
