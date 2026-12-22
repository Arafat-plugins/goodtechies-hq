package com.goodtechies.erp

import java.net.URI

/**
 * Which addresses are goodERP and stay inside the app, and where a tap should land.
 *
 * Pure Kotlin (no Android types), so the rules are unit-tested on the JVM (SitePolicyTest).
 */
object SitePolicy {
    const val HOST = "erp.goodtechies.com"
    const val SITE_URL = "https://$HOST/"

    /** goodERP itself: https, this host, the default port. Everything else opens outside the app. */
    fun isInside(url: String?): Boolean {
        if (url.isNullOrBlank()) return false
        val uri = runCatching { URI(url) }.getOrNull() ?: return false
        return uri.scheme.equals("https", ignoreCase = true) &&
            uri.host.equals(HOST, ignoreCase = true) &&
            (uri.port == -1 || uri.port == 443)
    }

    /** Where the app opens: a goodERP link it was handed (app link, notification), else the home page. */
    fun startUrl(url: String?): String = if (url != null && isInside(url)) url else SITE_URL

    /**
     * A notification's `url` is a path the server sends ("/messages?conversation=12"). Anything that
     * is not a plain site path — a full address, a protocol-relative "//other.host" — opens the home
     * page instead, so a notification can only ever open goodERP.
     */
    fun siteUrl(path: String?): String {
        if (path == null || !path.startsWith("/") || path.startsWith("//")) return SITE_URL
        return SITE_URL.dropLast(1) + path
    }

    /**
     * The MIME types a file input asks for, or an empty list for "anything". An `accept` that names
     * an extension (".pdf") cannot be turned into a MIME type, so the whole list falls back to
     * anything — the page checks the type again when the file arrives.
     */
    fun mimeTypes(accept: Array<String>?): List<String> {
        val types = accept.orEmpty()
            .flatMap { it.split(',') }
            .map { it.trim().lowercase() }
            .filter { it.isNotEmpty() }
        if (types.isEmpty() || types.any { !it.contains('/') } || types.contains("*/*")) return emptyList()
        return types.distinct()
    }

    /** Whether the picker should offer the camera: the input takes images (or anything). */
    fun offersCamera(mimeTypes: List<String>): Boolean =
        mimeTypes.isEmpty() || mimeTypes.any { it == "image/*" || it.startsWith("image/") }
}
