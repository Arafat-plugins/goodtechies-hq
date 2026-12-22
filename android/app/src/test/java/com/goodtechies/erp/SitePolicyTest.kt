package com.goodtechies.erp

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

/** Which addresses stay in the app, where it opens, and what the file picker asks for. */
class SitePolicyTest {

    @Test
    fun `goodERP itself stays inside`() {
        assertTrue(SitePolicy.isInside("https://erp.goodtechies.com/"))
        assertTrue(SitePolicy.isInside("https://erp.goodtechies.com/messages?conversation=12"))
        assertTrue(SitePolicy.isInside("https://ERP.goodtechies.com/files/3?signature=x"))
        assertTrue(SitePolicy.isInside("https://erp.goodtechies.com:443/holidays"))
    }

    @Test
    fun `everything else opens outside`() {
        assertFalse(SitePolicy.isInside("http://erp.goodtechies.com/"))
        assertFalse(SitePolicy.isInside("https://goodtechies.com/"))
        assertFalse(SitePolicy.isInside("https://erp.goodtechies.com.evil.example/"))
        assertFalse(SitePolicy.isInside("https://evil.example/?next=https://erp.goodtechies.com/"))
        assertFalse(SitePolicy.isInside("https://erp.goodtechies.com:8443/"))
        assertFalse(SitePolicy.isInside("https://meet.google.com/abc-defg-hij"))
        assertFalse(SitePolicy.isInside("mailto:someone@example.com"))
        assertFalse(SitePolicy.isInside("tel:+8801700000000"))
        assertFalse(SitePolicy.isInside("javascript:alert(1)"))
        assertFalse(SitePolicy.isInside(""))
        assertFalse(SitePolicy.isInside(null))
        assertFalse(SitePolicy.isInside("not a url at all"))
    }

    @Test
    fun `the app opens a goodERP link it is handed, and the home page otherwise`() {
        assertEquals("https://erp.goodtechies.com/holidays", SitePolicy.startUrl("https://erp.goodtechies.com/holidays"))
        assertEquals(SitePolicy.SITE_URL, SitePolicy.startUrl("https://evil.example/"))
        assertEquals(SitePolicy.SITE_URL, SitePolicy.startUrl(null))
    }

    @Test
    fun `a notification can only open goodERP`() {
        assertEquals("https://erp.goodtechies.com/messages?conversation=12", SitePolicy.siteUrl("/messages?conversation=12"))
        assertEquals(SitePolicy.SITE_URL, SitePolicy.siteUrl("//evil.example/x"))
        assertEquals(SitePolicy.SITE_URL, SitePolicy.siteUrl("https://evil.example/"))
        assertEquals(SitePolicy.SITE_URL, SitePolicy.siteUrl(null))
    }

    @Test
    fun `the picker asks for the input's types, or anything when an extension is named`() {
        assertEquals(listOf("image/*"), SitePolicy.mimeTypes(arrayOf("image/*")))
        assertEquals(listOf("image/jpeg", "image/png"), SitePolicy.mimeTypes(arrayOf("image/jpeg, image/png")))
        assertEquals(emptyList<String>(), SitePolicy.mimeTypes(arrayOf(".pdf,image/*")))
        assertEquals(emptyList<String>(), SitePolicy.mimeTypes(arrayOf("")))
        assertEquals(emptyList<String>(), SitePolicy.mimeTypes(null))
        assertEquals(emptyList<String>(), SitePolicy.mimeTypes(arrayOf("*/*")))
    }

    @Test
    fun `the camera is offered for images and for anything, not for audio only`() {
        assertTrue(SitePolicy.offersCamera(emptyList()))
        assertTrue(SitePolicy.offersCamera(listOf("image/*")))
        assertTrue(SitePolicy.offersCamera(listOf("image/png", "application/pdf")))
        assertFalse(SitePolicy.offersCamera(listOf("audio/*")))
        assertFalse(SitePolicy.offersCamera(listOf("application/pdf")))
    }
}
