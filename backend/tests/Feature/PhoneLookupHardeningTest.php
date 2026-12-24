<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class PhoneLookupHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_global_circuit_breaker_blocks_distributed_ip_phone_lookups(): void
    {
        config([
            'services.firebase.allowed_sms_prefixes' => [],
            'services.firebase.phone_lookup_global_hourly_limit' => 2,
            'services.firebase.phone_lookup_global_daily_limit' => 10,
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.11'])
            ->postJson('/api/v1/auth/forgot-password/phone-lookup', ['phone' => '+919800000001'])
            ->assertOk();

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.12'])
            ->postJson('/api/v1/auth/forgot-password/phone-lookup', ['phone' => '+919800000002'])
            ->assertOk();

        // Third distinct IP and distinct phone number hits the global circuit breaker
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.13'])
            ->postJson('/api/v1/auth/forgot-password/phone-lookup', ['phone' => '+919800000003'])
            ->assertStatus(429)
            ->assertJsonPath('success', false);
    }

    public function test_allowed_sms_prefixes_blocks_unsupported_regions_without_enumeration(): void
    {
        config([
            'services.firebase.allowed_sms_prefixes' => ['+91'],
            'services.firebase.phone_lookup_global_hourly_limit' => 60,
            'services.firebase.phone_lookup_global_daily_limit' => 250,
        ]);

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', ['phone' => '+19111222333'])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', ['phone' => '+919829012345'])
            ->assertOk()
            ->assertJsonPath('data.masked_phone', '+91 ******2345');

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', ['phone' => '9829012346'])
            ->assertOk()
            ->assertJsonPath('data.masked_phone', '+91 ******2346');
    }

    public function test_mask_phone_preserves_non_india_prefix_and_client_config_exposes_app_check(): void
    {
        config([
            'services.firebase.allowed_sms_prefixes' => [],
            'services.firebase.app_check_site_key' => null,
            'services.firebase.app_check_provider' => 'recaptcha_v3',
        ]);

        $this->postJson('/api/v1/auth/forgot-password/phone-lookup', ['phone' => '+19111222333'])
            ->assertOk()
            ->assertJsonPath('data.masked_phone', '+1 ******2333');

        $this->getJson('/api/v1/auth/client-config')
            ->assertOk()
            ->assertJsonPath('data.firebase.app_check_site_key', null)
            ->assertJsonPath('data.firebase.app_check_provider', 'recaptcha_v3');

        config([
            'services.firebase.app_check_site_key' => '6LcTestSiteKey12345',
            'services.firebase.app_check_provider' => 'enterprise',
        ]);

        $this->getJson('/api/v1/auth/client-config')
            ->assertOk()
            ->assertJsonPath('data.firebase.app_check_site_key', '6LcTestSiteKey12345')
            ->assertJsonPath('data.firebase.app_check_provider', 'enterprise');
    }
}
