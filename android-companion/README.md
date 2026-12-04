# Student Finance Android Companion

This isolated Android application is the native companion for notification capture. The Laravel application remains the system of record.

## Current scope

- Android `NotificationListenerService` with explicit user-granted notification access.
- User-selectable source apps (initially Safaricom M-PESA and Google Messages).
- Local M-PESA receipt parsing and normalized draft storage.
- Receipt-code deduplication on-device.
- A basic screen to pause capture and discard local drafts.
- No network client, account sign-in, backend sync, SMS permission, or automatic ledger writes.

## Build

Requirements: Android Studio with JDK 17 and Android SDK 35.

Open this directory as an Android Studio project and run the `app` configuration. The Gradle wrapper is not committed yet; use Android Studio's Gradle integration or generate a wrapper locally before command-line builds.

## User setup

1. Install the app on an Android device.
2. Select only the financial source apps to monitor.
3. Open Android's Notification Access settings and explicitly enable Student Finance Capture.
4. Return to the app and start capture.
5. Review locally stored drafts. They are not imported into the Laravel ledger.

## Privacy and safety

- Notification content is transient input to the parser; raw title/body text is never logged, persisted, or transmitted.
- Only receipt code, amount, direction, source package and capture time are persisted locally.
- Capture is off by default and can be paused.
- Only selected package names are processed.
- This prototype does not request `READ_SMS` or `RECEIVE_SMS`.
- Notification access is sensitive. It is not a Google Play policy workaround. Before public release, complete current Play policy, prominent disclosure, consent, data safety and privacy-policy reviews.
- Android notifications may be missing, truncated, disabled, delayed or formatted differently. This is best-effort capture, not a bank-grade feed.
- Reversals and balance-only notifications are intentionally rejected. The parser is not yet comprehensive for transfers or all bank formats.

## Next steps

1. Validate actual M-PESA notification formats on supported devices.
2. Add explicit draft detail, edit and confirm/discard actions.
3. Add a reviewed, authenticated normalized-draft API contract to Laravel; never transmit raw notifications.
4. Add integration tests and an Android CI build before release.
5. Move this directory into its own GitHub repository when repository creation is available.
