package app.packo.calls

import android.Manifest
import android.content.Context
import android.content.pm.PackageManager
import android.provider.CallLog.Calls

/** Reads the phone's call history. Nothing is written to it. */
class CallHistory(private val context: Context) {
    /** One SIM as the call history names it. The app does not ask for the permission that would give the SIM's own name. */
    class Sim(val key: String, val calls: Int, val lastAt: Long, val lastNumber: String?)

    val allowed: Boolean get() = context.checkSelfPermission(Manifest.permission.READ_CALL_LOG) == PackageManager.PERMISSION_GRANTED

    fun since(from: Long): List<PhoneCall> {
        val columns = arrayOf(Calls._ID, Calls.NUMBER, Calls.NUMBER_PRESENTATION, Calls.TYPE, Calls.DATE, Calls.DURATION, Calls.PHONE_ACCOUNT_COMPONENT_NAME, Calls.PHONE_ACCOUNT_ID)
        val calls = ArrayList<PhoneCall>()
        context.contentResolver.query(Calls.CONTENT_URI, columns, "${Calls.DATE} >= ?", arrayOf(from.toString()), "${Calls.DATE} ASC")?.use { c ->
            while (c.moveToNext()) {
                val type = Batch.type(c.getInt(3)) ?: continue
                val shown = c.getInt(2) == Calls.PRESENTATION_ALLOWED
                calls.add(PhoneCall(c.getLong(0), if (shown) c.getString(1) else null, type, c.getLong(4), c.getLong(5).toInt(), c.getString(6).orEmpty() + "|" + c.getString(7).orEmpty()))
            }
        }
        return calls
    }

    fun sims(now: Long): List<Sim> = since(now - 60L * 24 * 60 * 60 * 1000).groupBy { it.sim }
        .map { (key, calls) -> Sim(key, calls.size, calls.last().startedAt, calls.last().number) }.sortedByDescending { it.calls }
}
