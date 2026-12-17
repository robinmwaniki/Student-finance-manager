# Notification delivery preferences

## In-app notifications

In-app notifications remain enabled and are the reliable default. Disabling email delivery never suppresses, delays or changes the in-app notification record. Existing notification history and read/unread actions are unchanged.

## Optional email delivery

Email delivery is opt-in by category: bill reminders, budget alerts, recurring processing and account/security notices. Preferences are stored on the authenticated user's account and cannot be read or changed by another account.

Email is only queued for an active account with a verified email address, an enabled category preference, and a configured mail transport. The default `log` and `array` mailers and the placeholder sender address are treated as unconfigured. When email is unavailable, the in-app notification is still created normally.

Outbound email is processed by a queued job, not during the financial write. The job is unique per notification, and a database delivery record with a unique notification/channel key prevents a completed email from being sent again by a repeated job. Provider errors are retried by the queue worker; they do not roll back the financial operation.

## Gmail SMTP setup

Gmail can deliver these notification emails through its standard SMTP service; no WhatsApp provider or third-party messaging API is required.

1. Enable 2-Step Verification on the Google account that will send application email.
2. Create a Google **App Password** for the application. Use the generated app password, not the normal Google account password. App Passwords may be unavailable for some managed or protected Google accounts.
3. In the deployment environment, configure the following values:

| Variable | Value |
| --- | --- |
| `MAIL_MAILER` | `smtp` |
| `MAIL_SCHEME` | `smtp` |
| `MAIL_HOST` | `smtp.gmail.com` |
| `MAIL_PORT` | `587` |
| `MAIL_USERNAME` | Full Gmail address used to send |
| `MAIL_PASSWORD` | Google App Password |
| `MAIL_FROM_ADDRESS` | Same Gmail address as `MAIL_USERNAME` |
| `MAIL_FROM_NAME` | `Student Finance Manager` |

Keep the app password only in the hosting provider's secret/environment-variable settings. Never commit it, paste it into an issue or PR, or expose it to the browser. Keep `.env.example` placeholders empty; the local default remains `MAIL_MAILER=log` so local development does not send real email accidentally.

After configuring SMTP, deploy/restart the web service and queue worker so both load the same mail settings. Send a test notification to a verified address and confirm delivery in the sender's Gmail **Sent** folder and the recipient inbox. If Google rejects authentication, regenerate the App Password and verify that 2-Step Verification and account policies allow SMTP access. Do not fall back to a personal account password.

## Configuration and operations

Set a real `MAIL_MAILER`, sender address and the required transport settings in the deployment environment. Keep credentials in deployment secrets; never commit them to the repository. Run a queue worker for the configured queue connection, for example:

```sh
php artisan queue:work --tries=3
```

If mail is not configured or no queue worker is running, in-app notifications continue to work. Email delivery is best-effort and may be delayed until the queue worker processes the job. Do not enable email delivery until the sender and transport have been verified in the target environment.
