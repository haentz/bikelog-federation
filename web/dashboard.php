<?php
declare(strict_types=1);

require __DIR__ . '/../lib/session.php';
require __DIR__ . '/../lib/db.php';
$userId = require_signed_in();

$username = htmlspecialchars((string) ($_SESSION['username'] ?? ''));

$stmt = db()->prepare(
    'SELECT fa.remote_username, fi.instance_url
     FROM fediverse_accounts fa
     JOIN fediverse_instances fi ON fi.id = fa.instance_id
     WHERE fa.user_id = ? AND fa.is_active = true
     ORDER BY fa.created_at DESC
     LIMIT 1'
);
$stmt->execute([$userId]);
$account = $stmt->fetch();

$accountHandle = null;
if ($account) {
    $host = parse_url((string) $account['instance_url'], PHP_URL_HOST);
    $accountHandle = '@' . $account['remote_username'] . '@' . $host;
}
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
        form.inline { margin-top: 0.75rem; display: flex; gap: 0.5rem; }
        input[type=text] { flex: 1; padding: 0.4rem 0.6rem; border: 1px solid #d1d5db; border-radius: 4px; font: inherit; }
        button { padding: 0.4rem 0.8rem; background: #2563eb; color: white; border: 0; border-radius: 4px; cursor: pointer; font: inherit; }
        button.secondary { background: #9ca3af; }
    </style>
</head>
<body>
    <h1>Signed in as <?= $username ?></h1>
    <div class="card">
        <p class="ok">Bikelog connected.</p>
        <?php if ($accountHandle !== null): ?>
            <p class="ok">Mastodon connected as <?= htmlspecialchars($accountHandle) ?>.</p>
            <form class="inline" method="post" action="/disconnect_mastodon.php">
                <button class="secondary" type="submit">Disconnect Mastodon</button>
            </form>
        <?php else: ?>
            <p class="pending">Mastodon: not yet connected.</p>
            <form class="inline" method="post" action="/oauth/mastodon/start.php">
                <input type="text" name="instance" placeholder="mastodon.social" autofocus required>
                <button type="submit">Connect Mastodon</button>
            </form>
        <?php endif; ?>
    </div>
    <p><a href="/logout.php">Sign out</a></p>
</body>
</html>
