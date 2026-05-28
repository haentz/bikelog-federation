<?php
declare(strict_types=1);

require __DIR__ . '/../lib/session.php';
bridge_session_start();

if (current_user_id() !== null) {
    header('Location: /dashboard.php');
    exit;
}
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>Bikelog Federation Bridge</title>
    <style>
        body { font-family: system-ui, sans-serif; max-width: 480px; margin: 4rem auto; padding: 0 1rem; line-height: 1.5; color: #1f2937; }
        h1 { font-size: 1.5rem; margin-bottom: 0.5rem; }
        p { color: #4b5563; }
        a.btn { display: inline-block; margin-top: 1rem; padding: 0.6rem 1rem; background: #2563eb; color: #fff; text-decoration: none; border-radius: 4px; }
        a.btn:hover { background: #1d4ed8; }
    </style>
</head>
<body>
    <h1>Bikelog Federation Bridge</h1>
    <p>Cross-post your Bikelog rides to your fediverse account.</p>
    <p><a class="btn" href="/oauth/bikelog/start.php">Sign in with Bikelog</a></p>
</body>
</html>
