<!doctype html>
<html lang="en">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Account notification</title></head>
<body style="font-family:Arial,sans-serif;color:#172033;line-height:1.6;margin:0;padding:24px;background:#f5f7fb">
    <main style="max-width:560px;margin:0 auto;background:#fff;padding:28px;border-radius:12px">
        <h1 style="font-size:20px;margin:0 0 16px">Student Finance Manager</h1>
        <p style="font-size:12px;color:#64748b;text-transform:uppercase">{{ str_replace('_', ' ', $notificationType) }}</p>
        <p>{{ $message }}</p>
        <p style="font-size:12px;color:#64748b">This email was sent because email notifications are enabled for this category in your account settings. In-app notifications remain available in your account.</p>
    </main>
</body>
</html>
