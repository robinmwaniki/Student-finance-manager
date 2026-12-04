package ke.robinmwaniki.studentfinance.companion.capture

import org.junit.Assert.*
import org.junit.Test

class MpesaSmsInboxParserTest {
    private val parser = MpesaSmsInboxParser()

    @Test fun parsesOutgoingConfirmationWithDate() {
        val draft = parser.parse(
            "QHX123ABC4 Confirmed. Ksh1,000.00 sent to JOHN DOE 0712345678 on 26/11/26 at 10:15 AM.",
            1L
        )
        assertNotNull(draft)
        assertEquals("QHX123ABC4", draft?.receipt)
        assertEquals("1000.00", draft?.amountKes)
        assertEquals(TransactionDraft.Direction.EXPENSE, draft?.direction)
        assertEquals(MpesaSmsInboxParser.SMS_SOURCE, draft?.sourcePackage)
    }

    @Test fun parsesIncomingConfirmationAsIncome() {
        val draft = parser.parse(
            "QHY123ABC5 Confirmed. You have received Ksh5,000.00 from JANE DOE on 26/11/26 at 11:00 AM.",
            1L
        )
        assertEquals(TransactionDraft.Direction.INCOME, draft?.direction)
    }

    @Test fun rejectsBalanceOnlyReversalMalformedAndUnsupportedMessages() {
        assertNull(parser.parse("QHX123ABC4 Confirmed. Ksh100.00. New M-PESA balance is Ksh500.00 on 26/11/26.", 1L))
        assertNull(parser.parse("QHX123ABC4 Confirmed. Ksh100.00 reversed on 26/11/26.", 1L))
        assertNull(parser.parse("QHX123ABC4 Confirmed. Ksh0.00 sent to A on 26/11/26.", 1L))
        assertNull(parser.parse("QHX123ABC4 Confirmed. Ksh100.00 sent to A.", 1L))
        assertNull(parser.parse("Your bank balance is Ksh500.00", 1L))
        assertNull(parser.parse("x".repeat(3001), 1L))
    }

    @Test fun acceptsMpesasenderAndRejectsUnrelatedSender() {
        val message = "QHX123ABC4 Confirmed. Ksh100.00 paid to SHOP on 26/11/26."
        assertNotNull(parser.parse(message, 1L, "MPESA"))
        assertNotNull(parser.parse(message, 1L, "Safaricom"))
        assertNull(parser.parse(message, 1L, "BANKALERT"))
    }

    @Test fun ignoresDuplicateReceiptsAtImporterContractLevel() {
        val first = parser.parse("QHX123ABC4 Confirmed. Ksh100.00 paid to SHOP on 26/11/26.", 1L)
        val second = parser.parse("QHX123ABC4 Confirmed. Ksh100.00 paid to SHOP on 26/11/26.", 2L)
        assertEquals(first?.receipt, second?.receipt)
    }
}
