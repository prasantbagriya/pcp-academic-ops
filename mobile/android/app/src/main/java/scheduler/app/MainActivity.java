package scheduler.app;

import android.graphics.Color;
import android.net.http.SslError;
import android.os.Build;
import android.os.Bundle;
import android.os.SystemClock;
import android.text.TextUtils;
import android.util.Log;
import android.webkit.RenderProcessGoneDetail;
import android.webkit.SslErrorHandler;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import androidx.activity.EdgeToEdge;
import androidx.activity.SystemBarStyle;
import androidx.webkit.WebSettingsCompat;
import androidx.webkit.WebViewFeature;
import com.getcapacitor.BridgeActivity;
import com.getcapacitor.BridgeWebViewClient;

public class MainActivity extends BridgeActivity {
    private static final String TAG = "PCPWebView";
    private static final String PORTAL_URL = "https://scheduler.coachingsinsikar.com/";
    private static final String LOGIN_URL = "https://scheduler.coachingsinsikar.com/login";
    private static volatile long lastRenderCrashElapsedMs = 0L;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        EdgeToEdge.enable(
            this,
            SystemBarStyle.light(Color.TRANSPARENT, Color.TRANSPARENT),
            SystemBarStyle.light(Color.TRANSPARENT, Color.TRANSPARENT)
        );
        super.onCreate(savedInstanceState);

        if (this.bridge == null || this.bridge.getWebView() == null) {
            return;
        }

        try {
            if (WebViewFeature.isFeatureSupported(WebViewFeature.WEB_AUTHENTICATION)) {
                WebSettings settings = this.bridge.getWebView().getSettings();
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
                if (failingUrl.startsWith("https://scheduler.coachingsinsikar.com")) {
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
}
