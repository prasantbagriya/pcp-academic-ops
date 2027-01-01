package scheduler.app;

import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.ContentResolver;
import android.content.ContentValues;
import android.content.Context;
import android.content.Intent;
import android.graphics.Color;
import android.graphics.drawable.ColorDrawable;
import android.net.Uri;
import android.net.http.SslError;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.os.SystemClock;
import android.provider.MediaStore;
import android.text.TextUtils;
import android.util.Base64;
import android.util.Log;
import android.view.View;
import android.view.ViewParent;
import android.view.Window;
import android.view.WindowManager;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.SslErrorHandler;
import android.webkit.URLUtil;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.widget.Toast;
import androidx.activity.EdgeToEdge;
import androidx.activity.SystemBarStyle;
import androidx.appcompat.app.AppCompatDelegate;
import androidx.core.content.FileProvider;
import androidx.core.view.WindowCompat;
import androidx.core.view.WindowInsetsControllerCompat;
import androidx.webkit.WebSettingsCompat;
import androidx.webkit.WebViewFeature;
import com.getcapacitor.BridgeActivity;
import com.getcapacitor.BridgeWebViewClient;
import java.io.File;
import java.io.FileOutputStream;
import java.io.OutputStream;
import java.util.Locale;
import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

public class MainActivity extends BridgeActivity {
    private static final String TAG = "PCPWebView";
    private static final String PORTAL_ORIGIN = "https://scheduler.coachingsinsikar.com";
    private static final String PORTAL_URL = PORTAL_ORIGIN + "/";
    private static final String LOGIN_URL = PORTAL_ORIGIN + "/login";
    private static final int MAX_BASE64_DOWNLOAD_LEN = 34_000_000;
    private static final ExecutorService DOWNLOAD_EXECUTOR = Executors.newSingleThreadExecutor();
    private static volatile long lastRenderCrashElapsedMs = 0L;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        AppCompatDelegate.setDefaultNightMode(AppCompatDelegate.MODE_NIGHT_NO);
        EdgeToEdge.enable(
            this,
            SystemBarStyle.light(Color.WHITE, Color.WHITE),
            SystemBarStyle.light(Color.WHITE, Color.WHITE)
        );
        super.onCreate(savedInstanceState);

        if (getSupportActionBar() != null) {
            getSupportActionBar().hide();
        }
        if (getActionBar() != null) {
            getActionBar().hide();
        }

        applyLightSystemBars();

        if (this.bridge == null || this.bridge.getWebView() == null) {
            return;
        }

        WebView webView = this.bridge.getWebView();
        applyLightSystemBars();
        try {
            webView.addJavascriptInterface(new NativeDownloader(webView), "PCPNativeDownloader");
            webView.setDownloadListener((url, userAgent, contentDisposition, mimetype, contentLength) -> {
                if (!isTrustedPortalUrl(url)) {
                    Toast.makeText(this, "Blocked untrusted download link.", Toast.LENGTH_SHORT).show();
                    return;
                }
                try {
                    String safeName = sanitizeFilename(URLUtil.guessFileName(url, contentDisposition, mimetype));
                    String safeMime = sanitizeMimeType(mimetype, safeName);
                    DownloadManager.Request request = new DownloadManager.Request(Uri.parse(url));
                    request.setMimeType(safeMime);
                    String cookies = CookieManager.getInstance().getCookie(url);
                    if (cookies != null && !cookies.isEmpty()) {
                        request.addRequestHeader("Cookie", cookies);
                    }
                    if (userAgent != null && !userAgent.isEmpty()) {
                        request.addRequestHeader("User-Agent", userAgent);
                    }
                    request.setTitle(safeName);
                    request.setDescription("Downloading from PCP Academic Ops");
                    request.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                        request.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, safeName);
                    } else {
                        request.setDestinationInExternalFilesDir(this, Environment.DIRECTORY_DOWNLOADS, safeName);
                    }
                    DownloadManager dm = (DownloadManager) getSystemService(Context.DOWNLOAD_SERVICE);
                    if (dm != null) {
                        dm.enqueue(request);
                        Toast.makeText(this, "Downloading " + safeName, Toast.LENGTH_SHORT).show();
                    }
                } catch (Throwable t) {
                    Log.e(TAG, "DownloadManager error: " + t.getMessage());
                    Toast.makeText(this, "Unable to start download. Please try again.", Toast.LENGTH_SHORT).show();
                }
            });
        } catch (Throwable t) {
            Log.w(TAG, "Unable to attach native downloader: " + t.getMessage());
        }

        try {
            if (WebViewFeature.isFeatureSupported(WebViewFeature.WEB_AUTHENTICATION)) {
                WebSettings settings = webView.getSettings();
                WebSettingsCompat.setWebAuthenticationSupport(
                    settings,
                    WebSettingsCompat.WEB_AUTHENTICATION_SUPPORT_FOR_APP
                );
            }
        } catch (Throwable t) {
            Log.w(TAG, "Unable to enable WEB_AUTHENTICATION support: " + t.getMessage());
        }

        this.bridge.setWebViewClient(new BridgeWebViewClient(this.bridge) {
            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request == null || !request.isForMainFrame()) {
                    super.onReceivedError(view, request, error);
                    return;
                }
                int code = error != null ? error.getErrorCode() : 0;
                String desc = (error != null && error.getDescription() != null)
                    ? error.getDescription().toString()
                    : "UNKNOWN_ERROR";
                String failingUrl = request.getUrl() != null ? request.getUrl().toString() : PORTAL_URL;
                Log.e(TAG, "onReceivedError code=" + code + " desc=" + desc + " url=" + failingUrl);
                if (desc.contains("ERR_ABORTED")) {
                    return;
                }
                renderDiagnosticError(
                    view,
                    "Unable to load PCP Academic Ops",
                    "Please check your mobile data or Wi-Fi connection and tap Retry.",
                    "Error " + code + " — " + desc,
                    failingUrl
                );
            }

            @Override
            public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse errorResponse) {
                if (request == null || !request.isForMainFrame()) {
                    super.onReceivedHttpError(view, request, errorResponse);
                    return;
                }
                int status = errorResponse != null ? errorResponse.getStatusCode() : 0;
                String reason = (errorResponse != null && errorResponse.getReasonPhrase() != null)
                    ? errorResponse.getReasonPhrase()
                    : "";
                String failingUrl = request.getUrl() != null ? request.getUrl().toString() : PORTAL_URL;
                Log.e(TAG, "onReceivedHttpError status=" + status + " reason=" + reason + " url=" + failingUrl);
                if (status >= 500) {
                    renderDiagnosticError(
                        view,
                        "Portal Server Error (HTTP " + status + ")",
                        "The server encountered a temporary issue. Please wait a moment and tap Retry.",
                        "HTTP " + status + (reason.isEmpty() ? "" : " " + reason),
                        failingUrl
                    );
                }
            }

            @Override
            public void onReceivedSslError(WebView view, SslErrorHandler handler, SslError error) {
                handler.cancel();
                int primaryError = error != null ? error.getPrimaryError() : -1;
                String failingUrl = (error != null && error.getUrl() != null) ? error.getUrl() : "";
                Log.e(TAG, "onReceivedSslError primary=" + primaryError + " url=" + failingUrl);
                if (isTrustedPortalUrl(failingUrl)) {
                    renderDiagnosticError(
                        view,
                        "Secure Connection Error",
                        "Could not establish a trusted HTTPS connection. Please confirm your device date and time are set automatically, then tap Retry.",
                        "SSL error code " + primaryError,
                        failingUrl
                    );
                }
            }

            @Override
            public boolean onRenderProcessGone(WebView view, RenderProcessGoneDetail detail) {
                boolean didCrash = Build.VERSION.SDK_INT >= Build.VERSION_CODES.O && detail != null && detail.didCrash();
                Log.e(TAG, "onRenderProcessGone didCrash=" + didCrash);
                long now = SystemClock.elapsedRealtime();
                if (now - lastRenderCrashElapsedMs > 10_000L) {
                    lastRenderCrashElapsedMs = now;
                    runOnUiThread(MainActivity.this::recreate);
                }
                return true;
            }
        });
    }

    @Override
    public void onResume() {
        super.onResume();
        applyLightSystemBars();
    }

    @Override
    public void onWindowFocusChanged(boolean hasFocus) {
        super.onWindowFocusChanged(hasFocus);
        if (hasFocus) {
            applyLightSystemBars();
        }
    }

    @SuppressWarnings("deprecation")
    private void applyLightSystemBars() {
        Window window = getWindow();
        if (window == null) {
            return;
        }
        window.setBackgroundDrawable(new ColorDrawable(Color.WHITE));
        View decorView = window.getDecorView();
        if (decorView != null) {
            decorView.setBackgroundColor(Color.WHITE);
            if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                decorView.setForceDarkAllowed(false);
            }
        }
        View contentView = findViewById(android.R.id.content);
        if (contentView != null) {
            contentView.setBackgroundColor(Color.WHITE);
        }
        if (this.bridge != null && this.bridge.getWebView() != null) {
            ViewParent parent = this.bridge.getWebView().getParent();
            int hops = 0;
            while (parent instanceof View && hops < 4) {
                ((View) parent).setBackgroundColor(Color.WHITE);
                parent = parent.getParent();
                hops++;
            }
        }
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            window.setStatusBarContrastEnforced(false);
            window.setNavigationBarContrastEnforced(false);
        }
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.VANILLA_ICE_CREAM) {
            window.addFlags(WindowManager.LayoutParams.FLAG_DRAWS_SYSTEM_BAR_BACKGROUNDS);
            window.clearFlags(
                WindowManager.LayoutParams.FLAG_TRANSLUCENT_STATUS
                    | WindowManager.LayoutParams.FLAG_TRANSLUCENT_NAVIGATION
            );
            window.setStatusBarColor(Color.WHITE);
            window.setNavigationBarColor(Color.WHITE);
        }
        if (decorView != null) {
            WindowInsetsControllerCompat controller = WindowCompat.getInsetsController(window, decorView);
            if (controller != null) {
                controller.setAppearanceLightStatusBars(true);
                controller.setAppearanceLightNavigationBars(true);
            }
        }
    }

    private void renderDiagnosticError(
        WebView view,
        String heading,
        String message,
        String detail,
        String failingUrl
    ) {
        String safeHeading = TextUtils.htmlEncode(heading);
        String safeMessage = TextUtils.htmlEncode(message);
        String safeDetail = TextUtils.htmlEncode(detail);
        String safeUrl = TextUtils.htmlEncode(failingUrl);
        String html =
            "<!doctype html><html lang=\"en\"><head><meta charset=\"utf-8\">" +
            "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\">" +
            "<title>PCP Academic Ops</title>" +
            "<style>" +
            "body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;" +
            "padding:24px;background:#F6F8FA;color:#010440;font-family:-apple-system,Roboto,sans-serif;box-sizing:border-box}" +
            ".card{max-width:400px;width:100%;background:#FFFFFF;border:1px solid #CCD3D9;border-radius:16px;padding:24px;box-sizing:border-box}" +
            "h1{margin:0 0 8px;font-size:19px;font-weight:700;color:#010440}" +
            "p{margin:0 0 16px;font-size:14px;line-height:1.5;color:#475569}" +
            ".meta{background:#F6F8FA;border:1px solid #E2E8F0;border-radius:10px;padding:10px 12px;" +
            "font-family:monospace;font-size:11px;line-height:1.45;color:#334155;word-break:break-word;margin-bottom:18px}" +
            ".row{display:flex;gap:10px}" +
            "a{flex:1;text-align:center;text-decoration:none;padding:12px 14px;border-radius:10px;font-size:14px;font-weight:600}" +
            ".primary{background:#3B4FBF;color:#FFFFFF}" +
            ".secondary{background:#F6F8FA;color:#010440;border:1px solid #CCD3D9}" +
            "</style></head><body><div class=\"card\">" +
            "<h1>" + safeHeading + "</h1>" +
            "<p>" + safeMessage + "</p>" +
            "<div class=\"meta\">" + safeDetail + "<br>" + safeUrl + "</div>" +
            "<div class=\"row\">" +
            "<a class=\"primary\" href=\"" + PORTAL_URL + "\">Retry Portal</a>" +
            "<a class=\"secondary\" href=\"" + LOGIN_URL + "\">Login</a>" +
            "</div></div></body></html>";
        view.loadDataWithBaseURL(null, html, "text/html", "UTF-8", null);
    }

    private static boolean isTrustedPortalUrl(String url) {
        if (url == null) return false;
        return url.equals(PORTAL_ORIGIN)
            || url.startsWith(PORTAL_ORIGIN + "/")
            || url.startsWith(PORTAL_ORIGIN + "?");
    }

    private static String sanitizeFilename(String rawName) {
        String name = rawName == null ? "" : rawName.trim();
        int slash = Math.max(name.lastIndexOf('/'), name.lastIndexOf('\\'));
        if (slash >= 0) {
            name = name.substring(slash + 1);
        }
        name = name.replaceAll("[^A-Za-z0-9._ -]", "_").replaceAll("\\.{2,}", ".");
        while (name.startsWith(".")) {
            name = name.substring(1);
        }
        if (name.length() > 120) {
            int dot = name.lastIndexOf('.');
            String ext = (dot > 0 && name.length() - dot <= 10) ? name.substring(dot) : "";
            name = name.substring(0, 120 - ext.length()) + ext;
        }
        return name.isEmpty() ? "PCP_Document.pdf" : name;
    }

    private static String sanitizeMimeType(String rawMime, String filename) {
        String mime = rawMime == null ? "" : rawMime.split(";", 2)[0].trim().toLowerCase(Locale.ROOT);
        switch (mime) {
            case "application/pdf":
            case "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet":
            case "application/vnd.ms-excel":
            case "application/vnd.openxmlformats-officedocument.wordprocessingml.document":
            case "application/msword":
            case "application/vnd.openxmlformats-officedocument.presentationml.presentation":
            case "application/vnd.ms-powerpoint":
            case "application/zip":
            case "image/png":
            case "image/jpeg":
            case "image/gif":
            case "image/webp":
            case "text/csv":
            case "text/plain":
                return mime;
            default:
                break;
        }
        String lower = filename.toLowerCase(Locale.ROOT);
        if (lower.endsWith(".pdf")) return "application/pdf";
        if (lower.endsWith(".xlsx")) return "application/vnd.openxmlformats-officedocument.spreadsheetml.sheet";
        if (lower.endsWith(".xls")) return "application/vnd.ms-excel";
        if (lower.endsWith(".docx")) return "application/vnd.openxmlformats-officedocument.wordprocessingml.document";
        if (lower.endsWith(".doc")) return "application/msword";
        if (lower.endsWith(".pptx")) return "application/vnd.openxmlformats-officedocument.presentationml.presentation";
        if (lower.endsWith(".ppt")) return "application/vnd.ms-powerpoint";
        if (lower.endsWith(".zip")) return "application/zip";
        if (lower.endsWith(".png")) return "image/png";
        if (lower.endsWith(".jpg") || lower.endsWith(".jpeg")) return "image/jpeg";
        if (lower.endsWith(".gif")) return "image/gif";
        if (lower.endsWith(".webp")) return "image/webp";
        if (lower.endsWith(".csv")) return "text/csv";
        if (lower.endsWith(".txt")) return "text/plain";
        return "application/octet-stream";
    }

    private void openDownloadedFile(Uri uri, String filename, String mimeType) {
        if (uri == null || isFinishing()) return;
        Intent viewIntent = new Intent(Intent.ACTION_VIEW);
        viewIntent.setDataAndType(uri, mimeType);
        viewIntent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION | Intent.FLAG_ACTIVITY_NEW_TASK);
        try {
            startActivity(Intent.createChooser(viewIntent, "Open " + filename));
        } catch (ActivityNotFoundException ex) {
            Intent shareIntent = new Intent(Intent.ACTION_SEND);
            shareIntent.setType(mimeType);
            shareIntent.putExtra(Intent.EXTRA_STREAM, uri);
            shareIntent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            try {
                startActivity(Intent.createChooser(shareIntent, "Share or save " + filename));
            } catch (Throwable shareErr) {
                Log.w(TAG, "No viewer or share handler available: " + shareErr.getMessage());
            }
        } catch (Throwable t) {
            Log.w(TAG, "Unable to open downloaded file: " + t.getMessage());
        }
    }

    public final class NativeDownloader {
        private final WebView webView;

        NativeDownloader(WebView webView) {
            this.webView = webView;
        }

        @JavascriptInterface
        public void saveBase64File(final String base64Data, final String filename, final String mimeType) {
            if (base64Data == null || base64Data.isEmpty()) {
                runOnUiThread(() -> Toast.makeText(MainActivity.this, "File is empty.", Toast.LENGTH_SHORT).show());
                return;
            }
            if (base64Data.length() > MAX_BASE64_DOWNLOAD_LEN) {
                runOnUiThread(() -> Toast.makeText(MainActivity.this, "File is too large to save.", Toast.LENGTH_SHORT).show());
                return;
            }

            runOnUiThread(() -> {
                String currentUrl = webView != null ? webView.getUrl() : null;
                if (!isTrustedPortalUrl(currentUrl)) {
                    Log.w(TAG, "Blocked native download from untrusted origin: " + currentUrl);
                    return;
                }
                final String safeName = sanitizeFilename(filename);
                final String safeMime = sanitizeMimeType(mimeType, safeName);
                DOWNLOAD_EXECUTOR.execute(() -> {
                    byte[] bytes;
                    try {
                        bytes = Base64.decode(base64Data, Base64.DEFAULT);
                    } catch (IllegalArgumentException ex) {
                        runOnUiThread(() -> Toast.makeText(MainActivity.this, "Invalid file data.", Toast.LENGTH_SHORT).show());
                        return;
                    }
                    if (bytes.length == 0) {
                        runOnUiThread(() -> Toast.makeText(MainActivity.this, "Downloaded file is empty.", Toast.LENGTH_SHORT).show());
                        return;
                    }

                    Uri savedUri = null;
                    boolean savedToDownloads = false;
                    if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
                        try {
                            ContentResolver resolver = getContentResolver();
                            ContentValues values = new ContentValues();
                            values.put(MediaStore.Downloads.DISPLAY_NAME, safeName);
                            values.put(MediaStore.Downloads.MIME_TYPE, safeMime);
                            values.put(
                                MediaStore.Downloads.RELATIVE_PATH,
                                Environment.DIRECTORY_DOWNLOADS + "/PCP Academic Ops"
                            );
                            values.put(MediaStore.Downloads.IS_PENDING, 1);
                            Uri inserted = resolver.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, values);
                            if (inserted != null) {
                                boolean wrote = false;
                                try (OutputStream os = resolver.openOutputStream(inserted)) {
                                    if (os != null) {
                                        os.write(bytes);
                                        os.flush();
                                        wrote = true;
                                    }
                                }
                                if (wrote) {
                                    ContentValues done = new ContentValues();
                                    done.put(MediaStore.Downloads.IS_PENDING, 0);
                                    resolver.update(inserted, done, null, null);
                                    savedUri = inserted;
                                    savedToDownloads = true;
                                } else {
                                    resolver.delete(inserted, null, null);
                                }
                            }
                        } catch (Throwable t) {
                            Log.w(TAG, "MediaStore download fallback to cache: " + t.getMessage());
                        }
                    }

                    if (savedUri == null) {
                        try {
                            File dir = new File(getCacheDir(), "downloads");
                            if (!dir.exists() && !dir.mkdirs()) {
                                throw new IllegalStateException("Could not create downloads cache dir");
                            }
                            File outFile = new File(dir, safeName);
                            try (FileOutputStream fos = new FileOutputStream(outFile)) {
                                fos.write(bytes);
                                fos.flush();
                            }
                            savedUri = FileProvider.getUriForFile(
                                MainActivity.this,
                                getPackageName() + ".fileprovider",
                                outFile
                            );
                        } catch (Throwable t) {
                            Log.e(TAG, "Failed saving download file: " + t.getMessage());
                            runOnUiThread(() -> Toast.makeText(
                                MainActivity.this,
                                "Unable to save " + safeName,
                                Toast.LENGTH_LONG
                            ).show());
                            return;
                        }
                    }

                    final Uri finalUri = savedUri;
                    final String toastMsg = savedToDownloads
                        ? "Saved to Downloads/PCP Academic Ops/" + safeName
                        : "Ready to view/save: " + safeName;
                    runOnUiThread(() -> {
                        Toast.makeText(MainActivity.this, toastMsg, Toast.LENGTH_LONG).show();
                        openDownloadedFile(finalUri, safeName, safeMime);
                    });
                });
            });
        }
    }
}
