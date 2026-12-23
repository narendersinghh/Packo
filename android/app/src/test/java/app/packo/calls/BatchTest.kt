package app.packo.calls

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test

class BatchTest {
    private val now = 1_800_000_000_000L
    private val agreed = now - 3 * 60 * 60 * 1000L
    private var row = 0L

    private fun call(number: String?, minutesAgo: Long = 10, sim: String = "work", type: CallType = CallType.OUTGOING) =
        PhoneCall(++row, number, type, now - minutesAgo * 60_000, 30, sim)

    private fun waiting(calls: List<PhoneCall>, done: Set<String> = emptySet(), from: Long = agreed) = Batch.waiting(calls, "work", from, now, done, "salt")

    @Test
    fun looksOnlyAtTheWorkSimAfterThePersonAgreed() {
        val good = call("+91 90000 00001")
        val calls = listOf(good, call("9000000002", sim = "home"), call("9000000003", minutesAgo = 200), call(null), call("121"))
        assertEquals(listOf(good), waiting(calls))
    }

    @Test
    fun forgetsCallsThatAreOlderThanAWeekAndCallsThatWereSent() {
        val old = call("9000000001", minutesAgo = 8 * 24 * 60)
        val sent = call("9000000001")
        assertTrue(waiting(listOf(old, sent), setOf(Batch.id("salt", sent)), from = 0).isEmpty())
    }

    @Test
    fun checksEachNumberOnce() {
        val calls = listOf(call("9000000001"), call("+919000000001"), call("09000000002"), call("9000000003"))
        assertEquals(listOf("9000000001", "9000000002"), Batch.unknown(calls, mapOf("9000000003" to "c")))
    }

    @Test
    fun sendsOnlyCallsWithLeadsOldestFirst() {
        val late = call("9000000001", minutesAgo = 5)
        val early = call("+91-90000-00001", minutesAgo = 50, type = CallType.MISSED)
        val personal = call("9811111111")
        val unknown = call("9822222222")
        val tags = mapOf("9000000001" to "aa", "9811111111" to "bb")
        val reports = Batch.matching(listOf(late, personal, unknown, early), tags, setOf("aa", "zz"), "salt")
        assertEquals(listOf(early, late), reports.map { it.call })
        assertEquals(listOf("aa", "aa"), reports.map { it.tag })
    }

    @Test
    fun idsStayTheSameAndDifferBetweenPhones() {
        val call = call("9000000001")
        assertEquals(Batch.id("salt", call), Batch.id("salt", call.copy()))
        assertNotEquals(Batch.id("salt", call), Batch.id("other", call))
        assertTrue(Regex("[0-9a-f]{32}").matches(Batch.id("salt", call)))
    }

    @Test
    fun knowsTheKindsOfCalls() {
        assertEquals(listOf(CallType.INCOMING, CallType.OUTGOING, CallType.MISSED, null, CallType.MISSED, null, null), (1..7).map { Batch.type(it) })
    }

    @Test
    fun splitsTheListOfTags() {
        val packed = ByteArray(32) { it.toByte() }
        assertEquals(setOf("000102030405060708090a0b0c0d0e0f", "101112131415161718191a1b1c1d1e1f"), Batch.leads(packed))
        assertTrue(Batch.leads(ByteArray(0)).isEmpty())
    }
}
