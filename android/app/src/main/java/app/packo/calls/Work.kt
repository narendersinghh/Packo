package app.packo.calls

import android.content.Context
import android.provider.CallLog
import androidx.work.BackoffPolicy
import androidx.work.Constraints
import androidx.work.Data
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequest
import androidx.work.PeriodicWorkRequest
import androidx.work.WorkManager
import androidx.work.Worker
import androidx.work.WorkerParameters
import java.util.concurrent.TimeUnit

/** Runs [Sync] in the background, now or when the phone is online again. */
class SyncWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result = if (Sync.run(applicationContext) == Sync.Outcome.TRY_AGAIN) Result.retry() else Result.success()
}

/** Starts when the call history changes, so a call reaches Packo about a minute after it ends. */
class WatchWorker(context: Context, params: WorkerParameters) : Worker(context, params) {
    override fun doWork(): Result {
        Work.now(applicationContext)
        // This kind of work runs once, so it sets up the next one under the other name.
        Work.watch(applicationContext, if (inputData.getString("name") == "watch-a") "watch-b" else "watch-a")
        return Result.success()
    }
}

object Work {
    private val online = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()

    fun start(context: Context) {
        val every = PeriodicWorkRequest.Builder(SyncWorker::class.java, 1, TimeUnit.HOURS).setConstraints(online).setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 1, TimeUnit.MINUTES).build()
        val work = WorkManager.getInstance(context)
        work.enqueueUniquePeriodicWork("hourly", ExistingPeriodicWorkPolicy.UPDATE, every)
        work.cancelUniqueWork("watch-b")
        watch(context, "watch-a")
        now(context)
    }

    fun now(context: Context) {
        val once = OneTimeWorkRequest.Builder(SyncWorker::class.java).setConstraints(online).setBackoffCriteria(BackoffPolicy.EXPONENTIAL, 30, TimeUnit.SECONDS).build()
        WorkManager.getInstance(context).enqueueUniqueWork("now", ExistingWorkPolicy.REPLACE, once)
    }

    internal fun watch(context: Context, name: String) {
        val changed = Constraints.Builder().addContentUriTrigger(CallLog.Calls.CONTENT_URI, true)
            .setTriggerContentUpdateDelay(15, TimeUnit.SECONDS).setTriggerContentMaxDelay(60, TimeUnit.SECONDS).build()
        val once = OneTimeWorkRequest.Builder(WatchWorker::class.java).setConstraints(changed).setInputData(Data.Builder().putString("name", name).build()).build()
        WorkManager.getInstance(context).enqueueUniqueWork(name, ExistingWorkPolicy.REPLACE, once)
    }

    fun stop(context: Context) {
        val work = WorkManager.getInstance(context)
        listOf("hourly", "now", "watch-a", "watch-b").forEach { work.cancelUniqueWork(it) }
    }
}
