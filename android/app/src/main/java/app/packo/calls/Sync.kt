package app.packo.calls

import android.content.Context
import android.util.Base64
import org.json.JSONException
import java.io.IOException
import java.math.BigInteger

/** Finds the calls with leads and sends them. */
object Sync {
    enum class Outcome { DONE, TRY_AGAIN }

    @Synchronized
    fun run(context: Context): Outcome {
        val store = Store(context)
        val history = CallHistory(context)
        val sim = store.sim
        if (!store.paired || store.paused || sim == null || !history.allowed) return Outcome.DONE
        return try {
            send(store, history, sim, Api(store.server!!, store.token))
            store.problem = null
            store.lastCheck = System.currentTimeMillis()
            Outcome.DONE
        } catch (e: Refused) {
            when (e.status) {
                401 -> { // Removed in Packo.
                    store.clear()
                    Work.stop(context)
                    Outcome.DONE
                }
                409 -> {
                    store.paused = true
                    Outcome.DONE
                }
                else -> {
                    store.problem = e.message
                    if (e.status == 429 || e.status >= 500) Outcome.TRY_AGAIN else Outcome.DONE
                }
            }
        } catch (e: IOException) {
            store.problem = context.getString(R.string.offline)
            Outcome.TRY_AGAIN
        } catch (e: JSONException) {
            store.problem = e.message
            Outcome.TRY_AGAIN
        } catch (e: RuntimeException) {
            // An answer that makes no sense, or the permission was taken away this moment. The hourly check tries again.
            store.problem = e.message ?: e.javaClass.simpleName
            Outcome.DONE
        } finally {
            // Unpaired while this was running: leave nothing behind.
            if (!store.paired) store.clear()
        }
    }

    private fun send(store: Store, history: CallHistory, sim: String, api: Api) {
        val now = System.currentTimeMillis()
        // Nothing older than the window comes back, so what is known about it can go.
        store.done = store.done.filterValues { (it.toLongOrNull() ?: 0L) > now - 2 * Batch.WINDOW_MS }
        val waiting = Batch.waiting(history.since(Batch.oldest(store.countsFrom, now)), sim, store.countsFrom, now, store.done.keys, store.salt)
        if (waiting.isEmpty()) return

        var tags = store.tags.filterKeys { key -> waiting.any { phoneKey(it.number) == key } }
        val blind = Blind(BigInteger(store.keyN, 16), BigInteger(store.keyE, 16))
        try {
            for (numbers in Batch.unknown(waiting, tags).chunked(Batch.SIZE)) {
                val hidden = numbers.map { blind.hide(it) }
                val signed = api.check(hidden.map { it.value })
                if (signed.size != hidden.size) throw Refused(502, "Packo sent an incomplete answer.")
                tags = tags + numbers.indices.associate { i -> numbers[i] to (blind.uncover(hidden[i], signed[i]) ?: throw Refused(502, "Packo's answer could not be checked.")) }
                store.tags = tags
            }
        } catch (e: Refused) {
            // Too many numbers for one day: go on with the ones that are known, and check the rest later.
            if (e.status != 429) throw e
        }
        store.tags = tags

        api.leads(store.leadsEtag)?.let {
            store.leads = it.body.getString("tags")
            store.leadsEtag = it.etag
        }
        val leads = Batch.leads(Base64.decode(store.leads, Base64.DEFAULT))
        for (reports in Batch.matching(waiting, tags, leads, store.salt).chunked(Batch.SIZE)) {
            // The person may have pressed Pause in the meantime.
            if (store.paused || !store.paired) return
            val results = api.send(reports)
            store.done = store.done + reports.filter { it.id in results }.associate { it.id to it.call.startedAt.toString() }
            store.addSent(reports.filter { results[it.id] in setOf("saved", "merged") })
        }
    }
}
