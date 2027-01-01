# PCP Academic Ops (`scheduler.app`) — Store Listing Checklist

## 1. App Identity & URLs (Already Live & Verified)
- **App Name:** PCP Academic Ops
- **Package Name (Android) / Bundle ID (iOS):** `scheduler.app` (`versionName`: `1.0.11` / `versionCode`: `15` on Android; `MARKETING_VERSION`: `1.0.0` / `CURRENT_PROJECT_VERSION`: `1` on iOS — sync before iOS release)
- **Production URL:** `https://scheduler.coachingsinsikar.com` (HTTP → HTTPS `301` enforced)
- **Privacy Policy URL:** `https://scheduler.coachingsinsikar.com/privacy-policy/`
- **Terms of Service URL:** `https://scheduler.coachingsinsikar.com/terms-of-service/`
- **Support URL:** `https://scheduler.coachingsinsikar.com/support/`
- **Account Deletion URL (Play Console & App Store 5.1.1(v)):** `https://scheduler.coachingsinsikar.com/delete-account/`
- **Digital Asset Links:** `https://scheduler.coachingsinsikar.com/.well-known/assetlinks.json` (auto-activates when `ANDROID_APP_SHA256_FINGERPRINTS` is set in `backend/.env`)
- **iOS Universal Links:** `https://scheduler.coachingsinsikar.com/.well-known/apple-app-site-association` (auto-activates when `APPLE_TEAM_ID` is set in `backend/.env`)

## 2. Policy Alignment Verified in Repo (Google Play & Apple App Store)
- **Google Play Target API (Aug 2026 Mandate):** `compileSdkVersion = 36`, `targetSdkVersion = 36` (Android 16) in `mobile/android/variables.gradle`.
- **Google Play 16 KB Page Size:** Zero native `.so` binaries inside the Android bundle (`NO_NATIVE_SO_FILES`).
- **Android Security Hardening:** `allowBackup="false"`, `dataExtractionRules` (cloud backup & device transfer excluded), `usesCleartextTraffic="false"`, explicit `network_security_config.xml` (`cleartextTrafficPermitted="false"`), least-privilege permissions only (`INTERNET`, `ACCESS_NETWORK_STATE`, `POST_NOTIFICATIONS`, `USE_BIOMETRIC`).
- **iOS Privacy Manifest (`PrivacyInfo.xcprivacy`):** Added and linked in `mobile/ios/App/App.xcodeproj/project.pbxproj` (`NSPrivacyTracking = false`, `NSPrivacyCollectedDataTypes` aligned with `/privacy-policy/`, `NSPrivacyAccessedAPITypes`: `UserDefaults` `CA92.1` + `FileTimestamp` `C617.1`).
- **iOS Export & Push Compliance:** `ITSAppUsesNonExemptEncryption = false`, `UIBackgroundModes: ["remote-notification"]`, `IPHONEOS_DEPLOYMENT_TARGET = 15.0` (synced in `Podfile` & `project.pbxproj`), `ios.scheme = "App"` matching Xcode target, `MARKETING_VERSION = 1.0.0`.
- **App Completeness (`offline.html`):** Retry button navigates back to `https://scheduler.coachingsinsikar.com/` instead of reloading the local error page.
- **No Ad SDKs / No Tracking:** Zero advertising libraries; Firebase Analytics (`G-KX0D1SQ9KD`) disclosed in `/privacy-policy/` and `PrivacyInfo.xcprivacy`.
- **Account Deletion (Play & Apple 5.1.1(v)):** Both in-app (`Profile → Security & Support → Delete Account`) and public web URL (`/delete-account/`) with email fallback (`prasantbagariya@gmail.com`).

## 3. Store Graphic Assets (Ready in Repo)
- **App Store Icon (`1024×1024`, 24-bit RGB, no alpha):** `frontend/public/icon-1024.png` & `mobile/ios/App/App/Assets.xcassets/AppIcon.appiconset/AppIcon-512@2x.png`
- **Play Store Icon (`512×512`, 24-bit RGB, no alpha):** `frontend/public/icon-512.png`
- **Adaptive / Maskable Icon (`512×512`, 24-bit RGB, safe-zone):** `frontend/public/icon-maskable-512.png`
- **Play Store Feature Graphic (`1024×500`, 24-bit RGB):** `mobile/store-assets/play-feature-graphic-1024x500.png`
- **Screenshots Needed:** Capture 2–4 real phone screenshots (`1080×1920` Android / `1290×2796` iOS) + optional tablet screenshot showing Login, Teacher Schedule, OCS Matrix, and Lecture Plans.

## 4. Owner-Only Files, Signing & Store Console Steps (Never Commit Secrets!)
1. **Firebase (`peh-management`):**
   - Download Android `google-services.json` → place at `mobile/android/app/google-services.json` (git-ignored).
   - Download iOS `GoogleService-Info.plist` → place at `mobile/ios/App/App/GoogleService-Info.plist` (git-ignored).
   - Download Service Account JSON → set `FIREBASE_SERVICE_ACCOUNT_JSON` on live server `backend/.env` so `fcm_v1_ready` becomes `true`.
   - Enable **India (`+91`) SMS region** under Firebase Authentication → Settings → SMS Region Policy if Forgot Password SMS OTP is tested during review.
2. **Android Signing & Deep Links:**
   - Generate or locate release upload keystore (`*.jks` — keep outside git / git-ignored) and sign the `.aab` in Android Studio or Gradle before uploading to Play Console.
   - Add Play App Signing SHA-256 fingerprint to live `backend/.env`:
     ```env
     ANDROID_APP_SHA256_FINGERPRINTS=XX:XX:...
     ```
   - Build release bundle:
     ```powershell
     cd e:\Apps\Software\mobile\android
     .\gradlew.bat bundleRelease --no-daemon
     ```
3. **iOS Build, Signing & Distribution (macOS + Xcode 26+ / iOS 26 SDK required):**
   - Add Apple Developer Team ID to live `backend/.env`:
     ```env
     APPLE_TEAM_ID=XXXXXXXXXX
     ```
   - Run `pod install` inside `mobile/ios/App/` on macOS (or CI macOS runner), open `App.xcworkspace` in **Xcode 26+** (required by App Store Connect in 2026), enable **Push Notifications** and **Associated Domains** (`applinks:scheduler.coachingsinsikar.com`), archive & upload via TestFlight.
   - **Guideline 4.2 (Minimum Functionality) Note:** Because the shell loads `https://scheduler.coachingsinsikar.com` via `server.url` and the web frontend does not yet invoke native Capacitor JS plugins directly, **Apple Business Manager (Custom App)** or **Unlisted App Distribution** is strongly recommended for internal staff distribution. For public App Store listing, wire native plugins (`@capacitor/push-notifications`, `@capacitor/haptics`, `@capacitor/network`, `@capacitor/app`) in `frontend/` first.

## 5. Data Safety (Google Play) & App Privacy (Apple) Answers
- **Collected Data Types:**
  - Name, Email Address, Phone Number, Employee/Faculty ID (`App Functionality`, `Linked to User`)
  - Optional Profile Photo / Support Screenshot (`App Functionality`, `Linked to User`)
  - Device Push Tokens (`FCM` / Web Push — `App Functionality`, `Linked to User`)
  - Optional In-App Support Diagnostics (`Other Diagnostic Data` — `App Functionality`, `Linked to User`)
  - Aggregated App Telemetry (`Product Interaction` via Firebase Analytics `G-KX0D1SQ9KD` — `Analytics`, `Not Linked`, no tracking)
- **Data Sold / Shared with Ads:** **No** (zero ad SDKs).
- **Encryption in Transit:** **Yes** (HTTPS/TLS + HSTS).
- **Account Deletion Mechanism:** Both **in-app** (`Profile → Security & Support → Delete Account`) and **web URL** (`https://scheduler.coachingsinsikar.com/delete-account/`).
- **Permissions Used:** Optional `Notifications` only. No Camera, Microphone, Location, or Contacts permissions.

## 6. Reviewer Demo Account Instructions (Required for Closed Login)
Because public self-registration is disabled:
- Create/assign a dedicated **`TEACHER`** (or `FLOOR_INCHARGE`) demo account **without 2FA OTP** (do NOT give reviewers an `ADMIN_HEAD` account).
- Enter the registered 10-digit mobile number + password in **Play Console → App Access** and **App Store Connect → App Review Information**.
- Confirm the demo account has sample timetable slots & DPR tasks on the active date so reviewers see live functionality immediately.
