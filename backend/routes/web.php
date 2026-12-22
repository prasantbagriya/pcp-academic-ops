<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/.well-known/assetlinks.json', function () {
    $packageName = trim((string) config('services.firebase.android_package_name', 'scheduler.app'));
    $fingerprints = config('services.mobile_app.android_sha256_fingerprints', []);

    if ($packageName === '' || ! is_array($fingerprints) || $fingerprints === []) {
        return response()->json([
            'configured' => false,
            'package_name' => $packageName,
            'message' => 'Set ANDROID_APP_SHA256_FINGERPRINTS in backend/.env to activate Android Digital Asset Links.',
        ], 404);
    }

    return response()->json([
        [
            'relation' => [
                'delegate_permission/common.handle_all_urls',
                'delegate_permission/common.get_login_creds',
            ],
            'target' => [
                'namespace' => 'android_app',
                'package_name' => $packageName,
                'sha256_cert_fingerprints' => array_values($fingerprints),
            ],
        ],
    ], 200, ['Content-Type' => 'application/json']);
});

Route::get('/.well-known/apple-app-site-association', function () {
    $teamId = trim((string) config('services.mobile_app.apple_team_id', ''));
    $bundleId = trim((string) config('services.firebase.ios_bundle_id', 'scheduler.app'));

    if ($teamId === '' || $bundleId === '') {
        return response()->json([
            'configured' => false,
            'bundle_id' => $bundleId,
            'message' => 'Set APPLE_TEAM_ID in backend/.env to activate iOS Universal Links.',
        ], 404);
    }

    $appId = "{$teamId}.{$bundleId}";

    return response()->json([
        'applinks' => [
            'apps' => [],
            'details' => [
                [
                    'appID' => $appId,
                    'paths' => ['/*'],
                ],
            ],
        ],
        'webcredentials' => [
            'apps' => [$appId],
        ],
    ], 200, ['Content-Type' => 'application/json']);
});
