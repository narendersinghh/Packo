package app.packo.calls

import java.math.BigInteger
import java.security.MessageDigest
import java.security.SecureRandom

/**
 * Asks Packo to mark a phone number without telling Packo the number (a blind RSA signature).
 *
 * The number becomes a large value ("point"). It is multiplied by a random value before it is sent, so Packo sees only
 * noise. Packo raises it to its secret power and sends it back. Dividing by the random value leaves the tag of the number.
 * The same number always gets the same tag, and only Packo's key can make tags. app/Services/CallTags.php is the other side.
 */
class Blind(private val n: BigInteger, private val e: BigInteger, private val random: SecureRandom = SecureRandom()) {
    init {
        // A key of another shape could be a trick to learn something about the numbers.
        require(n.bitLength() == BYTES * 8 && n.testBit(0) && e == BigInteger.valueOf(65537)) { "This key is not usable." }
    }

    /** [value] is what is sent. The rest stays on the phone. */
    class Hidden internal constructor(internal val point: BigInteger, internal val cover: BigInteger, val value: ByteArray)

    fun hide(number: String): Hidden {
        val base = BigInteger(1, point(number))
        var cover: BigInteger
        do {
            cover = BigInteger(n.bitLength(), random)
        } while (cover < BigInteger.valueOf(2) || cover >= n || cover.gcd(n) != BigInteger.ONE)
        return Hidden(base, cover, fixed(base.multiply(cover.modPow(e, n)).mod(n)))
    }

    /** The tag, or null when the answer was not made with the right key. */
    fun uncover(hidden: Hidden, signed: ByteArray): String? {
        if (signed.size != BYTES) return null
        val signature = BigInteger(1, signed).multiply(hidden.cover.modInverse(n)).mod(n)
        if (signature.modPow(e, n) != hidden.point) return null
        return hex(sha256(fixed(signature))).take(32)
    }

    companion object {
        const val BYTES = 256
        private const val CONTEXT = "packo-call-v1|"

        /** Spreads ten digits over the whole size of the key. The first byte is zero, so the value is always below n. */
        fun point(number: String): ByteArray {
            val out = ByteArray(BYTES)
            var at = 1
            for (i in 0 until 8) {
                val part = sha256((CONTEXT + number).toByteArray(Charsets.US_ASCII) + i.toByte())
                val length = minOf(part.size, BYTES - at)
                part.copyInto(out, at, 0, length)
                at += length
            }
            return out
        }

        /** Exactly 256 bytes, with zeros in front. */
        fun fixed(value: BigInteger): ByteArray {
            val raw = value.toByteArray()
            val out = ByteArray(BYTES)
            val length = minOf(raw.size, BYTES)
            raw.copyInto(out, BYTES - length, raw.size - length, raw.size)
            return out
        }

        fun sha256(bytes: ByteArray): ByteArray = MessageDigest.getInstance("SHA-256").digest(bytes)

        fun hex(bytes: ByteArray): String = bytes.joinToString("") { "%02x".format(it.toInt() and 0xff) }
    }
}
