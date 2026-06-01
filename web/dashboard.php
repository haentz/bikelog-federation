<?php
declare(strict_types=1);

require __DIR__ . '/../lib/session.php';
require __DIR__ . '/../lib/db.php';
$userId = require_signed_in();

$username = htmlspecialchars((string) ($_SESSION['username'] ?? ''));

$stmt = db()->prepare(
    'SELECT fa.remote_username, fa.timezone, fi.instance_url
     FROM fediverse_accounts fa
     JOIN fediverse_instances fi ON fi.id = fa.instance_id
     WHERE fa.user_id = ? AND fa.is_active = true
     ORDER BY fa.created_at DESC
     LIMIT 1'
);
$stmt->execute([$userId]);
$account = $stmt->fetch();

$accountHandle = null;
$displayTz = null;
if ($account) {
    $host = parse_url((string) $account['instance_url'], PHP_URL_HOST);
    $accountHandle = '@' . $account['remote_username'] . '@' . $host;
    $displayTz = $account['timezone'] !== null ? (string) $account['timezone'] : null;
}

$stmt = db()->prepare(
    'SELECT wd.received_at, wd.bikelog_ride_id, wd.status, wd.detail,
            ph.remote_status_url
     FROM webhook_deliveries wd
     JOIN users u ON u.bikelog_user_id = wd.bikelog_user_id
     LEFT JOIN post_history ph
        ON ph.user_id = u.id AND ph.bikelog_ride_id = wd.bikelog_ride_id
     WHERE u.id = ?
     ORDER BY wd.received_at DESC
     LIMIT 25'
);
$stmt->execute([$userId]);
$activity = $stmt->fetchAll();

try {
    $tz = $displayTz !== null && $displayTz !== ''
        ? new DateTimeZone($displayTz)
        : new DateTimeZone('UTC');
} catch (Throwable) {
    $tz = new DateTimeZone('UTC');
}
$fmt = static function (string $ts) use ($tz): string {
    $dt = (new DateTimeImmutable($ts))->setTimezone($tz);
    return $dt->format('M j, H:i');
};
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Bridge Dashboard</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 720px; margin: 4rem auto; padding: 0 1rem; line-height: 1.5; color: #1f2937; }
        h1 { font-size: 1.5rem; }
        h2 { font-size: 1.1rem; margin: 0 0 0.5rem 0; }
        .card { padding: 1rem; background: #f3f4f6; border-radius: 6px; margin: 1rem 0; }
        .ok { color: #047857; font-weight: 500; }
        .pending { color: #92400e; }
        a { color: #2563eb; }
        form.inline { margin-top: 0.75rem; display: flex; gap: 0.5rem; }
        input[type=text] { flex: 1; padding: 0.4rem 0.6rem; border: 1px solid #d1d5db; border-radius: 4px; font: inherit; }
        button { padding: 0.4rem 0.8rem; background: #2563eb; color: white; border: 0; border-radius: 4px; cursor: pointer; font: inherit; }
        button.secondary { background: #9ca3af; }
        table { width: 100%; border-collapse: collapse; font-size: 0.92rem; }
        th, td { text-align: left; padding: 0.35rem 0.5rem; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
        th { font-weight: 600; color: #374151; }
        tr:last-child td { border-bottom: 0; }
        .badge { display: inline-block; padding: 0.05rem 0.45rem; border-radius: 999px; font-size: 0.78rem; font-weight: 600; }
        .badge-ok      { background: #d1fae5; color: #065f46; }
        .badge-skipped { background: #e5e7eb; color: #374151; }
        .badge-error   { background: #fee2e2; color: #991b1b; }
        .muted { color: #6b7280; }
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

    <div class="card">
        <h2>Recent ride deliveries</h2>
        <?php if (!$activity): ?>
            <p class="muted">Nothing yet — create a ride in Bikelog and it will show up here.</p>
        <?php else: ?>
            <table>
                <thead>
                    <tr>
                        <th>When</th>
                        <th>Ride</th>
                        <th>Status</th>
                        <th>Outcome</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($activity as $row):
                        $status = (string) $row['status'];
                        $badgeClass = match ($status) {
                            'processed' => 'badge-ok',
                            'skipped'   => 'badge-skipped',
                            default     => 'badge-error',
                        };
                    ?>
                        <tr>
                            <td class="muted"><?= htmlspecialchars($fmt((string) $row['received_at'])) ?></td>
                            <td>#<?= (int) $row['bikelog_ride_id'] ?></td>
                            <td><span class="badge <?= $badgeClass ?>"><?= htmlspecialchars($status) ?></span></td>
                            <td>
                                <?php if ($status === 'processed' && $row['remote_status_url']): ?>
                                    <a href="<?= htmlspecialchars((string) $row['remote_status_url']) ?>" target="_blank" rel="noopener noreferrer">View post</a>
                                <?php elseif ($row['detail']): ?>
                                    <span class="muted"><?= htmlspecialchars((string) $row['detail']) ?></span>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </div>

    <p><a href="/logout.php">Sign out</a></p>
</body>
</html>
