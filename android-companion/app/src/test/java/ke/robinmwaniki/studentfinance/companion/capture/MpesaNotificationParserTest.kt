package ke.robinmwaniki.studentfinance.companion.capture

import org.junit.Assert.*
import org.junit.Test

class MpesaNotificationParserTest {
    private val parser = MpesaNotificationParser()

    @Test fun parsesExpenseReceiptIntoNormalizedDraft() {
        val draft = parser.parse(
            "QHX123ABC4 Confirmed. Ksh1,000.00 sent to JOHN DOE 0712345678.",
            "com.safaricom.mpesa",
            1234L
        )
        assertNotNull(draft)
        assertEquals("QHX123ABC4", draft?.receipt)
        assertEquals("1000.00", draft?.amountKes)
        assertEquals(TransactionDraft.Direction.EXPENSE, draft?.direction)
    }

    @Test fun parsesReceivedFundsAsIncome() {
        val draft = parser.parse(
            "QHY123ABC5 Confirmed. You have received Ksh500.00 from JANE DOE.",
            "com.safaricom.mpesa",
            1234L
        )
        assertEquals(TransactionDraft.Direction.INCOME, draft?.direction)
    }

    @Test fun rejectsBalanceOnlyReversalMalformedAndOversizedMessages() {
        assertNull(parser.parse("QHX123ABC4 Confirmed. Ksh100.00. New M-PESA balance is Ksh500.", "pkg", 1L))
        assertNull(parser.parse("QHX123ABC4 Confirmed. Ksh100.00 reversed.", "pkg", 1L))
        assertNull(parser.parse("QHX123ABC4 Confirmed. Ksh0.00 sent to A.", "pkg", 1L))
        assertNull(parser.parse("x".repeat(3001), "pkg", 1L))
    }

    @Test fun ignoresUnsupportedNotifications() {
        assertNull(parser.parse("Your account balance is Ksh500.", "pkg", 1L))
    }
}
