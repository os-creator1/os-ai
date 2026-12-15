package com.motiongrove.mobile.calls

import android.content.Context
import android.telecom.CallAudioState
import android.telecom.Connection

/** The Telecom side of one call. It only forwards what the system or a car/headset asks to [CallEngine]. */
internal class MgConnection(private val app: Context, private val callId: String) : Connection() {
    init {
        connectionProperties = PROPERTY_SELF_MANAGED
        connectionCapabilities = CAPABILITY_MUTE
        audioModeIsVoip = true
    }

    override fun onShowIncomingCallUi() { CallEngine.onShowUi(app) }
    override fun onAnswer() { CallEngine.answer(app, callId) }
    override fun onAnswer(videoState: Int) { CallEngine.answer(app, callId) }
    override fun onReject() { CallEngine.decline(app, callId) }
    override fun onDisconnect() { CallEngine.hangup(app, callId) }
    override fun onAbort() { CallEngine.hangup(app, callId) }
    @Suppress("OVERRIDE_DEPRECATION")
    override fun onCallAudioStateChanged(state: CallAudioState?) { CallEngine.onAudioState(state) }
}
