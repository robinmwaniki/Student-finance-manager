package ke.robinmwaniki.studentfinance.companion

import android.app.Activity
import android.content.ComponentName
import android.content.Intent
import android.os.Bundle
import android.provider.Settings
import android.view.ViewGroup
import android.widget.Button
import android.widget.CheckBox
import android.widget.LinearLayout
import android.widget.TextView
import org.json.JSONArray
import ke.robinmwaniki.studentfinance.companion.capture.FinanceNotificationListener

class MainActivity : Activity() {
    private val sources = linkedMapOf(
        "Safaricom M-PESA" to "com.safaricom.mpesa",
        "Google Messages" to "com.google.android.apps.messaging"
    )
    private lateinit var root: LinearLayout

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        render()
    }

    override fun onResume() {
        super.onResume()
        if (::root.isInitialized) render()
    }

    private fun render() {
        val prefs = getSharedPreferences(FinanceNotificationListener.PREFS, MODE_PRIVATE)
        val selected = prefs.getStringSet(FinanceNotificationListener.KEY_ALLOWED_PACKAGES, emptySet()).orEmpty()
        root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(40, 48, 40, 40)
        }
        root.addView(TextView(this).apply {
            text = "Student Finance — notification capture"
            textSize = 22f
        })
        root.addView(TextView(this).apply {
            text = "Choose only the financial apps you want to monitor. Notification text is parsed on this device and is never uploaded."
            textSize = 15f
        })
        sources.forEach { (label, packageName) ->
            root.addView(CheckBox(this).apply {
                text = label
                isChecked = selected.contains(packageName)
                setOnCheckedChangeListener { _, checked ->
                    val updated = selected.toMutableSet()
                    if (checked) updated.add(packageName) else updated.remove(packageName)
                    prefs.edit().putStringSet(FinanceNotificationListener.KEY_ALLOWED_PACKAGES, updated).apply()
                }
            })
        }
        root.addView(Button(this).apply {
            text = "Enable notification access in Android Settings"
            setOnClickListener { startActivity(Intent(Settings.ACTION_NOTIFICATION_LISTENER_SETTINGS)) }
        })
        val accessGranted = Settings.Secure.getString(contentResolver, "enabled_notification_listeners")
            ?.contains(ComponentName(this, ke.robinmwaniki.studentfinance.companion.capture.FinanceNotificationListener::class.java).flattenToString()) == true
        root.addView(TextView(this).apply {
            text = if (accessGranted) "Notification access: enabled" else "Notification access: not enabled"
            textSize = 14f
        })
        root.addView(Button(this).apply {
            text = if (prefs.getBoolean(FinanceNotificationListener.KEY_CAPTURE_ENABLED, false)) "Pause capture" else "Start capture"
            isEnabled = accessGranted && selected.isNotEmpty()
            setOnClickListener {
                prefs.edit().putBoolean(
                    FinanceNotificationListener.KEY_CAPTURE_ENABLED,
                    !prefs.getBoolean(FinanceNotificationListener.KEY_CAPTURE_ENABLED, false)
                ).apply()
                render()
            }
        })
        root.addView(TextView(this).apply {
            text = "Drafts awaiting your review"
            textSize = 18f
        })
        val drafts = JSONArray(prefs.getString(FinanceNotificationListener.KEY_DRAFTS, "[]"))
        for (index in 0 until drafts.length()) {
            val draft = drafts.optJSONObject(index) ?: continue
            root.addView(TextView(this).apply {
                text = "${draft.optString("direction")} · KES ${draft.optString("amountKes")} · ${draft.optString("receipt")}\nNot saved to your finance ledger"
                textSize = 15f
            })
        }
        root.addView(Button(this).apply {
            text = "Discard all local drafts"
            isEnabled = drafts.length() > 0
            setOnClickListener {
                prefs.edit().putString(FinanceNotificationListener.KEY_DRAFTS, "[]").apply()
                render()
            }
        })
        root.addView(TextView(this).apply {
            text = "This first version stores drafts locally only. It does not create ledger entries or connect to your account."
            textSize = 13f
        })
        setContentView(root, ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
    }
}
