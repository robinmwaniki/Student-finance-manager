package ke.robinmwaniki.studentfinance.companion.capture

import java.math.BigDecimal
import java.math.RoundingMode
import java.text.SimpleDateFormat
import java.util.Locale

/**
 * Parses only complete, successful M-PESA confirmation SMS messages.
 * The raw body must remain transient and must never be logged or persisted.
 */
class MpesaSmsInboxParser {
    private val receiptRegex = Regex("""^\\s*([A-Z0-9]{8,12})\\s+Confirmed\\b""", RegexOption.IGNORE_CASE)
    private val amountRegex = Regex("""\\b(?:Ksh|KES)\\s*([0-9][0-9,]*(?:\\.\\d{1,2})?)""", RegexOption.IGNORE_CASE)
    private val dateRegex = Regex("""\\bon\\s+(\\d{1,2}[/-]\\d{1,2}[/-]\\d{2,4})""", RegexOption.IGNORE_CASE)

    fun parse(body: String, receivedAtEpochMillis: Long, sender: String? = null): TransactionDraft? {
        if (sender != null && !sender.contains("mpesa", ignoreCase = true) && !sender.contains("safaricom", ignoreCase = true)) return null
        if (body.isBlank() || body.length > MAX_MESSAGE_LENGTH) return null
        val normalized = body.replace(Regex("""\\s+"""), " ").trim()
        val lower = normalized.lowercase(Locale.ROOT)
        if (listOf("reversed", "reversal", "balance is", "new m-pesa balance", "fuliza").any(lower::contains)) return null

        val receipt = receiptRegex.find(normalized)?.groupValues?.getOrNull(1)?.uppercase(Locale.ROOT) ?: return null
        val amountText = amountRegex.find(normalized)?.groupValues?.getOrNull(1) ?: return null
        val amount = amountText.replace(",", "").toBigDecimalOrNull() ?: return null
        if (amount <= BigDecimal.ZERO || amount > MAX_AMOUNT) return null
        val dateText = dateRegex.find(normalized)?.groupValues?.getOrNull(1) ?: return null
        val transactionTime = parseDate(dateText) ?: return null
        if (transactionTime > System.currentTimeMillis()) return null

        val direction = when {
            lower.contains("you have received") || lower.contains("received") || lower.contains("credited to your account") ->
                TransactionDraft.Direction.INCOME
            lower.contains("sent to") || lower.contains("paid to") || lower.contains("buy goods") ||
                lower.contains("paybill") || lower.contains("till") || lower.contains("purchase") ->
                TransactionDraft.Direction.EXPENSE
            else -> return null
        }

        return TransactionDraft(
            receipt = receipt,
            amountKes = amount.setScale(2, RoundingMode.HALF_UP).toPlainString(),
            direction = direction,
            sourcePackage = SMS_SOURCE,
            capturedAtEpochMillis = transactionTime,
            merchant = null
        )
    }

    private fun parseDate(value: String): Long? {
        val formats = listOf("d/M/yy", "d/M/yyyy", "d-M-yy", "d-M-yyyy")
        for (format in formats) {
            try {
                val parser = SimpleDateFormat(format, Locale.ROOT).apply { isLenient = false }
                parser.parse(value)?.let { return it.time }
            } catch (_: Exception) {
                // Try the next strict date format.
            }
        }
        return null
    }

    companion object {
        const val SMS_SOURCE = "android.permission.READ_SMS"
        const val MAX_MESSAGE_LENGTH = 3000
        const val MAX_AMOUNT_TEXT = 999999999999L
        private val MAX_AMOUNT = BigDecimal("999999999999")
    }
}
