package com.motiongrove.mobile.calls

import android.telephony.PhoneNumberUtils
import java.util.Locale

internal object Format {
    fun number(raw: String): String {
        if (raw.isBlank()) return "Unknown number"
        val d = raw.trim()
        // +1 (833) 640-6767 for US/Canada numbers whatever the phone's region; other numbers keep the platform's formatting.
        Regex("^\\+1(\\d{3})(\\d{3})(\\d{4})$").matchEntire(d)?.let { return "+1 (${it.groupValues[1]}) ${it.groupValues[2]}-${it.groupValues[3]}" }
        return try { PhoneNumberUtils.formatNumber(raw, Locale.getDefault().country) ?: raw } catch (_: Throwable) { raw }
    }

    /** Contact name when there is a real one, otherwise the formatted number. */
    fun displayName(name: String?, number: String): String {
        val n = name?.trim().orEmpty()
        if (n.isEmpty() && number.isBlank()) return "Incoming call" // the server has not named the caller yet: never a made-up number
        return if (n.isNotEmpty() && n != number) n else number(number)
    }

    fun initials(name: String?, number: String): String {
        val n = name?.trim().orEmpty()
        val letters = n.split(Regex("\\s+")).filter { it.isNotEmpty() && it[0].isLetter() }.take(2).joinToString("") { it[0].uppercase() }
        return if (letters.isNotEmpty()) letters else if (number.isBlank()) "?" else "#"
    }
}
