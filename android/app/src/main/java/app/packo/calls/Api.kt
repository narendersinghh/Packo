package app.packo.calls

import android.util.Base64
import org.json.JSONArray
import org.json.JSONException
import org.json.JSONObject
import java.io.IOException
import java.net.HttpURLConnection
import java.net.URL

/** Packo answered, but not with yes. */
class Refused(val status: Int, message: String) : IOException(message)

/** The addresses of Packo that this app uses. docs/CALL_TRACKER.md describes them. */
class Api(private val server: String, private val token: String?) {
    class Answer(val status: Int, val body: JSONObject, val etag: String?)

    private fun ask(method: String, path: String, body: JSONObject? = null, etag: String? = null): Answer {
        val http = URL("$server/device/v1/$path").openConnection() as HttpURLConnection
        try {
            http.requestMethod = method
            http.connectTimeout = 15_000
            http.readTimeout = 30_000
            // The token is for this address only.
            http.instanceFollowRedirects = false
            http.setRequestProperty("Accept", "application/json")
            token?.let { http.setRequestProperty("Authorization", "Bearer $it") }
            etag?.let { http.setRequestProperty("If-None-Match", it) }
            if (body != null) {
                http.doOutput = true
                http.setRequestProperty("Content-Type", "application/json")
                http.outputStream.use { it.write(body.toString().toByteArray(Charsets.UTF_8)) }
            }
            val status = http.responseCode
            val stream = if (status >= 400) http.errorStream else http.inputStream
            val text = stream?.use { it.readBytes().toString(Charsets.UTF_8) }.orEmpty()
            val json = try {
                if (text.isBlank()) JSONObject() else JSONObject(text)
            } catch (e: JSONException) {
                throw Refused(status, "This address does not answer like Packo ($status).")
            }
            if (status !in 200..299 && status != 304) throw Refused(status, json.optString("message").ifEmpty { "Packo answered with $status." })
            return Answer(status, json, http.getHeaderField("ETag"))
        } finally {
            http.disconnect()
        }
    }

    fun pair(code: String, phone: String, version: String): JSONObject = ask("POST", "pair", JSONObject().put("code", code).put("name", phone).put("app_version", version)
        .put("consent", true).put("consent_version", CONSENT_VERSION)).body

    fun pause(paused: Boolean): JSONObject = ask("POST", "pause", JSONObject().put("paused", paused)).body

    fun unpair() {
        ask("DELETE", "pair")
    }

    /** Sends hidden values and gives back the signed ones, in the same order. */
    fun check(values: List<ByteArray>): List<ByteArray> {
        val list = JSONArray()
        values.forEach { list.put(Base64.encodeToString(it, Base64.NO_WRAP)) }
        val signed = ask("POST", "check", JSONObject().put("values", list)).body.getJSONArray("values")
        return (0 until signed.length()).map { Base64.decode(signed.getString(it), Base64.DEFAULT) }
    }

    /** The tags of the leads, or null when nothing changed since [etag]. */
    fun leads(etag: String?): Answer? = ask("GET", "leads", etag = etag).takeIf { it.status != 304 }

    /** Returns the ids that Packo has dealt with, and what it did with each. */
    fun send(reports: List<Report>): Map<String, String> {
        val list = JSONArray()
        reports.forEach {
            list.put(JSONObject().put("id", it.id).put("tag", it.tag).put("type", it.call.type.wire).put("started_at", it.call.startedAt).put("duration_sec", it.call.seconds))
        }
        val results = ask("POST", "calls", JSONObject().put("calls", list)).body.getJSONObject("results")
        return results.keys().asSequence().associateWith { results.getString(it) }
    }

    companion object {
        /** The text in strings.xml that the person agrees to. */
        const val CONSENT_VERSION = 1
    }
}
