package app.packo.calls

import android.content.Context
import android.content.SharedPreferences
import org.json.JSONArray
import org.json.JSONObject
import java.util.UUID

/** What the app remembers. It is in the app's private storage, which other apps cannot read, and it is left out of backups. */
class Store(context: Context) {
    private val prefs: SharedPreferences = context.applicationContext.getSharedPreferences("packo", Context.MODE_PRIVATE)

    val server: String? get() = prefs.getString("server", null)
    val token: String? get() = prefs.getString("token", null)
    val paired: Boolean get() = server != null && token != null
    val person: String get() = prefs.getString("person", null).orEmpty()
    val company: String get() = prefs.getString("company", null).orEmpty()
    val keyN: String get() = prefs.getString("n", null).orEmpty()
    val keyE: String get() = prefs.getString("e", null).orEmpty()
    val countsFrom: Long get() = prefs.getLong("from", Long.MAX_VALUE)
    val salt: String get() = prefs.getString("salt", null).orEmpty()

    var sim: String?
        get() = prefs.getString("sim", null)
        set(value) = prefs.edit().putString("sim", value).apply()
    var paused: Boolean
        get() = prefs.getBoolean("paused", false)
        set(value) = prefs.edit().putBoolean("paused", value).apply()
    var lastCheck: Long
        get() = prefs.getLong("last_check", 0)
        set(value) = prefs.edit().putLong("last_check", value).apply()
    var problem: String?
        get() = prefs.getString("problem", null)
        set(value) = prefs.edit().putString("problem", value).apply()
    var leadsEtag: String?
        get() = prefs.getString("leads_etag", null)
        set(value) = prefs.edit().putString("leads_etag", value).apply()
    var leads: String
        get() = prefs.getString("leads", null).orEmpty()
        set(value) = prefs.edit().putString("leads", value).apply()

    /** Tags of numbers on this phone. */
    var tags: Map<String, String>
        get() = map("tags")
        set(value) = put("tags", value)

    /** Ids of calls that are finished with, and when the call was. */
    var done: Map<String, String>
        get() = map("done")
        set(value) = put("done", value)

    val sent: JSONArray get() = JSONArray(prefs.getString("sent", null) ?: "[]")

    fun pair(server: String, answer: JSONObject) {
        prefs.edit().clear().putString("server", server).putString("token", answer.getString("token")).putString("salt", UUID.randomUUID().toString()).commit()
        about(answer)
    }

    /** Keeps what Packo says about this phone. The starting time never goes back. */
    fun about(answer: JSONObject, notBefore: Long = 0) {
        val key = answer.getJSONObject("key")
        val from = maxOf(answer.getLong("counts_from"), notBefore, if (countsFrom == Long.MAX_VALUE) 0 else countsFrom)
        prefs.edit().putString("person", answer.getString("person")).putString("company", answer.getString("company")).putString("n", key.getString("n")).putString("e", key.getString("e"))
            .putLong("from", from).putBoolean("paused", answer.getBoolean("paused")).commit()
    }

    fun addSent(reports: List<Report>) {
        val all = JSONArray()
        reports.sortedByDescending { it.call.startedAt }.forEach {
            all.put(JSONObject().put("number", it.call.number).put("type", it.call.type.name).put("at", it.call.startedAt).put("seconds", it.call.seconds))
        }
        val old = sent
        for (i in 0 until old.length()) {
            if (all.length() < 100) all.put(old.getJSONObject(i))
        }
        prefs.edit().putString("sent", all.toString()).commit()
    }

    fun clear() {
        prefs.edit().clear().commit()
    }

    private fun map(name: String): Map<String, String> {
        val json = JSONObject(prefs.getString(name, null) ?: "{}")
        return json.keys().asSequence().associateWith { json.getString(it) }
    }

    private fun put(name: String, value: Map<String, String>) {
        prefs.edit().putString(name, JSONObject(value).toString()).commit()
    }
}
