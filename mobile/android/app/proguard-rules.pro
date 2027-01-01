# R8 / ProGuard rules for PCP Academic Ops (Capacitor 7 + Biometric + FCM)
# Keeps only reflection-invoked bridge/plugin entrypoints so R8 can optimize & obfuscate the rest.

-keepattributes SourceFile,LineNumberTable
-renamesourcefileattribute SourceFile
-keepattributes *Annotation*,Signature,InnerClasses,EnclosingMethod

# App launch activity & native download bridge
-keep class scheduler.app.MainActivity { *; }
-keep class scheduler.app.MainActivity$NativeDownloader { *; }

# Capacitor JS bridge & annotated plugins (invoked via reflection)
-keep class com.getcapacitor.annotation.** { *; }
-keep @com.getcapacitor.annotation.CapacitorPlugin class * {
    @com.getcapacitor.PluginMethod <methods>;
    public <init>();
}
-keep @com.getcapacitor.annotation.CapacitorPlugin class * extends com.getcapacitor.Plugin { *; }
-keepclassmembers class * {
    @android.webkit.JavascriptInterface <methods>;
}
-keepclassmembers class * extends com.getcapacitor.Plugin {
    @com.getcapacitor.PluginMethod <methods>;
    @com.getcapacitor.annotation.ActivityCallback <methods>;
    @com.getcapacitor.annotation.PermissionCallback <methods>;
}
-keep class com.getcapacitor.Bridge {
    @android.webkit.JavascriptInterface <methods>;
}

# Capacitor Native Biometric plugin activity referenced from AndroidManifest
-keep class ee.forgr.biometric.AuthActivity { *; }
-keep class ee.forgr.biometric.NativeBiometric { *; }

# Firebase Cloud Messaging service referenced from AndroidManifest
-keep class com.capacitorjs.plugins.pushnotifications.MessagingService { *; }

# Silence harmless warnings for optional compile-only dependencies
-dontwarn com.google.errorprone.annotations.**
-dontwarn javax.annotation.**
-dontwarn org.conscrypt.**
