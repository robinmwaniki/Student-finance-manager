package ke.robinmwaniki.studentfinance.companion.capture

import android.content.ContentResolver
import android.net.Uri
import android.provider.Telephony
import org.json.JSONArray
import org.json.JSONObject

/**
 * User-triggered, bounded historical scan. Raw SMS bodies are parsed in memory only.
 */
class SmsInboxImporter(
    private val contentResolver: ContentResolver,
    private val parser: MpesaSmsInboxParser = MpesaSmsInboxParser()
) {
    data class Result(val scanned: Int, val added: Int, val skipped: Int)

    fun importLatest(
        isCancelled: () -> Boolean,
        existingDrafts: JSONArray,
        onProgress: (Int) -> Unit
    ): Pair<Result, JSONArray> {
        val drafts = JSONArray(existingDrafts.toString())
        val knownReceipts = mutableSetOf<String>()
        for (i in 0 until drafts.length()) {
            drafts.optJSONObject(i)?.optString("receipt")?.takeIf { it.isNotBlank() }?.let(knownReceipts::add)
        }

        var scanned = 0
        var added = 0
        var skipped = 0
        val uri: Uri = Telephony.Sms.Inbox.CONTENT_URI
        contentResolver.query(
            uri,
            arrayOf(Telephony.Sms.BODY, Telephony.Sms.DATE, Telephony.Sms.ADDRESS),
            null,
            null,
            "${Telephony.Sms.DATE} DESC"
        )?.use { cursor ->
            val bodyColumn = cursor.getColumnIndex(Telephony.Sms.BODY)
            val dateColumn = cursor.getColumnIndex(Telephony.Sms.DATE)
            val senderColumn = cursor.getColumnIndex(Telephony.Sms.ADDRESS)
            if (bodyColumn < 0 || dateColumn < 0 || senderColumn < 0) return@use
            while (cursor.moveToNext() && scanned < MAX_MESSAGES && !isCancelled()) {
                scanned++
                val body = cursor.getString(bodyColumn).orEmpty()
                val receivedAt = cursor.getLong(dateColumn)
                val sender = cursor.getString(senderColumn).orEmpty()
                val draft = parser.parse(body, receivedAt, sender)
                if (draft == null || !knownReceipts.add(draft.receipt)) {
                    skipped++
                } else {
                    drafts.put(
                        JSONObject()
                            .put("receipt", draft.receipt)
                            .put("amountKes", draft.amountKes)
                            .put("direction", draft.direction.name)
                            .put("sourcePackage", draft.sourcePackage)
                            .put("capturedAtEpochMillis", draft.capturedAtEpochMillis)
                    )
                    added++
                }
                onProgress(scanned)
            }
        }
        return Result(scanned, added, skipped) to drafts
    }

    companion object {
        const val MAX_MESSAGES = 200
    }
}
