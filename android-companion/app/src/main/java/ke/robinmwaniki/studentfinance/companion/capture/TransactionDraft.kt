package ke.robinmwaniki.studentfinance.companion.capture

data class TransactionDraft(
    val receipt: String,
    val amountKes: String,
    val direction: Direction,
    val sourcePackage: String,
    val capturedAtEpochMillis: Long,
    val merchant: String?
) {
    enum class Direction { INCOME, EXPENSE }
}
