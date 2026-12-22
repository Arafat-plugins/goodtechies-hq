package com.goodtechies.erp

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import com.google.firebase.messaging.FirebaseMessagingService
import com.google.firebase.messaging.RemoteMessage

/**
 * Receives goodERP's pushes from Firebase and shows them in the phone's notification shade
 * (1.0.6), whether the app is open, in the background or closed.
 *
 * The server sends data only (title, body, url, tag, category — the same fields as Web Push), so the
 * notification is drawn here and looks the same in every state. Tapping it opens goodERP at that
 * chat or page. One notification per chat: a new message replaces the last one.
 */
class GoodErpMessagingService : FirebaseMessagingService() {

    companion object {
        const val CHANNEL_MESSAGES = "messages"
        const val CHANNEL_ALERTS = "alerts"

        fun show(context: Context, data: Map<String, String>) {
            if (Build.VERSION.SDK_INT >= 33 &&
                ContextCompat.checkSelfPermission(context, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
            ) {
                return
            }
            // The person is looking at goodERP in the app right now: it already shows it there.
            if (GoodErpApplication.isInForeground()) return

            val title = data.value("title", "goodERP")
            val body = data.value("body", "")
            val tag = data.value("tag", "goodERP")
            val isMessage = data["category"] == "messages"

            ensureChannels(context)

            val notification = NotificationCompat.Builder(context, if (isMessage) CHANNEL_MESSAGES else CHANNEL_ALERTS)
                .setSmallIcon(R.drawable.ic_notification)
                .setColor(ContextCompat.getColor(context, R.color.brand))
                .setContentTitle(title)
                .setContentText(body)
                .setStyle(NotificationCompat.BigTextStyle().bigText(body))
                .setAutoCancel(true)
                .setPriority(NotificationCompat.PRIORITY_HIGH)
                .setCategory(if (isMessage) NotificationCompat.CATEGORY_MESSAGE else NotificationCompat.CATEGORY_REMINDER)
                .setContentIntent(openIntent(context, data["url"], tag))
                .build()

            NotificationManagerCompat.from(context).notify(tag, 0, notification)
        }

        /** Opens the app at the notification's page — goodERP only (`SitePolicy.siteUrl`). */
        fun openIntent(context: Context, url: String?, tag: String): PendingIntent {
            val intent = Intent(Intent.ACTION_VIEW, Uri.parse(SitePolicy.siteUrl(url)), context, MainActivity::class.java)
                .addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP)
            return PendingIntent.getActivity(
                context,
                tag.hashCode(),
                intent,
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
            )
        }

        fun ensureChannels(context: Context) {
            if (Build.VERSION.SDK_INT < 26) return
            val manager = context.getSystemService(NotificationManager::class.java) ?: return
            manager.createNotificationChannel(
                NotificationChannel(CHANNEL_MESSAGES, context.getString(R.string.channel_messages), NotificationManager.IMPORTANCE_HIGH),
            )
            manager.createNotificationChannel(
                NotificationChannel(CHANNEL_ALERTS, context.getString(R.string.channel_alerts), NotificationManager.IMPORTANCE_HIGH),
            )
        }

        private fun Map<String, String>.value(key: String, fallback: String): String =
            this[key]?.takeIf { it.isNotEmpty() } ?: fallback
    }

    override fun onNewToken(token: String) = AppPush.rememberToken(token)

    override fun onMessageReceived(message: RemoteMessage) = show(this, message.data)
}
