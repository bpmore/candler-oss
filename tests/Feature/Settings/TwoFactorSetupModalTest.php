<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

class TwoFactorSetupModalTest extends TestCase
{
    use RefreshDatabase;

    public function test_modal_confirms_a_real_code_and_unlocks_owner_pages(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $this->get(route('dashboard'))->assertRedirect(route('security.edit'));

        $modal = Livewire::test('pages::settings.two-factor-setup-modal', ['requiresConfirmation' => true])
            ->call('startTwoFactorSetup')
            ->assertHasNoErrors('setupData')
            ->call('showVerificationIfNecessary')
            ->assertSet('showVerificationStep', true);

        $code = app(Google2FA::class)->getCurrentOtp(decrypt($owner->fresh()->two_factor_secret));
        $modal->set('code', $code)
            ->call('confirmTwoFactor')
            ->assertHasNoErrors()
            ->assertDispatched('two-factor-enabled')
            ->assertSet('code', '')
            ->assertSet('manualSetupKey', '')
            ->assertSet('qrCodeSvg', '');

        $this->assertNotNull($owner->fresh()->two_factor_confirmed_at);
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_wrong_code_keeps_owner_unconfirmed_and_shows_validation_error(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner);
        $modal = Livewire::test('pages::settings.two-factor-setup-modal', ['requiresConfirmation' => true])
            ->call('startTwoFactorSetup')
            ->call('showVerificationIfNecessary');

        $provider = app(TwoFactorAuthenticationProvider::class);
        $secret = decrypt($owner->fresh()->two_factor_secret);
        $wrong = '000000';
        while ($provider->verify($secret, $wrong)) {
            $wrong = str_pad((string) ((int) $wrong + 1), 6, '0', STR_PAD_LEFT);
        }
        $modal->set('code', $wrong)->call('confirmTwoFactor')
            ->assertHasErrors('code')
            ->assertNotDispatched('two-factor-enabled');

        $this->assertNull($owner->fresh()->two_factor_confirmed_at);
        $this->get(route('dashboard'))->assertRedirect(route('security.edit'));
    }
}
