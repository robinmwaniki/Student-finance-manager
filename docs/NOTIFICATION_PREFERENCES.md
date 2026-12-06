# Notification delivery preferences

## In-app notifications

In-app notifications remain enabled and are the reliable default. Disabling email delivery never suppresses, delays or changes the in-app notification record. Existing notification history and read/unread actions are unchanged.

## Optional email delivery

Email delivery is opt-in by category: bill reminders, budget alerts, recurring processing and account/security notices. Preferences are stored on the authenticated user's account and cannot be read or changed by another account.

Email is only queued for an active account with a verified email address, an enabled category preference, and a configured mail transport. The default `log` and `array` mailers and the placeholder sender address are treated as unconfigured. When email is unavailable, the in-app notification is still created normally.

Outbound email is processed by a queued job, not during the financial write. The job is unique per notification, and a database delivery record with a unique notification/channel key prevents a completed email from being sent again by a repeated job. Provider errors are retried by the queue worker; they do not roll back the financial operation.

## Configuration and operations

Set a real `MAIL_MAILER`, sender address and the required transport settings in the deployment environment. Keep credentials in deployment secrets; never commit them to the repository. Run a queue worker for the configured queue connection, for example:

```sh
php artisan queue:work --tries=3
```

If mail is not configured or no queue worker is running, in-app notifications continue to work. Email delivery is best-effort and may be delayed until the queue worker processes the job. Do not enable email delivery until the sender and transport have been verified in the target environment.


## Optional in-app sound effects

Sound effects are opt-in and default to off. The preference is stored in the existing per-user `notification_preferences` JSON column under `sound_effects.enabled`; saving it preserves the user's email-delivery settings. No migration or third-party audio package is required.

The authenticated layout loads `public/finance-sound-effects.js`. The player synthesizes brief tones with the Web Audio API, so the application does not ship copyrighted audio files or make network requests for sound assets. It never blocks a financial action and gracefully does nothing when Web Audio is unavailable, the preference is disabled, or the browser has not granted audio playback after a user gesture.

Supported event keys:

- `income_saved` and `expense_saved`: short positive confirmation.
- `budget_threshold`: attention tone for a budget warning.
- `budget_exceeded`: distinct lower warning tone.
- `savings_goal_reached`: positive completion chime.
- `sync_complete`: brief sync confirmation.
- `operation_failed`: short error tone.

Client-side flows can emit an event after a successful operation with:

```js
window.dispatchEvent(new CustomEvent('finance:sound', {
    detail: { event: 'income_saved' }
}));
```

Or call `window.financeSoundEffects.play('income_saved')` directly. Event IDs are deduplicated briefly, and concurrent tones are suppressed to prevent repeated or overlapping playback. The Settings preview button provides a user-initiated test sound. Visual and screen-reader status feedback remains the primary notification channel.
