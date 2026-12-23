package app.packo.calls

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Test
import java.math.BigInteger
import java.util.Properties

class BlindTest {
    // Also read by tests/Feature/CallTrackerTest.php, so the app and the server cannot drift apart.
    private val v = Properties().apply { BlindTest::class.java.getResourceAsStream("/vector.properties")!!.use { load(it) } }
    private val n = BigInteger(v.getProperty("n"), 16)
    private val e = BigInteger(v.getProperty("e"), 16)
    private val d = BigInteger(v.getProperty("d"), 16)
    private val number = v.getProperty("number")

    /** What Packo does with a hidden value. */
    private fun sign(value: ByteArray, power: BigInteger = d) = Blind.fixed(BigInteger(1, value).modPow(power, n))

    @Test
    fun givesTheSameTagAsTheServer() {
        assertEquals(v.getProperty("point"), Blind.hex(Blind.point(number)))
        val blind = Blind(n, e)
        repeat(3) {
            val hidden = blind.hide(number)
            assertEquals(v.getProperty("tag"), blind.uncover(hidden, sign(hidden.value)))
        }
    }

    @Test
    fun whatIsSentIsDifferentEveryTimeAndIsNotTheNumber() {
        val blind = Blind(n, e)
        val first = blind.hide(number).value
        val second = blind.hide(number).value
        assertEquals(Blind.BYTES, first.size)
        assertFalse(first.contentEquals(second))
        assertFalse(first.contentEquals(Blind.point(number)))
    }

    @Test
    fun refusesAnswersAndKeysThatAreNotRight() {
        val blind = Blind(n, e)
        val hidden = blind.hide(number)
        assertNull(blind.uncover(hidden, sign(hidden.value, d.add(BigInteger.ONE))))
        assertNull(blind.uncover(hidden, ByteArray(10)))
        assertThrows(IllegalArgumentException::class.java) { Blind(n.shiftRight(8), e) }
        assertThrows(IllegalArgumentException::class.java) { Blind(n, BigInteger.ONE) }
    }

    @Test
    fun keepsTheLengthOfSmallAndLargeValues() {
        assertEquals("00".repeat(255) + "01", Blind.hex(Blind.fixed(BigInteger.ONE)))
        assertEquals(n, BigInteger(1, Blind.fixed(n)))
    }
}
