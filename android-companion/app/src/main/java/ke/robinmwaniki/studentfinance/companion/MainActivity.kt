package ke.robinmwaniki.studentfinance.companion

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.ComponentName
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Bundle
import android.provider.Settings
import android.view.ViewGroup
import android.widget.Button
import android.widget.CheckBox
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.Toast
import org.json.JSONArray
import org.json.JSONObject
import ke.robinmwaniki.studentfinance.companion.capture.FinanceNotificationListener
import ke.robinmwaniki.studentfinance.companion.capture.MpesaSmsInboxParser
import ke.robinmwaniki.studentfinance.companion.capture.SmsInboxImporter
import ke.robinmwaniki.studentfinance.companion.capture.TransactionDraft

class MainActivity : Activity() {
    private val sources = linkedMapOf(
        "Safaricom M-PESA" to "com.safaricom.mpesa",
        "Google Messages" to "com.google.android.apps.messaging"
    )
    private lateinit var root: LinearLayout
    private lateinit var statusText: TextView
    @Volatile private var cancelSmsScan = false
    @Volatile private var smsStatus = "SMS import has not been started."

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
            text = "Student Finance — local capture"
            textSize = 22f
        })
        root.addView(TextView(this).apply {
            text = "Notification and SMS content is parsed on this device. Raw message text is never uploaded or saved by this companion."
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
            text = if (prefs.getBoolean(FinanceNotificationListener.KEY_CAPTURE_ENABLED, false)) "Pause notification capture" else "Start notification capture"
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
            text = "Historical M-PESA SMS import"
            textSize = 18f
        })
        root.addView(TextView(this).apply {
            text = "When you choose import, the app reads at most 200 recent inbox messages, newest first. Only complete supported M-PESA confirmations become local drafts. No background SMS monitoring is enabled."
            textSize = 14f
        })
        root.addView(Button(this).apply {
            text = "Import latest 200 inbox messages"
            setOnClickListener { requestSmsPermissionAndImport() }
        })
        root.addView(Button(this).apply {
            text = "Cancel current SMS scan"
            setOnClickListener {
                cancelSmsScan = true
                smsStatus = "Cancelling scan…"
                statusText.text = smsStatus
            }
        })
        statusText = TextView(this).apply {
            text = smsStatus
            textSize = 14f
        }
        root.addView(statusText)

        root.addView(TextView(this).apply {
            text = "Paste-based fallback"
            textSize = 18f
        })
        val pasteBox = EditText(this).apply {
            hint = "Paste complete M-PESA confirmation messages here, one per line"
            minLines = 3
            maxLines = 6
        }
        root.addView(pasteBox)
        root.addView(Button(this).apply {
            text = "Parse pasted confirmations into drafts"
            setOnClickListener {
                val parser = MpesaSmsInboxParser()
                val current = JSONArray(prefs.getString(FinanceNotificationListener.KEY_DRAFTS, "[]"))
                val seen = (0 until current.length()).mapNotNull { current.optJSONObject(it)?.optString("receipt") }.toMutableSet()
                var added = 0
                pasteBox.text.toString().lineSequence().forEach { line ->
                    val draft = parser.parse(line, System.currentTimeMillis()) ?: return@forEach
                    if (seen.add(draft.receipt)) {
                        current.put(draft.toJson())
                        added++
                    }
                }
                prefs.edit().putString(FinanceNotificationListener.KEY_DRAFTS, current.toString()).apply()
                Toast.makeText(this@MainActivity, "$added new local draft(s) added", Toast.LENGTH_LONG).show()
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
                text = "${draft.optString("direction")} · KES ${draft.optString("amountKes")} · ${draft.optString("receipt")}\nSource: ${draft.optString("sourcePackage")}\nNot saved to your finance ledger"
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
            text = "Draft-only prototype: nothing is posted to Income or Expenses. Confirmed ledger import and detailed edit/review are not implemented yet."
            textSize = 13f
        })
        setContentView(root, ViewGroup.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
    }

    private fun requestSmsPermissionAndImport() {
        if (checkSelfPermission(Manifest.permission.READ_SMS) == PackageManager.PERMISSION_GRANTED) {
            startSmsImport()
            return
        }
        AlertDialog.Builder(this)
            .setTitle("Allow one-time SMS inbox import?")
            .setMessage("Student Finance needs READ_SMS only when you start a historical import. It scans up to 200 recent inbox messages on this device, parses supported M-PESA confirmations, and stores normalized drafts only. Raw SMS text is not uploaded or retained. You can deny permission and use paste-based import instead.")
            .setNegativeButton("Not now", null)
            .setPositiveButton("Continue") { _, _ ->
                requestPermissions(arrayOf(Manifest.permission.READ_SMS), REQUEST_READ_SMS)
            }
            .show()
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode == REQUEST_READ_SMS) {
            if (grantResults.firstOrNull() == PackageManager.PERMISSION_GRANTED) startSmsImport()
            else Toast.makeText(this, "SMS access denied. You can paste confirmations instead.", Toast.LENGTH_LONG).show()
        }
    }

    private fun startSmsImport() {
        cancelSmsScan = false
        smsStatus = "Scanning up to 200 recent inbox messages…"
        statusText.text = smsStatus
        val prefs = getSharedPreferences(FinanceNotificationListener.PREFS, MODE_PRIVATE)
        val existing = JSONArray(prefs.getString(FinanceNotificationListener.KEY_DRAFTS, "[]"))
        Thread {
            try {
                val (result, drafts) = SmsInboxImporter(contentResolver).importLatest(
                    isCancelled = { cancelSmsScan },
                    existingDrafts = existing,
                    onProgress = { count ->
                        runOnUiThread { if (!cancelSmsScan) { smsStatus = "Scanned $count / ${SmsInboxImporter.MAX_MESSAGES} messages…"; statusText.text = smsStatus } }
                    }
                )
                // Merge against the latest local set so notifications captured during the scan are not overwritten.
                val latest = JSONArray(prefs.getString(FinanceNotificationListener.KEY_DRAFTS, "[]"))
                val known = (0 until latest.length()).mapNotNull { latest.optJSONObject(it)?.optString("receipt") }.toMutableSet()
                for (index in 0 until drafts.length()) {
                    val item = drafts.optJSONObject(index) ?: continue
                    if (known.add(item.optString("receipt"))) latest.put(item)
                }
                prefs.edit().putString(FinanceNotificationListener.KEY_DRAFTS, latest.toString()).apply()
                runOnUiThread {
                    smsStatus = if (cancelSmsScan) {
                        "Scan cancelled after ${result.scanned} messages. ${result.added} draft(s) were retained."
                    } else {
                        "Finished: scanned ${result.scanned}, added ${result.added} draft(s), skipped ${result.skipped}."
                    }
                    render()
                }
            } catch (_: SecurityException) {
                runOnUiThread {
                    smsStatus = "SMS permission is unavailable. Use paste-based import instead."
                    statusText.text = smsStatus
                }
            } catch (_: Exception) {
                runOnUiThread {
                    smsStatus = "Could not read the inbox. Check permission and try paste-based import."
                    statusText.text = smsStatus
                }
            }
        }.start()
    }

    private fun TransactionDraft.toJson(): JSONObject = JSONObject()
        .put("receipt", receipt)
        .put("amountKes", amountKes)
        .put("direction", direction.name)
        .put("sourcePackage", sourcePackage)
        .put("capturedAtEpochMillis", capturedAtEpochMillis)

    companion object {
        private const val REQUEST_READ_SMS = 4102
    }
}
