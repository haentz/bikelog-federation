<?php
declare(strict_types=1);

require __DIR__ . '/../lib/session.php';
require __DIR__ . '/../lib/db.php';

$userId = require_signed_in();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

// Soft-disconnect: keep the row + token row history, but mark inactive.
// We don't revoke the token on the instance — the user can do that from
// their instance's "Authorized apps" page if they want to invalidate it.
$stmt = db()->prepare(
    'UPDATE fediverse_accounts
        SET is_active = false,
            disconnected_at = now(),
            updated_at = now()
      WHERE user_id = ? AND is_active = true'
);
$stmt->execute([$userId]);

header('Location: /dashboard.php');
exit;
