package app.packo.calls

enum class CallType(val wire: String) { OUTGOING("outgoing"), INCOMING("incoming"), MISSED("missed") }

/** One line of the phone's call history. [startedAt] is in milliseconds. */
data class PhoneCall(val rowId: Long, val number: String?, val type: CallType, val startedAt: Long, val seconds: Int, val sim: String)

/** A call that is ready to send. It carries the tag of the number, not the number. */
data class Report(val id: String, val tag: String, val call: PhoneCall)

/** Decides which calls are looked at and which are sent. No Android code here, so it is tested on any computer. */
object Batch {
    const val SIZE = 50

    /** Calls are looked at for a week. So a customer who is added as a lead after the call still gets it. */
    const val WINDOW_MS = 7L * 24 * 60 * 60 * 1000

    /** The numbers are those of CallLog.Calls. Voicemail, blocked calls and calls answered on another device are left out. */
    fun type(code: Int): CallType? = when (code) {
        1 -> CallType.INCOMING
        2 -> CallType.OUTGOING
        3, 5 -> CallType.MISSED
        else -> null
    }

    /** The same call always gets the same id on this phone, so sending it twice does no harm. */
    fun id(salt: String, call: PhoneCall): String =
        Blind.hex(Blind.sha256("$salt|${call.rowId}|${call.startedAt}".toByteArray(Charsets.UTF_8))).take(32)

    fun oldest(countsFrom: Long, now: Long): Long = maxOf(countsFrom, now - WINDOW_MS)

    /** Calls on the work SIM, after the person agreed, that were not sent yet and have a full number. */
    fun waiting(calls: List<PhoneCall>, sim: String, countsFrom: Long, now: Long, done: Set<String>, salt: String): List<PhoneCall> =
        calls.filter { it.sim == sim && it.startedAt >= oldest(countsFrom, now) && phoneKey(it.number) != null && id(salt, it) !in done }

    /** Numbers whose tag this phone does not know yet, each once. */
    fun unknown(calls: List<PhoneCall>, tags: Map<String, String>): List<String> =
        calls.mapNotNull { phoneKey(it.number) }.distinct().filter { it !in tags }

    /** Only calls with leads. Everything else stays here. */
    fun matching(calls: List<PhoneCall>, tags: Map<String, String>, leads: Set<String>, salt: String): List<Report> =
        calls.mapNotNull { call ->
            val tag = phoneKey(call.number)?.let { tags[it] }
            if (tag != null && tag in leads) Report(id(salt, call), tag, call) else null
        }.sortedBy { it.call.startedAt }

    /** Splits the list of tags that Packo sends: 16 bytes for each lead. */
    fun leads(packed: ByteArray): Set<String> =
        (0 until packed.size / 16).mapTo(HashSet<String>()) { Blind.hex(packed.copyOfRange(it * 16, it * 16 + 16)) }
}
