package app.packo.calls

import android.Manifest
import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Typeface
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.provider.Settings
import android.text.InputType
import android.text.format.DateUtils
import android.view.View
import android.view.ViewGroup.LayoutParams.MATCH_PARENT
import android.view.ViewGroup.LayoutParams.WRAP_CONTENT
import android.widget.Button
import android.widget.CheckBox
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView
import org.json.JSONException
import java.io.IOException
import java.util.concurrent.Executors

/** The whole app: agree and pair, allow the call history, choose the SIM, then see what was sent. */
class MainActivity : Activity() {
    private lateinit var store: Store
    private lateinit var history: CallHistory
    private lateinit var page: LinearLayout
    private val background = Executors.newSingleThreadExecutor()
    private var server = ""
    private var code = ""
    private var notice: String? = null
    private var agreed = false
    private var choosingSim = false

    /** Copies what was typed into [server] and [code], so it is still there after a look at Packo. */
    private var keepForm: () -> Unit = {}

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        store = Store(this)
        history = CallHistory(this)
        page = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(dp(20), dp(20), dp(20), dp(32))
        }
        setContentView(ScrollView(this).apply {
            // Keeps the page clear of the status bar, the navigation bar and the keyboard.
            fitsSystemWindows = true
            isFillViewport = true
            addView(page, MATCH_PARENT, WRAP_CONTENT)
        })
        readLink(intent)
        if (store.paired && !store.paused) Work.start(this)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        readLink(intent)
    }

    override fun onResume() {
        super.onResume()
        show()
    }

    override fun onPause() {
        keepForm()
        super.onPause()
    }

    override fun onDestroy() {
        background.shutdown()
        super.onDestroy()
    }

    /** A scanned picture only fills in the form. The person still reads the text, checks the address and presses the button. */
    private fun readLink(intent: Intent?) {
        val link = intent?.data ?: return
        if (link.scheme == "packo-calls" && link.isHierarchical) {
            server = link.getQueryParameter("server").orEmpty()
            code = link.getQueryParameter("code").orEmpty()
        }
    }

    private fun show() {
        keepForm = {}
        page.removeAllViews()
        text(getString(R.string.app_name), 24f, bold = true)
        notice?.let { text(it, bold = true) }
        when {
            !store.paired -> showPairing()
            !history.allowed -> showPermission()
            store.sim == null || choosingSim -> showSims()
            else -> showHome()
        }
    }

    private fun showPairing() {
        text(getString(R.string.consent_title), 18f, bold = true)
        listOf(R.string.consent_1, R.string.consent_2, R.string.consent_3, R.string.consent_4, R.string.consent_5).forEach { text("•  " + getString(it)) }
        val agree = CheckBox(this).apply { setText(R.string.agree); textSize = 16f }
        add(agree)
        val address = field(R.string.address, server, InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_VARIATION_URI)
        address.setHint(R.string.address_hint)
        val typed = field(R.string.code, code, InputType.TYPE_CLASS_TEXT or InputType.TYPE_TEXT_FLAG_CAP_CHARACTERS or InputType.TYPE_TEXT_FLAG_NO_SUGGESTIONS)
        text(getString(R.string.code_help))
        keepForm = {
            server = address.text.toString()
            code = typed.text.toString()
            agreed = agree.isChecked
        }
        val button = button(R.string.pair) {
            keepForm()
            val safe = serverAddress(server)
            if (safe == null) {
                notice = getString(R.string.bad_address)
                show()
            } else {
                work({ store.pair(safe, Api(safe, null).pair(code, phoneName(), version())) }) {
                    code = ""
                    agreed = false
                    Work.start(this)
                }
            }
        }
        agree.isChecked = agreed
        button.isEnabled = agreed
        agree.setOnCheckedChangeListener { _, on -> button.isEnabled = on }
    }

    private fun showPermission() {
        text(getString(R.string.permission_title), 18f, bold = true)
        text(getString(R.string.permission_text))
        button(R.string.permission_button) { requestPermissions(arrayOf(Manifest.permission.READ_CALL_LOG), 1) }
        button(R.string.permission_settings) { openSettings() }
        button(R.string.unpair) { askUnpair() }
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        val granted = grantResults.firstOrNull() == PackageManager.PERMISSION_GRANTED
        notice = if (granted) null else getString(R.string.permission_denied)
        if (granted && store.paired) Work.start(this)
        show()
    }

    private fun showSims() {
        text(getString(R.string.sim_title), 18f, bold = true)
        text(getString(R.string.sim_text))
        val sims = history.sims(System.currentTimeMillis())
        if (sims.isEmpty()) text(getString(R.string.sim_none), bold = true)
        sims.forEachIndexed { i, sim ->
            // SIM calls are logged by the phone itself. Calling apps log under their own name.
            val label = if (sim.key.startsWith("|") || "phone" in sim.key.substringBefore('/')) getString(R.string.sim_line, i + 1, sim.calls, time(sim.lastAt), sim.lastNumber ?: getString(R.string.hidden))
            else getString(R.string.sim_other, sim.calls, time(sim.lastAt))
            add(Button(this).apply {
                text = label
                isAllCaps = false
                setOnClickListener {
                    store.sim = sim.key
                    choosingSim = false
                    notice = null
                    Work.now(this@MainActivity)
                    show()
                }
            })
        }
        button(R.string.sim_refresh) { show() }
        if (choosingSim) button(R.string.cancel) { choosingSim = false; show() }
    }

    private fun showHome() {
        text(getString(if (store.paused) R.string.home_paused else R.string.home_on), 20f, bold = true)
        text(getString(R.string.home_who, store.person, store.company))
        if (store.paused) text(getString(R.string.paused_text))
        else text(if (store.lastCheck > 0) getString(R.string.home_last, time(store.lastCheck)) else getString(R.string.home_never))
        store.problem?.let { text(getString(R.string.home_problem, it), bold = true) }

        if (!store.paused) button(R.string.send_now) { work({ Sync.run(this) }) }
        button(if (store.paused) R.string.resume else R.string.pause) { if (store.paused) resume() else pause() }
        button(R.string.change_sim) { choosingSim = true; show() }
        button(R.string.unpair) { askUnpair() }

        text(getString(R.string.sent_title), 18f, bold = true)
        val sent = store.sent
        if (sent.length() == 0) text(getString(R.string.sent_none))
        for (i in 0 until sent.length()) {
            val call = sent.getJSONObject(i)
            val type = when (call.getString("type")) {
                CallType.OUTGOING.name -> R.string.sent_outgoing
                CallType.INCOMING.name -> R.string.sent_incoming
                else -> R.string.sent_missed
            }
            text(getString(type) + " " + call.optString("number") + "\n" + time(call.getLong("at")) + ", " + DateUtils.formatElapsedTime(call.getLong("seconds")))
        }
        text(getString(R.string.battery_text))
        button(R.string.permission_settings) { openSettings() }
    }

    /** Stops at once on this phone, even when Packo cannot be told yet. */
    private fun pause() {
        store.paused = true
        Work.stop(this)
        work({ store.about(Api(store.server!!, store.token).pause(true)) })
    }

    private fun resume() {
        val now = System.currentTimeMillis()
        work({ store.about(Api(store.server!!, store.token).pause(false), notBefore = now) }) { Work.start(this) }
    }

    private fun askUnpair() {
        AlertDialog.Builder(this).setMessage(R.string.unpair_ask).setNegativeButton(R.string.cancel, null).setPositiveButton(R.string.unpair) { _, _ ->
            val api = Api(store.server!!, store.token)
            Work.stop(this)
            store.clear()
            background.execute {
                val told = try {
                    api.unpair()
                    true
                } catch (e: Refused) {
                    e.status == 401
                } catch (e: IOException) {
                    false
                }
                runOnUiThread {
                    notice = if (told) null else getString(R.string.unpair_failed)
                    if (!isDestroyed) show()
                }
            }
        }.show()
    }

    /** Runs [task] away from the screen, then shows the page again with any problem. */
    private fun work(task: () -> Unit, after: () -> Unit = {}) {
        notice = null
        keepForm = {}
        page.removeAllViews()
        text(getString(R.string.working), 18f)
        val wasPaired = store.paired
        background.execute {
            val problem: String? = try {
                task()
                null
            } catch (e: Refused) {
                if (e.status == 401) store.clear()
                e.message
            } catch (e: IOException) {
                getString(R.string.offline)
            } catch (e: JSONException) {
                e.message
            }
            runOnUiThread {
                if (isDestroyed) return@runOnUiThread
                notice = if (wasPaired && !store.paired) getString(R.string.no_longer_paired) else problem
                if (problem == null) after()
                show()
            }
        }
    }

    private fun openSettings() = startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null)))

    private fun phoneName(): String = "${Build.MANUFACTURER} ${Build.MODEL}".trim().take(80)

    private fun version(): String = packageManager.getPackageInfo(packageName, 0).versionName.orEmpty()

    private fun time(at: Long): CharSequence = DateUtils.formatDateTime(this, at, DateUtils.FORMAT_SHOW_DATE or DateUtils.FORMAT_SHOW_TIME or DateUtils.FORMAT_ABBREV_MONTH)

    private fun dp(value: Int): Int = (value * resources.displayMetrics.density).toInt()

    private fun add(view: View) = page.addView(view, LinearLayout.LayoutParams(MATCH_PARENT, WRAP_CONTENT).apply { topMargin = dp(10) })

    private fun text(value: String, size: Float = 16f, bold: Boolean = false) = add(TextView(this).apply {
        text = value
        textSize = size
        if (bold) setTypeface(typeface, Typeface.BOLD)
    })

    private fun field(label: Int, value: String, type: Int): EditText {
        val box = EditText(this).apply {
            id = View.generateViewId()
            inputType = type
            setText(value)
        }
        add(TextView(this).apply { setText(label); textSize = 14f; labelFor = box.id })
        add(box)
        return box
    }

    private fun button(label: Int, press: () -> Unit): Button {
        val button = Button(this).apply {
            setText(label)
            isAllCaps = false
            minimumHeight = dp(48)
            setOnClickListener { press() }
        }
        add(button)
        return button
    }
}
