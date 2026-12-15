package com.motiongrove.mobile.calls

import android.net.Uri
import android.telecom.Connection
import android.telecom.ConnectionRequest
import android.telecom.DisconnectCause
import android.telecom.ConnectionService
import android.telecom.PhoneAccountHandle
import android.telecom.TelecomManager

class MgConnectionService : ConnectionService() {
    override fun onCreateIncomingConnection(account: PhoneAccountHandle?, request: ConnectionRequest?): Connection {
        val extras = request?.extras
        val id = extras?.getString(TelecomGlue.EXTRA_CALL_ID)
            ?: extras?.getBundle(TelecomManager.EXTRA_INCOMING_CALL_EXTRAS)?.getString(TelecomGlue.EXTRA_CALL_ID)
            ?: CallEngine.current?.takeIf { it.connection == null }?.callId
        val entry = CallEngine.current
        if (id == null || entry == null || entry.callId != id) {
            return Connection.createFailedConnection(DisconnectCause(DisconnectCause.REJECTED))
        }
        val c = MgConnection(applicationContext, id)
        val address: Uri? = request?.address
        if (address != null) c.setAddress(address, TelecomManager.PRESENTATION_ALLOWED)
        c.setCallerDisplayName(entry.name ?: entry.number, TelecomManager.PRESENTATION_ALLOWED)
        c.setRinging()
        CallEngine.attach(id, c)
        return c
    }

    override fun onCreateIncomingConnectionFailed(account: PhoneAccountHandle?, request: ConnectionRequest?) {
        val id = request?.extras?.getString(TelecomGlue.EXTRA_CALL_ID)
            ?: request?.extras?.getBundle(TelecomManager.EXTRA_INCOMING_CALL_EXTRAS)?.getString(TelecomGlue.EXTRA_CALL_ID)
            ?: CallEngine.current?.callId
        if (id != null) CallEngine.onTelecomFailed(applicationContext, id)
    }
}
