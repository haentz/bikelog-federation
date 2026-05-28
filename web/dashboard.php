<?php
declare(strict_types=1);

require __DIR__ . '/../lib/session.php';
require_signed_in();

$username = htmlspecialchars((string) ($_SESSION['username'] ?? ''));
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Bridge Dashboard</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 640px; margin: 4rem auto; padding: 0 1rem; line-height: 1.5; color: #1f2937; }
        h1 { font-size: 1.5rem; }
        .card { padding: 1rem; background: #f3f4f6; border-radius: 6px; margin: 1rem 0; }
        .ok { color: #047857; font-weight: 500; }
        .pending { color: #92400e; }
        a { color: #2563eb; }
    </style>
</head>
<body>
    <h1>Signed in as <?= $username ?></h1>
    <div class="card">
        <p class="ok">Bikelog connected.</p>
        <p class="pending">Mastodon: not yet connected (next step).</p>
    </div>
    <p><a href="/logout.php">Sign out</a></p>
</body>
</html>
