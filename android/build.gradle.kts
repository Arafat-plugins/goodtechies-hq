plugins {
    id("com.android.application") version "8.9.1" apply false
    // 1.0.7: the app is written in Kotlin (December 2026 issue list, phase 3).
    id("org.jetbrains.kotlin.android") version "2.1.20" apply false
    // Notifications inside the app (Firebase Cloud Messaging), 1.0.6.
    id("com.google.gms.google-services") version "4.4.4" apply false
}
