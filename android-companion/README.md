# Student Finance Android Companion

This isolated Android application is the native companion for local M-PESA notification capture and user-initiated historical SMS import. The Laravel application remains the system of record.

## Current scope

- Android `NotificationListenerService` with explicit user-granted notification access.
- User-selectable notification source apps (initially Safaricom M-PESA and Google Messages).
- User-initiated historical inbox scan, capped at the latest 200 SMS messages.
- Runtime `READ_SMS` permission request shown only after the user starts inbox import.
- Strict local parsing of supported M-PESA confirmations; receipt-code deduplication across existing local drafts.
- Paste-based import fallback when SMS permission is denied or unavailable.
- A basic screen to pause notification capture and discard local drafts.
- No `RECEIVE_SMS`, no background/new-message monitoring, no network client, no account sign-in, and no automatic ledger writes.

## SMS import behavior

The inbox scan reads only the Android SMS Inbox, newest first, and stops after 200 messages or cancellation. The parser currently supports dated, successful M-PESA received and outgoing payment confirmations with a receipt reference and KES amount. It rejects malformed messages, missing dates, reversals, balance-only alerts, Fuliza messages and unsupported message types. Transfer classification, full draft editing, and authenticated Laravel ledger confirmation are not implemented in this prototype.

Raw SMS bodies are transient parser input only. The app stores normalized receipt, amount, direction, source marker and transaction timestamp in local draft storage. It does not upload message bodies or scan other inbox folders. Do not treat local drafts as ledger records.

## Build

Requirements: Android Studio with JDK 17 and Android SDK 35.

Open this directory as an Android Studio project and run the `app` configuration. The Gradle wrapper is not committed yet; use Android Studio's Gradle integration or generate a wrapper locally before command-line builds.

## User setup

1. Install the app on an Android device.
2. For notifications, select only the financial source apps to monitor, enable Android Notification Access, then start capture.
3. For historical SMS, tap **Import latest 200 inbox messages** and review the permission disclosure before granting access.
4. If permission is denied, paste complete M-PESA confirmation messages into the fallback field.
5. Review locally stored drafts and discard any unwanted drafts. They are not imported into the Laravel ledger.

## Privacy, permissions and release constraints

- `READ_SMS` is requested at runtime only when the user explicitly starts historical import. The app does not request `RECEIVE_SMS` and does not monitor incoming SMS in the background.
- SMS content is transient input to local parsing; raw bodies are never logged, persisted or transmitted.
- Notification capture is off by default and can be paused. Only selected notification package names are processed.
- SMS and notification access are sensitive permissions. This implementation is not a guarantee of Google Play approval. Google Play restricts SMS permissions; verify current eligibility, default-handler/exception requirements, declarations, prominent disclosure, consent, data-safety details and privacy-policy requirements before any Play submission. If the app is not eligible, distribute through an appropriate permitted channel or use paste-based import.
- Android notifications and SMS formats may vary by device and sender. Validate supported M-PESA formats on physical devices before release.
- No M-PESA PIN, bank password or card security code is requested.

## Remaining work

1. Validate actual M-PESA SMS formats and permission behavior on supported physical devices.
2. Add full draft detail, edit, confirm and per-item discard actions.
3. Add a reviewed, authenticated normalized-draft API contract to Laravel; never transmit raw SMS or notification text.
4. Extend tests for device/provider behavior, permission denial/revocation and import cancellation.
5. Move this directory into its own GitHub repository when repository creation is available.
