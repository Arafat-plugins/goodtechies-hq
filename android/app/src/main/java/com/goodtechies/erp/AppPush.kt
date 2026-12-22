package com.goodtechies.erp

import android.content.Context
import android.util.Log
import android.webkit.CookieManager
import com.google.firebase.FirebaseApp
import com.google.firebase.messaging.FirebaseMessaging

/**
 * The app's own notifications (1.0.6): the Firebase token goes to the server as the
 * `__Host-gerp_fcm` cookie in this app's WebView, which `RememberAppPushToken` files under whoever
 * signs in here. From 1.0.7 the site always runs in that WebView, so this always applies.
 *
 * Without `app/google-services.json` at build time there is no Firebase app, and this does nothing.
 */
object AppPush {
    private const val TAG = "goodERP"
    const val COOKIE = "__Host-gerp_fcm"

    fun isAvailable(context: Context): Boolean = try {
        FirebaseApp.getApps(context).isNotEmpty() || FirebaseApp.initializeApp(context) != null
    } catch (e: RuntimeException) {
        false
    }

    fun start(context: Context) {
        if (!isAvailable(context)) return
        try {
            FirebaseMessaging.getInstance().token
                .addOnSuccessListener { rememberToken(it) }
                .addOnFailureListener { Log.w(TAG, "No Firebase token yet", it) }
        } catch (e: RuntimeException) {
            Log.w(TAG, "Firebase is not available", e)
        }
    }

    fun rememberToken(token: String?) {
        if (token.isNullOrEmpty()) return
        try {
            CookieManager.getInstance().apply {
                setCookie(SitePolicy.SITE_URL, cookieFor(token))
                flush()
            }
        } catch (e: RuntimeException) {
            Log.w(TAG, "Could not store the notification token", e)
        }
    }

    fun cookieFor(token: String): String =
        "$COOKIE=$token; Max-Age=31536000; Path=/; Secure; HttpOnly; SameSite=Lax"
}
