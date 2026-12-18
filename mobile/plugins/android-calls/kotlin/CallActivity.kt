package com.motiongrove.mobile.calls

import android.app.Activity
import android.content.Context
import android.content.Intent
import android.graphics.Color
import android.graphics.Typeface
import android.graphics.drawable.GradientDrawable
import android.os.Build
import android.os.Bundle
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.view.WindowManager
import android.widget.Chronometer
import android.widget.FrameLayout
import android.widget.ImageView
import android.widget.LinearLayout
import android.widget.TextView
import android.os.SystemClock
import com.motiongrove.mobile.R

/**
 * MotionGrove's own incoming / ongoing call screen. It shows over the lock screen, and its entire state comes from [CallEngine]: when
 * the call is gone it closes itself, so a finished call can never leave a ringing screen behind.
 */
class CallActivity : Activity() {
    // The approved call design (same values as the app's call screens: mobile/src/screens/callUi.tsx).
    private val brand = Color.parseColor("#B4514A")
    private val green = Color.parseColor("#2FA36B")
    private val red = Color.parseColor("#E0473B")
    private val dark = Color.parseColor("#1E1413")
    private val darkMid = Color.parseColor("#2A1A18")
    private val darkGlow = Color.parseColor("#4A2724")

    private lateinit var business: TextView
    private lateinit var avatarText: TextView
    private lateinit var nameView: TextView
    private lateinit var numberView: TextView
    private lateinit var status: TextView
    private lateinit var timer: Chronometer
    private lateinit var ringRow: LinearLayout
    private lateinit var activeRow: LinearLayout
    private lateinit var muteBtn: View
    private lateinit var speakerBtn: View
    private lateinit var btBtn: View

    private val listener: () -> Unit = { render() }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O_MR1) {
            setShowWhenLocked(true)
            setTurnScreenOn(true)
        } else {
            @Suppress("DEPRECATION")
            window.addFlags(WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON)
        }
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        setContentView(buildUi())
        handle(intent)
        render()
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        handle(intent)
        render()
    }

    override fun onStart() { super.onStart(); CallEngine.addListener(listener); render() }
    override fun onStop() { CallEngine.removeListener(listener); super.onStop() }

    private fun handle(i: Intent?) {
        if (i?.action == CallNotifications.ACTION_ANSWER) {
            val id = i.getStringExtra(CallNotifications.EXTRA_CALL_ID)
            if (id != null) CallEngine.answer(this, id)
            i.action = null
        }
    }

    // ---------- UI ----------

    private fun dp(v: Int) = (v * resources.displayMetrics.density).toInt()

    private fun circle(color: Int): GradientDrawable = GradientDrawable().apply { shape = GradientDrawable.OVAL; setColor(color) }

    private fun ring(argb: Int): GradientDrawable = GradientDrawable().apply { shape = GradientDrawable.OVAL; setColor(Color.TRANSPARENT); setStroke(dp(2), argb) }

    private fun text(size: Float, color: Int, bold: Boolean = false, align: Int = View.TEXT_ALIGNMENT_CENTER) = TextView(this).apply {
        textSize = size; setTextColor(color); textAlignment = align; gravity = Gravity.CENTER
        if (bold) typeface = Typeface.DEFAULT_BOLD
    }

    /** A round icon button with a caption underneath. */
    private fun action(iconRes: Int, label: String, size: Int, bg: Int, onClick: () -> Unit): LinearLayout {
        val box = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER_HORIZONTAL }
        val btn = FrameLayout(this).apply {
            background = circle(bg)
            isClickable = true
            contentDescription = label
            setOnClickListener { onClick() }
            addView(ImageView(context).apply { setImageResource(iconRes); setColorFilter(Color.WHITE) },
                FrameLayout.LayoutParams(dp(size / 2), dp(size / 2), Gravity.CENTER))
        }
        box.addView(btn, LinearLayout.LayoutParams(dp(size), dp(size)))
        box.addView(text(13f, Color.argb(210, 255, 255, 255)).apply { this.text = label }, LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(8) })
        box.tag = btn
        return box
    }

    private fun buildUi(): View {
        val frame = FrameLayout(this).apply { setBackgroundColor(dark) }
        // Two soft discs behind the top of the screen, like the app's call screens.
        for ((color, size) in listOf(darkMid to 520, darkGlow to 320)) {
            frame.addView(View(this).apply { background = circle(color); alpha = if (color == darkMid) 1f else 0.75f },
                FrameLayout.LayoutParams(dp(size), dp(size), Gravity.TOP or Gravity.CENTER_HORIZONTAL).apply { topMargin = -(dp(size) * 62 / 100) })
        }
        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(dp(24), dp(56), dp(24), dp(48))
        }
        frame.addView(root, FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
        business = text(13f, Color.WHITE).apply {
            background = GradientDrawable().apply { cornerRadius = dp(20).toFloat(); setColor(Color.argb(46, 255, 255, 255)) }
            setPadding(dp(16), dp(8), dp(16), dp(8))
        }
        root.addView(business, LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT))
        root.addView(View(this), LinearLayout.LayoutParams(0, 0, 1f).apply { width = 1; height = 0 })

        val avatar = FrameLayout(this).apply { background = circle(brand) }
        avatarText = text(40f, Color.WHITE, true)
        avatar.addView(avatarText, FrameLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT))
        val halo = FrameLayout(this)
        halo.addView(View(this).apply { background = ring(Color.argb(23, 255, 255, 255)) }, FrameLayout.LayoutParams(dp(176), dp(176), Gravity.CENTER))
        halo.addView(View(this).apply { background = ring(Color.argb(46, 255, 255, 255)) }, FrameLayout.LayoutParams(dp(144), dp(144), Gravity.CENTER))
        halo.addView(avatar, FrameLayout.LayoutParams(dp(116), dp(116), Gravity.CENTER))
        root.addView(halo, LinearLayout.LayoutParams(dp(176), dp(176)))

        nameView = text(32f, Color.WHITE, true)
        root.addView(nameView, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(24) })
        numberView = text(17f, Color.argb(190, 255, 255, 255))
        root.addView(numberView, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(6) })
        status = text(16f, Color.argb(220, 255, 255, 255))
        root.addView(status, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(14) })
        timer = Chronometer(this).apply { textSize = 20f; setTextColor(Color.WHITE); gravity = Gravity.CENTER; visibility = View.GONE; typeface = Typeface.DEFAULT_BOLD }
        root.addView(timer, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(14) })

        root.addView(View(this), LinearLayout.LayoutParams(0, 0, 1f).apply { width = 1; height = 0 })
        root.addView(View(this), LinearLayout.LayoutParams(0, 0, 1f).apply { width = 1; height = 0 })

        ringRow = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER }
        ringRow.addView(action(R.drawable.mg_call_end, "Decline", 72, red) { CallEngine.current?.let { CallEngine.decline(this, it.callId) } },
            LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f))
        ringRow.addView(action(R.drawable.mg_call, "Answer", 72, green) { CallEngine.current?.let { CallEngine.answer(this, it.callId) } },
            LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f))
        root.addView(ringRow, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT))

        activeRow = LinearLayout(this).apply { orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER_HORIZONTAL; visibility = View.GONE }
        val toggles = LinearLayout(this).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER }
        muteBtn = action(R.drawable.mg_mic_off, "Mute", 64, Color.argb(31, 255, 255, 255)) { CallEngine.current?.let { CallEngine.setMuted(this, it.callId, !it.muted) } }
        speakerBtn = action(R.drawable.mg_volume_up, "Speaker", 64, Color.argb(31, 255, 255, 255)) { CallEngine.current?.let { CallEngine.setSpeaker(this, !it.speaker) } }
        btBtn = action(R.drawable.mg_bluetooth, "Bluetooth", 64, Color.argb(31, 255, 255, 255)) { CallEngine.current?.let { CallEngine.setBluetooth(!it.bluetooth) } }
        toggles.addView(muteBtn, LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f))
        toggles.addView(speakerBtn, LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f))
        toggles.addView(btBtn, LinearLayout.LayoutParams(0, ViewGroup.LayoutParams.WRAP_CONTENT, 1f))
        activeRow.addView(toggles, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT))
        activeRow.addView(action(R.drawable.mg_call_end, "End call", 78, red) { CallEngine.current?.let { CallEngine.hangup(this, it.callId) } },
            LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT).apply { topMargin = dp(32) })
        root.addView(activeRow, LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.WRAP_CONTENT))
        return frame
    }

    private fun tint(box: View, on: Boolean) {
        val btn = box.tag as? View ?: return
        btn.background = circle(if (on) Color.WHITE else Color.argb(31, 255, 255, 255))
        ((btn as ViewGroup).getChildAt(0) as ImageView).setColorFilter(if (on) Color.parseColor("#1F1A19") else Color.WHITE)
    }

    private fun render() {
        val e = CallEngine.current
        if (e == null) { finishAndRemoveTask(); return }
        business.visibility = if (e.business.isNullOrBlank()) View.GONE else View.VISIBLE
        business.text = "Receiving for ${e.business}"
        val title = Format.displayName(e.name, e.number)
        nameView.text = title
        avatarText.text = Format.initials(e.name, e.number)
        val showNumber = e.number.isNotBlank() && title != Format.number(e.number)
        numberView.visibility = if (showNumber) View.VISIBLE else View.GONE
        numberView.text = Format.number(e.number)
        if (e.state == CallEngine.State.RINGING) {
            status.visibility = View.VISIBLE; status.text = "Incoming call"
            timer.visibility = View.GONE; timer.stop()
            ringRow.visibility = View.VISIBLE; activeRow.visibility = View.GONE
        } else {
            val connecting = e.state == CallEngine.State.ANSWERED
            status.visibility = if (connecting) View.VISIBLE else View.GONE
            status.text = "Connecting…"
            timer.visibility = if (connecting) View.GONE else View.VISIBLE
            if (!connecting) {
                timer.base = SystemClock.elapsedRealtime() - (System.currentTimeMillis() - e.answeredAt)
                timer.start()
            }
            ringRow.visibility = View.GONE; activeRow.visibility = View.VISIBLE
            tint(muteBtn, e.muted); tint(speakerBtn, e.speaker); tint(btBtn, e.bluetooth)
            btBtn.visibility = if (e.bluetoothAvailable) View.VISIBLE else View.GONE
        }
    }
}
