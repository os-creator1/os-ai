package com.motiongrove.mobile.calls

import android.content.Context
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * A short, persistent trail of what the native call layer did (push received, call service started or refused, and why). Written from
 * native code that runs before any JavaScript, so it survives a process that is frozen or removed. Holds no names, numbers, ids or tokens.
 */
internal object Crumbs {
    private const val PREFS = "mg_calls_crumbs"
    private const val KEY = "trail"
    private const val MAX = 90
    private val lock = Any()
    private val clock = SimpleDateFormat("HH:mm:ss.SSS", Locale.US)

    fun add(ctx: Context, text: String) {
        try {
            synchronized(lock) {
                val p = ctx.applicationContext.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
                val old = p.getString(KEY, "") ?: ""
                val lines = if (old.isEmpty()) mutableListOf() else old.split("\n").toMutableList()
                lines.add(clock.format(Date()) + " " + text.take(100).replace("\n", " "))
                while (lines.size > MAX) lines.removeAt(0)
                p.edit().putString(KEY, lines.joinToString("\n")).apply()
            }
        } catch (_: Throwable) { /* diagnostics only */ }
    }

    fun all(ctx: Context): List<String> = try {
        synchronized(lock) {
            val s = ctx.applicationContext.getSharedPreferences(PREFS, Context.MODE_PRIVATE).getString(KEY, "") ?: ""
            if (s.isEmpty()) emptyList() else s.split("\n")
        }
    } catch (_: Throwable) { emptyList() }

    fun why(t: Throwable): String = t.javaClass.simpleName + (t.message?.let { ": " + it.take(60).replace(Regex("[0-9]{5,}"), "#") } ?: "")
}
