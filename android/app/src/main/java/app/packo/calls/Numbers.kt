package app.packo.calls

import java.net.URI
import java.net.URISyntaxException

/** The last ten digits, which is how Packo compares numbers. Null for hidden numbers and short service numbers. */
fun phoneKey(number: String?): String? {
    val digits = number.orEmpty().filter { it in '0'..'9' }
    return if (digits.length < 10) null else digits.takeLast(10)
}

/** Turns what a person typed into "https://host", or null when it is not a safe address. */
fun serverAddress(typed: String): String? {
    val text = typed.trim().trimEnd('/')
    if (text.isEmpty() || text.any { it.isWhitespace() }) return null
    val uri = try {
        URI(if ("://" in text) text else "https://$text")
    } catch (e: URISyntaxException) {
        return null
    }
    val host = uri.host ?: return null
    val plain = uri.userInfo == null && uri.path.isNullOrEmpty() && uri.query == null && uri.fragment == null
    if (!uri.scheme.equals("https", ignoreCase = true) || !plain) return null
    return "https://" + host.lowercase() + (if (uri.port > 0) ":${uri.port}" else "")
}
