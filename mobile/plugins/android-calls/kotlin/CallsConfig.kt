package com.motiongrove.mobile.calls

import android.content.Context
import android.content.pm.PackageManager

/**
 * Build-time mode plus the little state native code needs when React Native is not running.
 *
 * mode "self"    = this implementation (Telecom self-managed account, our own call screen). The default.
 * mode "managed" = the earlier react-native-callkeep implementation (system call screen). Nothing in this package acts in that mode.
 */
internal object CallsConfig {
    private const val PREFS = "mg_calls"
    private const val META_MODE = "com.motiongrove.calls.mode"

    fun mode(ctx: Context): String = try {
        @Suppress("DEPRECATION")
        val info = ctx.packageManager.getApplicationInfo(ctx.packageName, PackageManager.GET_META_DATA)
        info.metaData?.getString(META_MODE) ?: "self"
    } catch (e: Exception) { "self" }

    fun selfManaged(ctx: Context): Boolean = mode(ctx) == "self"

    private fun prefs(ctx: Context) = ctx.applicationContext.getSharedPreferences(PREFS, Context.MODE_PRIVATE)

    /** True only while a person is signed in with incoming calls switched on. Signed out => a stray push never rings. */
    fun enabled(ctx: Context): Boolean = prefs(ctx).getBoolean("enabled", false)
    fun business(ctx: Context): String? = prefs(ctx).getString("business", null)

    fun setContext(ctx: Context, business: String?) {
        prefs(ctx).edit().putBoolean("enabled", true).putString("business", business).apply()
    }

    fun clear(ctx: Context) {
        prefs(ctx).edit().putBoolean("enabled", false).remove("business").apply()
    }
}
