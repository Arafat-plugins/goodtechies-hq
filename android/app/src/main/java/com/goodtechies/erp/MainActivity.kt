package com.goodtechies.erp

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.app.AlertDialog
import android.app.DownloadManager
import android.content.ActivityNotFoundException
import android.content.Intent
import android.content.pm.ApplicationInfo
import android.content.pm.PackageManager
import android.content.res.Configuration
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Environment
import android.provider.MediaStore
import android.provider.Settings
import android.view.View
import android.view.WindowInsetsController
import android.webkit.CookieManager
import android.webkit.PermissionRequest
import android.webkit.URLUtil
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceRequest
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.Toast
import androidx.core.content.ContextCompat
import androidx.core.content.FileProvider
import java.io.File

/**
 * The goodERP app: one screen, the live site in the app's own WebView (1.0.7, December 2026 issue
 * list phase 3).
 *
 * Until 1.0.6 the app handed the site to Chrome (a Trusted Web Activity) and fell back to a bare
 * WebView when Chrome did not open within 8 seconds. On the phones that ended up in that fallback,
 * a voice note could not be recorded ("Chrome blocks it and there is no option to turn it on") and
 * nothing could be attached ("no option appears"): the fallback screen answered neither the
 * microphone request nor the file picker. This screen answers both, every time:
 *
 * - **Microphone** — the page's request is granted only to goodERP itself, after Android's own
 *   permission. Refused for good, the app says so and offers Android's settings for goodERP.
 * - **Files and photos** — the page's file input opens Android's picker (several files when the
 *   input allows it), with the camera offered beside it for an image input.
 * - **Downloads** — through Android's Download manager, carrying the sign-in cookie, because a
 *   goodERP file link is checked against the signed-in person on every fetch.
 * - Links to other sites (a Meet link, a client's website, mail, phone) open outside the app.
 *
 * Every screen still comes live from the server, so a deploy reaches the app with no new APK.
 */
class MainActivity : Activity() {

    companion object {
        private const val FILE_REQUEST = 41
        private const val MICROPHONE_REQUEST = 42
        private const val NOTIFICATION_REQUEST = 43
        private const val PREFS = "goodERP"
        private const val ASKED_NOTIFICATIONS = "asked_notifications"
    }

    private lateinit var web: WebView

    /** The page's open file input, waiting for the picker. Always answered, or the input stops working. */
    private var fileCallback: ValueCallback<Array<Uri>>? = null
    private var cameraPhoto: File? = null

    /** The page's microphone request, waiting for Android's permission. */
    private var pendingMicrophone: PermissionRequest? = null

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)

        if (applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE != 0) {
            WebView.setWebContentsDebuggingEnabled(true)
        }

        web = WebView(this)
        setContentView(web)
        paintSystemBars()

        web.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            // The message chimes play without a tap first, as they do in Chrome.
            mediaPlaybackRequiresUserGesture = false
            allowFileAccess = false
            allowContentAccess = true
            mixedContentMode = android.webkit.WebSettings.MIXED_CONTENT_NEVER_ALLOW
            setSupportMultipleWindows(false)
            userAgentString = "$userAgentString goodERP-Android/${appVersion()}"
        }

        CookieManager.getInstance().apply {
            setAcceptCookie(true)
            setAcceptThirdPartyCookies(web, false)
        }

        web.webViewClient = SiteClient()
        web.webChromeClient = PageChrome()
        web.setDownloadListener { url, userAgent, contentDisposition, mimeType, _ ->
            download(url, userAgent, contentDisposition, mimeType)
        }

        if (savedInstanceState == null || web.restoreState(savedInstanceState) == null) {
            web.loadUrl(SitePolicy.startUrl(intent?.dataString))
        }

        askForNotificationsOnce()
        AppPush.start(this)
    }

    /** A notification tap or a goodERP link while the app is already open. */
    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        setIntent(intent)
        intent.dataString?.let { web.loadUrl(SitePolicy.startUrl(it)) }
    }

    @Deprecated("Kept for Android 12 and older; the WebView's own history comes first.")
    override fun onBackPressed() {
        if (web.canGoBack()) {
            web.goBack()
        } else {
            @Suppress("DEPRECATION")
            super.onBackPressed()
        }
    }

    override fun onResume() {
        super.onResume()
        web.onResume()
    }

    override fun onPause() {
        web.onPause()
        GoodErpApplication.flushCookies()
        super.onPause()
    }

    override fun onSaveInstanceState(outState: Bundle) {
        super.onSaveInstanceState(outState)
        web.saveState(outState)
    }

    override fun onDestroy() {
        fileCallback?.onReceiveValue(null)
        fileCallback = null
        pendingMicrophone?.deny()
        pendingMicrophone = null
        web.destroy()
        super.onDestroy()
    }

    /* ------------------------------------------------------------------ navigation */

    private inner class SiteClient : WebViewClient() {
        override fun shouldOverrideUrlLoading(view: WebView, request: WebResourceRequest): Boolean {
            val url = request.url.toString()
            if (SitePolicy.isInside(url)) return false
            openOutside(request.url)
            return true
        }
    }

    private fun openOutside(uri: Uri) {
        try {
            startActivity(Intent(Intent.ACTION_VIEW, uri).addCategory(Intent.CATEGORY_BROWSABLE))
        } catch (e: ActivityNotFoundException) {
            Toast.makeText(this, getString(R.string.no_app_for_link), Toast.LENGTH_SHORT).show()
        }
    }

    /* ------------------------------------------------------------------ microphone and files */

    private inner class PageChrome : WebChromeClient() {

        override fun onPermissionRequest(request: PermissionRequest) {
            runOnUiThread { answerMediaRequest(request) }
        }

        override fun onPermissionRequestCanceled(request: PermissionRequest) {
            if (pendingMicrophone == request) pendingMicrophone = null
        }

        override fun onShowFileChooser(
            webView: WebView,
            filePathCallback: ValueCallback<Array<Uri>>,
            fileChooserParams: FileChooserParams,
        ): Boolean {
            // Only one picker at a time: answer the previous input before opening a new one.
            fileCallback?.onReceiveValue(null)
            fileCallback = filePathCallback
            return openPicker(fileChooserParams)
        }
    }

    /**
     * Only the microphone, and only for goodERP: the site records voice notes and never asks for the
     * camera stream, so anything else is refused.
     */
    private fun answerMediaRequest(request: PermissionRequest) {
        val wantsMicrophone = request.resources.contains(PermissionRequest.RESOURCE_AUDIO_CAPTURE)
        if (!wantsMicrophone || !SitePolicy.isInside(request.origin?.toString())) {
            request.deny()
            return
        }
        if (hasPermission(Manifest.permission.RECORD_AUDIO)) {
            request.grant(arrayOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE))
            return
        }
        pendingMicrophone?.deny()
        pendingMicrophone = request
        requestPermissions(arrayOf(Manifest.permission.RECORD_AUDIO), MICROPHONE_REQUEST)
    }

    private fun openPicker(params: WebChromeClient.FileChooserParams): Boolean {
        val types = SitePolicy.mimeTypes(params.acceptTypes)

        val pick = Intent(Intent.ACTION_GET_CONTENT).apply {
            addCategory(Intent.CATEGORY_OPENABLE)
            type = types.singleOrNull() ?: "*/*"
            if (types.size > 1) putExtra(Intent.EXTRA_MIME_TYPES, types.toTypedArray())
            if (params.mode == WebChromeClient.FileChooserParams.MODE_OPEN_MULTIPLE) {
                putExtra(Intent.EXTRA_ALLOW_MULTIPLE, true)
            }
        }

        val chooser = Intent.createChooser(pick, getString(R.string.choose_file))
        cameraIntent(types)?.let { chooser.putExtra(Intent.EXTRA_INITIAL_INTENTS, arrayOf(it)) }

        return try {
            startActivityForResult(chooser, FILE_REQUEST)
            true
        } catch (e: ActivityNotFoundException) {
            fileCallback?.onReceiveValue(null)
            fileCallback = null
            false
        }
    }

    /**
     * "Take a photo" beside the files, for an input that takes images. The app does not declare the
     * CAMERA permission, so Android lets the camera app take the picture without asking.
     */
    private fun cameraIntent(types: List<String>): Intent? {
        if (!SitePolicy.offersCamera(types)) return null
        val intent = Intent(MediaStore.ACTION_IMAGE_CAPTURE)
        if (intent.resolveActivity(packageManager) == null) return null

        val folder = File(cacheDir, "camera").apply { mkdirs() }
        val photo = File(folder, "photo-${System.currentTimeMillis()}.jpg")
        cameraPhoto = photo
        val uri = FileProvider.getUriForFile(this, "$packageName.fileprovider", photo)

        return intent.putExtra(MediaStore.EXTRA_OUTPUT, uri)
            .addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION or Intent.FLAG_GRANT_READ_URI_PERMISSION)
    }

    @Deprecated("startActivityForResult keeps this screen free of extra libraries.")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        if (requestCode != FILE_REQUEST) {
            @Suppress("DEPRECATION")
            super.onActivityResult(requestCode, resultCode, data)
            return
        }

        val picked = mutableListOf<Uri>()
        if (resultCode == RESULT_OK) {
            val clip = data?.clipData
            if (clip != null) {
                for (i in 0 until clip.itemCount) clip.getItemAt(i).uri?.let(picked::add)
            } else {
                data?.data?.let(picked::add)
            }
            val photo = cameraPhoto
            if (picked.isEmpty() && photo != null && photo.length() > 0) {
                picked.add(FileProvider.getUriForFile(this, "$packageName.fileprovider", photo))
            }
        }
        cameraPhoto = null

        fileCallback?.onReceiveValue(if (picked.isEmpty()) null else picked.toTypedArray())
        fileCallback = null
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        if (requestCode != MICROPHONE_REQUEST) return

        val request = pendingMicrophone ?: return
        pendingMicrophone = null

        // No answer at all: the prompt was interrupted (Android shows one at a time — the first-run
        // notifications prompt, say). Nothing was refused, so nothing to explain: the next tap asks again.
        if (grantResults.isEmpty()) {
            request.deny()
            return
        }

        if (grantResults.first() == PackageManager.PERMISSION_GRANTED) {
            request.grant(arrayOf(PermissionRequest.RESOURCE_AUDIO_CAPTURE))
            return
        }

        request.deny()
        // Refused with "Don't ask again" (or by policy): Android will not ask any more, so say where
        // it is switched back on instead of failing silently.
        if (!shouldShowRequestPermissionRationale(Manifest.permission.RECORD_AUDIO)) {
            AlertDialog.Builder(this)
                .setTitle(R.string.microphone_off_title)
                .setMessage(R.string.microphone_off_message)
                .setPositiveButton(R.string.open_settings) { _, _ -> openAppSettings() }
                .setNegativeButton(android.R.string.cancel, null)
                .show()
        }
    }

    private fun openAppSettings() {
        try {
            startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.fromParts("package", packageName, null)))
        } catch (e: ActivityNotFoundException) {
            startActivity(Intent(Settings.ACTION_SETTINGS))
        }
    }

    /* ------------------------------------------------------------------ downloads */

    private fun download(url: String, userAgent: String?, contentDisposition: String?, mimeType: String?) {
        if (!SitePolicy.isInside(url)) {
            openOutside(Uri.parse(url))
            return
        }
        val name = URLUtil.guessFileName(url, contentDisposition, mimeType)
        try {
            val request = DownloadManager.Request(Uri.parse(url))
                .addRequestHeader("Cookie", CookieManager.getInstance().getCookie(url) ?: "")
                .addRequestHeader("User-Agent", userAgent ?: web.settings.userAgentString)
                .setTitle(name)
                .setMimeType(mimeType)
                .setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED)
            if (Build.VERSION.SDK_INT >= 29) {
                request.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, name)
            } else {
                // Android 9 and older need a storage permission for the public folder; the app's own
                // Downloads folder needs none, and the notification still opens the file.
                request.setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, name)
            }
            ContextCompat.getSystemService(this, DownloadManager::class.java)?.enqueue(request)
            Toast.makeText(this, getString(R.string.downloading, name), Toast.LENGTH_SHORT).show()
        } catch (e: RuntimeException) {
            Toast.makeText(this, getString(R.string.download_failed), Toast.LENGTH_SHORT).show()
        }
    }

    /* ------------------------------------------------------------------ notifications */

    /** Android 13+: ask once, at the first start. Settings → Apps → goodERP turns it on later. */
    private fun askForNotificationsOnce() {
        if (Build.VERSION.SDK_INT < 33 || hasPermission(Manifest.permission.POST_NOTIFICATIONS)) return
        val prefs = getSharedPreferences(PREFS, MODE_PRIVATE)
        if (prefs.getBoolean(ASKED_NOTIFICATIONS, false)) return
        prefs.edit().putBoolean(ASKED_NOTIFICATIONS, true).apply()
        requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), NOTIFICATION_REQUEST)
    }

    /* ------------------------------------------------------------------ small things */

    private fun hasPermission(permission: String): Boolean =
        ContextCompat.checkSelfPermission(this, permission) == PackageManager.PERMISSION_GRANTED

    private fun appVersion(): String = try {
        packageManager.getPackageInfo(packageName, 0).versionName ?: "?"
    } catch (e: PackageManager.NameNotFoundException) {
        "?"
    }

    /** The status and navigation bars in the site's own background, light or dark with the phone. */
    @Suppress("DEPRECATION")
    private fun paintSystemBars() {
        val night = resources.configuration.uiMode and Configuration.UI_MODE_NIGHT_MASK == Configuration.UI_MODE_NIGHT_YES
        val colour = ContextCompat.getColor(this, if (night) R.color.bar_dark else R.color.bar)
        window.statusBarColor = colour
        window.navigationBarColor = colour
        web.setBackgroundColor(colour)

        if (Build.VERSION.SDK_INT >= 30) {
            val light = WindowInsetsController.APPEARANCE_LIGHT_STATUS_BARS or WindowInsetsController.APPEARANCE_LIGHT_NAVIGATION_BARS
            window.insetsController?.setSystemBarsAppearance(if (night) 0 else light, light)
        } else {
            var flags = window.decorView.systemUiVisibility
            flags = if (night) flags and View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR.inv() else flags or View.SYSTEM_UI_FLAG_LIGHT_STATUS_BAR
            if (Build.VERSION.SDK_INT >= 26) {
                flags = if (night) flags and View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR.inv() else flags or View.SYSTEM_UI_FLAG_LIGHT_NAVIGATION_BAR
            }
            window.decorView.systemUiVisibility = flags
        }
    }
}
