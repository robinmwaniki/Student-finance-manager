# In-app sound effects

## User preference

Sound effects are optional and disabled by default. The authenticated user's preference is stored under `notification_preferences.sound.enabled`, alongside (and independently from) existing email delivery preferences. Updating email preferences preserves the sound setting.

## Event mapping

The browser synthesizes short tones with the Web Audio API; the application does not download or ship audio files.

| Event | Trigger | Sound |
| --- | --- | --- |
| `income_saved` | An income record is saved | Short rising two-note tone |
| `expense_saved` | An expense record is saved | Short rising two-note tone |
| `savings_saved` | A savings contribution is saved without completing its goal | Short rising two-note tone |
| `budget_threshold` | A new unread budget threshold notification is displayed | Two-note warning |
| `budget_exceeded` | A new unread 100% budget threshold notification is displayed | Three descending notes |
| `savings_goal_reached` | A contribution changes a goal from active to completed | Four-note completion chime |
| `sync_completed` | One or more offline transactions finish syncing | Two-note confirmation |
| `operation_failed` | A form validation error or offline sync operation fails | Short low two-note alert |

Events are sent through the `sfm:sound` browser event. Each event may include a stable `eventId`; repeated IDs are suppressed. Budget alerts are only considered for five minutes after creation and are marked in session storage to avoid replaying old unread alerts on every visit.

## Browser and accessibility behavior

- The preference is off by default. Visual alerts, status messages and notification history remain available regardless of the sound setting.
- Audio output is initialized only after a pointer or keyboard gesture. A success sound waiting after a full-page form redirect plays after the next user gesture; it is not autoplayed on page load.
- The Settings preview button is an explicit user action and can preview the sound even when event sounds are disabled.
- Audio playback is best-effort and never blocks a transaction, sync request or page render. Browsers without Web Audio support simply omit the sound.
- The application does not attempt to override the device's hardware volume or silent-mode settings.
- Sounds are generated locally with oscillators and gain envelopes. There are no external audio providers, trackers, third-party player dependencies or copyrighted recordings.

## Adding or changing sounds

Edit the event-to-frequency patterns in `public/sound-effects.js`. Keep patterns short and non-intrusive, retain the preference gate, gesture-based activation and duplicate suppression, and add or update feature tests for any new event. Keep event names stable across PHP flash data, browser custom events and tests.
