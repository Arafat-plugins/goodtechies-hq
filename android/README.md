# goodERP Android app

The Android app is a small signed **Kotlin** APK that opens https://erp.goodtechies.com full-screen in
**its own WebView** (since 1.0.7). Until 1.0.6 it was a Trusted Web Activity that handed the site to
Chrome, with a bare WebView as the fallback — and on the phones that landed in the fallback, voice
messages and attachments did not work (December 2026 issue list, phase 3).

It contains **no copy of the app**. Every screen, colour, layout, permission and feature comes live
from the Laravel app on the VPS, so:

> **Change the Laravel app → deploy (`bash deploy/deploy.sh` on the VPS) → the Android app shows
> it the next time it opens.** No rebuild, no new APK, nothing to install.

## How it fits together

| Piece | Where | What it does |
| --- | --- | --- |
| APK shell | `android/` | Launcher icon, status-bar colours, the WebView screen (`MainActivity.kt`), notifications |
| Web app manifest | `public/manifest.json` | Name, icons, colours, `display: standalone` |
| Service worker | `public/sw.js` | Shows `public/offline.html` when there is no internet. Caches no app code, so deploys are never stale |
| Digital Asset Links | `public/.well-known/assetlinks.json` | Proves the APK belongs to this site, so goodERP links tapped elsewhere open in the app |
| Guard test | `tests/Unit/PwaShellTest.php` | Fails if any of the files above disappears |

`assetlinks.json` holds the SHA-256 fingerprint of the signing key in `android/keystore/`. They must
match. If you ever change the key, update the fingerprint and deploy.

## When you DO need a new APK

Only when the shell itself changes:

- the launcher icon or the splash image
- the app name on the home screen
- the status-bar / navigation-bar / splash colours (`app/src/main/res/values/colors.xml`)
- the domain (`app/src/main/res/values/strings.xml` and the `<data android:host>` in
  `AndroidManifest.xml`)

Before building, bump **both** `versionCode` (+1) and `versionName` in `app/build.gradle.kts`, or
Android refuses to install it over the old one.

## Building

Needs JDK 17+ and the Android SDK (platform 36). Easiest on Windows: open the `android/` folder in
Android Studio, then **Build → Generate Signed App Bundle / APK** — or from a terminal:

```
cd android
gradlew.bat assembleRelease
```

The APK is written to `android/app/build/outputs/apk/release/app-release.apk`. You can also ask
Claude to rebuild it.

## The signing key — keep it safe

`android/keystore/` (`goodERP-release.jks` + `keystore.properties` with its password) is
**gitignored and must never be pushed** — the GitHub repo is public. Back the folder up somewhere
private (a password manager or an encrypted drive). If it is lost, a new APK cannot update the
installed app: every phone has to uninstall and install fresh, and `assetlinks.json` must get the
new fingerprint.

## The app's one screen (1.0.7, Kotlin)

`app/src/main/java/com/goodtechies/erp/`:

| File | What it does |
| --- | --- |
| `MainActivity.kt` | The WebView. **Microphone**: granted to goodERP only, after Android's own permission; refused for good → a dialog that opens goodERP's Android settings. **Files**: the page's file input opens Android's picker (several files when allowed) with a camera option for images. **Downloads**: Android's Download manager, carrying the sign-in cookie. Links to other sites, mail and phone open outside the app. Back goes back in the page history. |
| `SitePolicy.kt` | Which addresses stay inside (https, erp.goodtechies.com only), where a link or notification opens, which file types the picker asks for |
| `AppPush.kt`, `GoodErpMessagingService.kt`, `GoodErpApplication.kt` | Notifications (Firebase) and keeping the sign-in — the 1.0.6 behaviour, in Kotlin |

The app does **not** declare the CAMERA permission on purpose: without it the picker's "take a photo"
hands the shot to the camera app with nothing to ask. The site never asks for a camera stream.

Tests (Robolectric, a simulated Android): `SitePolicyTest.kt` and `MainActivityTest.kt` — where the
app opens, notification links, the microphone answer (goodERP only, after Android's permission),
and that the manifest asks for the microphone and not the camera. Run before shipping an APK:

```
cd android
gradlew.bat testDebugUnitTest
```

## Dark mode (1.0.5)

The site follows Light / Dark / System. On **System** it asks the browser which the phone wants.
Chrome always answered with the phone's setting, but until 1.0.5 the app's own WebView screen
answered "light" (its theme was Light-only), so the app opened dark or light depending on which
of the two it used that time. Since 1.0.5 the WebView screen's theme is DayNight
(`res/values-v29`, `res/values-v35`), so both answer the same. Since 1.0.7 there is only the WebView. A Light or Dark choice from the
user menu is also saved on the account (`users.theme`), so every browser and device agrees.

## Notifications inside the app (1.0.6, Firebase)

A WebView has no Web Push, so the app has its own notifications through Firebase Cloud Messaging
(since 1.0.6; since 1.0.7 the only kind the app uses):

- `AppPush.kt` asks Firebase for this install's token at every start and writes it as the
  `__Host-gerp_fcm` cookie for erp.goodtechies.com. The server (`RememberAppPushToken`) files it
  under whoever is signed in on the phone; signing out forgets it.
- `GoodErpMessagingService.kt` receives the server's data messages and draws the notification
  (one per chat, tap → that chat). Channels: Messages, Alerts.
- The first start on Android 13+ asks "Allow notifications?" once.

**Two files from the goodERP Firebase project, neither in Git:**

| File | Where | What it is |
| --- | --- | --- |
| `google-services.json` | `android/app/` on the PC that builds the APK | The app's Firebase config. Without it the APK builds, but its notifications stay off. |
| service-account key (`.json`) | on the VPS only, path in `FCM_CREDENTIALS` in `.env` | **Secret.** Lets the server send. Never commit it, never paste it in chat. |

## Installing on a phone

Copy the APK to the phone and open it. Android asks once to allow installs from that source
(Files / Chrome / WhatsApp, whichever opened it). 1.0.7 installs over 1.0.6 and keeps the sign-in
only if it is signed with the same key (`android/keystore/`).

## If a goodERP link opens in the browser instead of the app

The site and the APK are not verified as belonging together. Check, in order:

1. https://erp.goodtechies.com/.well-known/assetlinks.json opens and shows the JSON (deployed?).
2. Its fingerprint matches `apksigner verify --print-certs app-release.apk`.
3. Reinstall the APK — Android caches the verification.
