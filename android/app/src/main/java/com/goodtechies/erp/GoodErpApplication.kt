package com.goodtechies.erp

import android.app.Activity
import android.app.Application
import android.os.Bundle
import android.webkit.CookieManager

/**
 * Keeps the sign-in when the app is swiped away (1.0.4: WebView cookies are written to disk
 * whenever a screen pauses or stops), and knows whether goodERP is on screen, so a notification is
 * not shown for what the person is already looking at.
 */
class GoodErpApplication : Application() {

    companion object {
        private var startedScreens = 0

        fun isInForeground(): Boolean = startedScreens > 0

        fun flushCookies() {
            try {
                CookieManager.getInstance().flush()
            } catch (e: RuntimeException) {
                // No WebView on this device yet: nothing to write.
            }
        }
    }

    override fun onCreate() {
        super.onCreate()
        registerActivityLifecycleCallbacks(object : ActivityLifecycleCallbacks {
            override fun onActivityPaused(activity: Activity) = flushCookies()
            override fun onActivityStopped(activity: Activity) {
                startedScreens = maxOf(0, startedScreens - 1)
                flushCookies()
            }
            override fun onActivityStarted(activity: Activity) {
                startedScreens++
            }
            override fun onActivityCreated(activity: Activity, savedInstanceState: Bundle?) = Unit
            override fun onActivityResumed(activity: Activity) = Unit
            override fun onActivitySaveInstanceState(activity: Activity, outState: Bundle) = Unit
            override fun onActivityDestroyed(activity: Activity) = Unit
        })
    }
}
