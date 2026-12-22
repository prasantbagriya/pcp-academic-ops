# PCP Academic Ops (`scheduler.app`) — Store Listing Checklist

## 1. App Identity & URLs (Already Live & Verified)
- **App Name:** PCP Academic Ops
- **Package Name (Android) / Bundle ID (iOS):** `scheduler.app`
- **Production URL:** `https://scheduler.coachingsinsikar.com` (HTTP → HTTPS `301` enforced)
- **Privacy Policy URL:** `https://scheduler.coachingsinsikar.com/privacy-policy/`
- **Terms of Service URL:** `https://scheduler.coachingsinsikar.com/terms-of-service/`
- **Support URL:** `https://scheduler.coachingsinsikar.com/support/`
- **Account Deletion URL (Play Console & App Store):** `https://scheduler.coachingsinsikar.com/delete-account/`
- **Digital Asset Links:** `https://scheduler.coachingsinsikar.com/.well-known/assetlinks.json` (auto-activates when `ANDROID_APP_SHA256_FINGERPRINTS` is set in `backend/.env`)
- **iOS Universal Links:** `https://scheduler.coachingsinsikar.com/.well-known/apple-app-site-association` (auto-activates when `APPLE_TEAM_ID` is set in `backend/.env`)

## 2. Store Graphic Assets (Ready in Repo)
- **App Store Icon (`1024×1024`, 24-bit RGB, no alpha):** `frontend/public/icon-1024.png`
- **Play Store Icon (`512×512`, 24-bit RGB):** `frontend/public/icon-512.png`
- **Adaptive / Maskable Icon (`512×512` safe-zone):** `frontend/public/icon-maskable-512.png`
- **Play Store Feature Graphic (`1024×500`):** `mobile/store-assets/play-feature-graphic-1024x500.png`
- **Screenshots Needed:** Capture 2–4 real phone screenshots (`1080×1920` Android / `1290×2796` iOS) + optional tablet screenshot showing Login, Teacher Schedule, OCS Matrix, and Lecture Plans.

## 3. Secrets & Console Files to Add Locally (Never Commit!)
1. **Firebase (`peh-management`):**
   - Download Android `google-services.json` → place at `mobile/android/app/google-services.json` (git-ignored).
   - Download iOS `GoogleService-Info.plist` → place at `mobile/ios/App/App/GoogleService-Info.plist` (git-ignored).
   - Download Service Account JSON → set `FIREBASE_SERVICE_ACCOUNT_JSON` on live server `backend/.env` so `fcm_v1_ready` becomes `true`.
   - Enable **India (`+91`) SMS region** under Firebase Authentication → Settings → SMS Region Policy if Forgot Password SMS OTP is tested during review.
2. **Android Signing & Deep Links:**
   - Generate or locate release upload keystore (`*.jks` — keep outside git / git-ignored).
   - Add Play App Signing SHA-256 fingerprint to live `backend/.env`:
     ```env
     ANDROID_APP_SHA256_FINGERPRINTS=XX:XX:...
     ```
   - Build signed release bundle:
     ```powershell
     cd e:\Apps\Software\mobile\android
     .\gradlew.bat bundleRelease
     ```
3. **iOS Signing & Distribution (macOS + Xcode required):**
   - Add Apple Developer Team ID to live `backend/.env`:
     ```env
     APPLE_TEAM_ID=XXXXXXXXXX
     ```
   - Open `mobile/ios/App/App.xcworkspace` in Xcode on macOS (or Codemagic / GitHub Actions macOS runner), add Push Notifications + Associated Domains (`applinks:scheduler.coachingsinsikar.com`) capabilities, archive & upload via TestFlight.
   - **Recommended for internal staff apps:** Use **Apple Business Manager (Custom App)** or **Unlisted App Distribution** to reduce Guideline 4.2 (public WebView rejection) risk.

## 4. Data Safety (Google Play) & App Privacy (Apple) Answers
- **Collected Data Types:**
  - Name, Email Address, Phone Number, Employee/Faculty ID (`App Functionality`, `Account Management`)
  - Optional Profile Photo (`App Functionality`, client-compressed < 20 KB)
  - Device Push Tokens (`FCM` / Web Push — `App Functionality`)
  - Optional In-App Support Diagnostics / Screenshots (`App Functionality`, `Diagnostics`)
  - Aggregated App Telemetry (`Firebase Analytics`, Measurement ID `G-KX0D1SQ9KD` — `Analytics`, no cross-app ad tracking)
- **Data Sold / Shared with Ads:** **No** (zero ad SDKs).
- **Encryption in Transit:** **Yes** (HTTPS/TLS + HSTS).
- **Account Deletion Mechanism:** Both **in-app** (`Profile → Security & Support → Delete Account`) and **web URL** (`https://scheduler.coachingsinsikar.com/delete-account/`).
- **Permissions Used:** Optional `Notifications` only. No Camera, Microphone, Location, or Contacts permissions.

## 5. Reviewer Demo Account Instructions (Required for Closed Login)
Because public self-registration is disabled:
- Create/assign a dedicated **`TEACHER`** (or `FLOOR_INCHARGE`) demo account **without 2FA OTP** (do NOT give reviewers an `ADMIN_HEAD` account).
- Enter the registered 10-digit mobile number + password in **Play Console → App Access** and **App Store Connect → App Review Information**.
- Confirm the demo account has sample timetable slots & DPR tasks on the active date so reviewers see live functionality immediately.
