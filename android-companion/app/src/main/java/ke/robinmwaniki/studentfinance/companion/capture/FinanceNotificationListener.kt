package ke.robinmwaniki.studentfinance.companion.capture

import android.service.notification.NotificationListenerService
import android.service.notification.StatusBarNotification
import android.content.Context
import android.util.Log
import org.json.JSONArray
import org.json.JSONObject

class FinanceNotificationListener : NotificationListenerService() {
    override fun onNotificationPosted(sbn: StatusBarNotification) {
        val prefs = getSharedPreferences(PREFS, Context.MODE_PRIVATE)
        if (!prefs.getBoolean(KEY_CAPTURE_ENABLED, false)) return
        if (!prefs.getStringSet(KEY_ALLOWED_PACKAGES, emptySet()).orEmpty().contains(sbn.packageName)) return

        val extras = sbn.notification.extras ?: return
        val title = extras.getCharSequence("android.title")?.toString().orEmpty()
        val body = extras.getCharSequence("android.text")?.toString().orEmpty()
        val bigText = extras.getCharSequence("android.bigText")?.toString().orEmpty()
        // Notification text is held only in memory for parsing. Never log or persist it.
        val transientText = listOf(title, body, bigText).filter { it.isNotBlank() }.joinToString(" ")
        val draft = MpesaNotificationParser().parse(transientText, sbn.packageName, sbn.postTime) ?: return

        synchronized(LOCK) {
            val current = JSONArray(prefs.getString(KEY_DRAFTS, "[]"))
            if ((0 until current.length()).any { current.optJSONObject(it)?.optString("receipt") == draft.receipt }) return
            val item = JSONObject()
                .put("receipt", draft.receipt)
                .put("amountKes", draft.amountKes)
                .put("direction", draft.direction.name)
                .put("sourcePackage", draft.sourcePackage)
                .put("capturedAtEpochMillis", draft.capturedAtEpochMillis)
            current.put(item)
            prefs.edit().putString(KEY_DRAFTS, current.toString()).apply()
        }
    }

    override fun onNotificationRemoved(sbn: StatusBarNotification) = Unit

    companion object {
        const val PREFS = "finance_capture"
        const val KEY_CAPTURE_ENABLED = "capture_enabled"
        const val KEY_ALLOWED_PACKAGES = "allowed_packages"
        const val KEY_DRAFTS = "normalized_drafts"
        private const val LOCK = "draft_lock"
    }
}
