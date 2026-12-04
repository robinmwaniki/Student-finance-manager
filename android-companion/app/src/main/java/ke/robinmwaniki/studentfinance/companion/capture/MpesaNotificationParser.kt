package ke.robinmwaniki.studentfinance.companion.capture

/**
 * Parses only supported M-PESA transaction notifications.
 * Input text is transient and must never be persisted or transmitted.
 */
class MpesaNotificationParser {
    private val receiptRegex = Regex("""\\b([A-Z0-9]{8,12})\\s+Confirmed\\b""", RegexOption.IGNORE_CASE)
    private val amountRegex = Regex("""\\b(?:Ksh|KES)\\s*([0-9][0-9,]*(?:\\.\\d{1,2})?)""", RegexOption.IGNORE_CASE)

    fun parse(
        transientText: String,
        sourcePackage: String,
        capturedAtEpochMillis: Long
    ): TransactionDraft? {
        if (transientText.length !in 1..3000) return null
        val normalized = transientText.replace(Regex("""\\s+"""), " ").trim()
        val lower = normalized.lowercase()
        if (lower.contains("reversed") || lower.contains("balance is") ||
            lower.contains("new m-pesa balance") || lower.contains("fuliza")) return null

        val receipt = receiptRegex.find(normalized)?.groupValues?.getOrNull(1)?.uppercase() ?: return null
        val amountText = amountRegex.find(normalized)?.groupValues?.getOrNull(1) ?: return null
        val amount = amountText.replace(",", "").toBigDecimalOrNull() ?: return null
        if (amount <= java.math.BigDecimal.ZERO || amount > java.math.BigDecimal("999999999999")) return null

        val direction = when {
            lower.contains("you have received") || lower.contains("received") -> TransactionDraft.Direction.INCOME
            lower.contains("sent to") || lower.contains("paid to") ||
                lower.contains("buy goods") || lower.contains("paybill") ||
                lower.contains("till") || lower.contains("purchase") -> TransactionDraft.Direction.EXPENSE
            else -> return null
        }

        return TransactionDraft(
            receipt = receipt,
            amountKes = amount.setScale(2, java.math.RoundingMode.HALF_UP).toPlainString(),
            direction = direction,
            sourcePackage = sourcePackage,
            capturedAtEpochMillis = capturedAtEpochMillis,
            merchant = null
        )
    }
}
