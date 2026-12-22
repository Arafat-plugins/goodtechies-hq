package com.goodtechies.erp

import android.Manifest
import android.app.Application
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Looper
import android.view.ViewGroup
import android.webkit.PermissionRequest
import android.webkit.WebView
import androidx.test.core.app.ApplicationProvider
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.android.controller.ActivityController
import org.robolectric.annotation.Config

/**
 * The app's one screen (1.0.7): where it opens, and how it answers the page's microphone request
 * — the fix for "voice messages cannot be sent from the app".
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class MainActivityTest {

    private var controller: ActivityController<MainActivity>? = null

    /** As on a phone that has already answered the first-run "Allow notifications?" prompt. */
    @Before
    fun notificationsAlreadyAnswered() {
        shadowOf(ApplicationProvider.getApplicationContext<Application>()).grantPermissions(Manifest.permission.POST_NOTIFICATIONS)
    }

    @After
    fun close() {
        controller?.pause()?.stop()?.destroy()
    }

    private fun open(intent: Intent = Intent(Intent.ACTION_MAIN)): MainActivity {
        controller = Robolectric.buildActivity(MainActivity::class.java, intent).setup()
        shadowOf(Looper.getMainLooper()).idle()
        return controller!!.get()
    }

    private fun webOf(activity: MainActivity): WebView =
        activity.findViewById<ViewGroup>(android.R.id.content).getChildAt(0) as WebView

    /** A page's media request, recording what the app answered. */
    private class FakeRequest(private val origin: String, private val wanted: Array<String>) : PermissionRequest() {
        var granted: Array<String>? = null
        var denied = false
        override fun getOrigin(): Uri = Uri.parse(origin)
        override fun getResources(): Array<String> = wanted
        override fun grant(resources: Array<String>) { granted = resources }
        override fun deny() { denied = true }
    }

    private fun grantMicrophone() {
        shadowOf(ApplicationProvider.getApplicationContext<Application>()).grantPermissions(Manifest.permission.RECORD_AUDIO)
    }

    @Test
    fun `opens goodERP in its own WebView`() {
        val web = webOf(open())
        assertEquals(SitePolicy.SITE_URL, shadowOf(web).lastLoadedUrl)
        assertTrue(web.settings.javaScriptEnabled)
        assertTrue(web.settings.domStorageEnabled)
        assertFalse(web.settings.allowFileAccess)
        assertTrue(web.settings.userAgentString.contains("goodERP-Android/"))
    }

    @Test
    fun `opens the goodERP page a link or notification points at`() {
        val intent = Intent(Intent.ACTION_VIEW, Uri.parse("https://erp.goodtechies.com/messages?conversation=7"))
        assertEquals("https://erp.goodtechies.com/messages?conversation=7", shadowOf(webOf(open(intent))).lastLoadedUrl)
    }

    @Test
    fun `never opens another site inside the app`() {
        val intent = Intent(Intent.ACTION_VIEW, Uri.parse("https://evil.example/"))
        assertEquals(SitePolicy.SITE_URL, shadowOf(webOf(open(intent))).lastLoadedUrl)
    }

    @Test
    fun `gives goodERP the microphone once Android allows it`() {
        grantMicrophone()
        val web = webOf(open())
        val request = FakeRequest("https://erp.goodtechies.com/", arrayOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE))

        shadowOf(web).webChromeClient!!.onPermissionRequest(request)
        shadowOf(Looper.getMainLooper()).idle()

        assertEquals(listOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE), request.granted?.toList())
    }

    @Test
    fun `asks Android for the microphone the first time, then answers the page`() {
        val activity = open()
        val request = FakeRequest("https://erp.goodtechies.com/", arrayOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE))

        shadowOf(webOf(activity)).webChromeClient!!.onPermissionRequest(request)
        shadowOf(Looper.getMainLooper()).idle()

        val asked = shadowOf(activity).lastRequestedPermission
        assertNotNull(asked)
        assertEquals(listOf(Manifest.permission.RECORD_AUDIO), asked!!.requestedPermissions.toList())
        assertNull(request.granted)

        grantMicrophone()
        activity.onRequestPermissionsResult(asked.requestCode, asked.requestedPermissions, intArrayOf(PackageManager.PERMISSION_GRANTED))

        assertEquals(listOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE), request.granted?.toList())
    }

    @Test
    fun `an interrupted prompt is not treated as a refusal`() {
        val activity = open()
        val request = FakeRequest("https://erp.goodtechies.com/", arrayOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE))

        shadowOf(webOf(activity)).webChromeClient!!.onPermissionRequest(request)
        shadowOf(Looper.getMainLooper()).idle()
        val asked = shadowOf(activity).lastRequestedPermission!!

        activity.onRequestPermissionsResult(asked.requestCode, emptyArray(), IntArray(0))
        shadowOf(Looper.getMainLooper()).idle()

        assertTrue(request.denied)
        assertNull(org.robolectric.shadows.ShadowAlertDialog.getLatestAlertDialog())
    }

    @Test
    fun `a refusal for good explains it and offers goodERP's Android settings`() {
        val activity = open()
        val request = FakeRequest("https://erp.goodtechies.com/", arrayOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE))

        shadowOf(webOf(activity)).webChromeClient!!.onPermissionRequest(request)
        shadowOf(Looper.getMainLooper()).idle()
        val asked = shadowOf(activity).lastRequestedPermission!!

        // "Don't ask again": refused, and Android will not show a rationale any more.
        shadowOf(activity.packageManager).setShouldShowRequestPermissionRationale(Manifest.permission.RECORD_AUDIO, false)
        activity.onRequestPermissionsResult(asked.requestCode, asked.requestedPermissions, intArrayOf(PackageManager.PERMISSION_DENIED))
        shadowOf(Looper.getMainLooper()).idle()

        assertTrue(request.denied)
        val dialog = org.robolectric.shadows.ShadowAlertDialog.getLatestAlertDialog()
        assertNotNull(dialog)
        assertEquals(activity.getString(R.string.microphone_off_title), shadowOf(dialog).title)

        dialog!!.getButton(android.content.DialogInterface.BUTTON_POSITIVE).performClick()
        shadowOf(Looper.getMainLooper()).idle()
        val opened = shadowOf(activity).nextStartedActivity
        assertEquals(android.provider.Settings.ACTION_APPLICATION_DETAILS_SETTINGS, opened.action)
        assertEquals("package:com.goodtechies.erp", opened.dataString)
    }

    @Test
    fun `refuses the microphone to any other site, and the camera stream to everybody`() {
        grantMicrophone()
        val web = webOf(open())

        val stranger = FakeRequest("https://evil.example/", arrayOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE))
        shadowOf(web).webChromeClient!!.onPermissionRequest(stranger)

        val camera = FakeRequest("https://erp.goodtechies.com/", arrayOf(PermissionRequest.RESOURCE_VIDEO_CAPTURE))
        shadowOf(web).webChromeClient!!.onPermissionRequest(camera)
        shadowOf(Looper.getMainLooper()).idle()

        assertTrue(stranger.denied)
        assertNull(stranger.granted)
        assertTrue(camera.denied)
        assertNull(camera.granted)
    }

    @Test
    fun `a notification opens the app at its page, and never another site`() {
        val context = ApplicationProvider.getApplicationContext<Application>()
        val pending = GoodErpMessagingService.openIntent(context, "/messages?conversation=3", "chat-3")
        val intent = shadowOf(pending).savedIntent

        assertEquals(MainActivity::class.java.name, intent.component?.className)
        assertEquals("https://erp.goodtechies.com/messages?conversation=3", intent.dataString)

        val sneaky = shadowOf(GoodErpMessagingService.openIntent(context, "//evil.example/", "x")).savedIntent
        assertEquals(SitePolicy.SITE_URL, sneaky.dataString)
    }

    @Test
    fun `the manifest asks for the microphone, the audio settings it needs, and not the camera`() {
        val context = ApplicationProvider.getApplicationContext<Application>()
        val info = context.packageManager.getPackageInfo(context.packageName, PackageManager.GET_PERMISSIONS)
        val declared = info.requestedPermissions?.toList().orEmpty()

        assertTrue(declared.contains(Manifest.permission.RECORD_AUDIO))
        // 1.0.8: without it the WebView cannot start the recording ("used by another app").
        assertTrue(declared.contains(Manifest.permission.MODIFY_AUDIO_SETTINGS))
        assertFalse(declared.contains(Manifest.permission.CAMERA))
    }
}
