package com.motiongrove.mobile.calls

import android.telephony.PhoneNumberUtils
import java.util.Locale

internal object Format {
    fun number(raw: String): String {
        if (raw.isBlank()) return "Unknown number"
        return try { PhoneNumberUtils.formatNumber(raw, Locale.getDefault().country) ?: raw } catch (_: Throwable) { raw }
    }

    /** Contact name when there is a real one, otherwise the formatted number. */
    fun displayName(name: String?, number: String): String {
        val n = name?.trim().orEmpty()
        return if (n.isNotEmpty() && n != number) n else number(number)
    }

    fun initials(name: String?, number: String): String {
        val n = name?.trim().orEmpty()
        val letters = n.split(Regex("\\s+")).filter { it.isNotEmpty() && it[0].isLetter() }.take(2).joinToString("") { it[0].uppercase() }
        return if (letters.isNotEmpty()) letters else "#"
    }
}
