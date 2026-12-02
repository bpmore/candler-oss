<?php

namespace Tests\Feature\Teams;

use App\Actions\Teams\ManageTeamMember;
use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Models\AuditLog;
use App\Models\TeamInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Livewire\Livewire;
use Tests\TestCase;

class CandlerAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_phase_two_team_owned_model_denies_another_team(): void
    {
        $owner = User::factory()->withTwoFactor()->create();
        $stranger = User::factory()->withTwoFactor()->create();
        $team = $owner->personalTeam();
        $membership = $team->memberships()->firstOrFail();
        $invitation = TeamInvitation::factory()->create(['team_id' => $team->id, 'invited_by' => $owner->id]);
        $audit = AuditLog::where('team_id', $team->id)->firstOrFail();
        foreach ([$team, $membership, $invitation, $audit] as $model) {
            self::assertTrue(Gate::forUser($owner)->allows('view', $model), $model::class);
            self::assertFalse(Gate::forUser($stranger)->allows('view', $model), $model::class);
        }
        $this->actingAs($stranger)->get(route('teams.edit', $team))->assertForbidden();
        Livewire::test('pages::teams.edit', ['team' => $team])->assertForbidden();
    }

    public function test_roles_follow_the_product_matrix(): void
    {
        self::assertTrue(TeamRole::Admin->hasPermission(TeamPermission::UpdateMember));
        self::assertTrue(TeamRole::Admin->hasPermission(TeamPermission::ManageGitHub));
        self::assertFalse(TeamRole::Admin->hasPermission(TeamPermission::DeleteTeam));
        self::assertFalse(TeamRole::Admin->hasPermission(TeamPermission::TransferOwnership));
        self::assertTrue(TeamRole::Member->hasPermission(TeamPermission::ManageAssets));
        self::assertTrue(TeamRole::Member->hasPermission(TeamPermission::ManageFindings));
        self::assertFalse(TeamRole::Member->hasPermission(TeamPermission::ManageAlerts));
        self::assertSame([], TeamRole::Viewer->permissions());
        $owner = User::factory()->withTwoFactor()->create();
        $viewer = User::factory()->withTwoFactor()->create();
        $team = $owner->personalTeam();
        $team->members()->attach($viewer, ['role' => TeamRole::Viewer]);
        $this->actingAs($viewer)->get(route('teams.edit', $team))->assertOk();
        self::assertTrue($viewer->can('view', $team));
        foreach (['update', 'inviteMember', 'updateMember', 'removeMember', 'delete', 'transferOwnership'] as $action) {
            self::assertFalse($viewer->can($action, $team), $action);
        }
        self::assertFalse($viewer->can('view', AuditLog::where('team_id', $team->id)->first()));
        Livewire::test('pages::teams.edit', ['team' => $team])->call('updateTeam')->assertForbidden();
    }

    public function test_owner_without_confirmed_mfa_is_redirected_and_cannot_act_directly(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->get(route('dashboard'))->assertRedirect(route('security.edit'));
        self::assertFalse($owner->can('updateMember', $owner->personalTeam()));
        $owner->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP')])->save();
        $this->get(route('dashboard'))->assertRedirect(route('security.edit'));
        $owner->forceFill(['two_factor_confirmed_at' => now()])->save();
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_real_totp_code_confirms_encrypted_secret_and_unlocks_owner(): void
    {
        $owner = User::factory()->create();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->postJson('/user/two-factor-authentication')->assertSuccessful();
        $owner->refresh();
        self::assertNull($owner->two_factor_confirmed_at);
        $secret = decrypt($owner->two_factor_secret);
        $code = app(\PragmaRX\Google2FA\Google2FA::class)->getCurrentOtp($secret);
        $this->postJson('/user/confirmed-two-factor-authentication', ['code' => $code])->assertSuccessful();
        self::assertNotNull($owner->fresh()->two_factor_confirmed_at);
        self::assertNotSame($secret, DB::table('users')->where('id', $owner->id)->value('two_factor_secret'));
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_owner_cannot_disable_mfa_through_either_path(): void
    {
        $owner = User::factory()->withTwoFactor()->create();
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        $this->delete('/user/two-factor-authentication')->assertForbidden();
        Livewire::test('pages::settings.security')->call('disable')->assertForbidden();
        self::assertNotNull($owner->fresh()->two_factor_secret);
    }

    public function test_forged_owner_role_changes_and_invitations_are_rejected(): void
    {
        $owner = User::factory()->withTwoFactor()->create();
        $member = User::factory()->withTwoFactor()->create();
        $team = $owner->personalTeam();
        $team->members()->attach($member, ['role' => TeamRole::Admin]);
        $this->actingAs($member);
        Livewire::test('pages::teams.edit', ['team' => $team])
            ->call('updateMember', $member->id, 'owner')->assertHasErrors('role');
        Livewire::test('pages::teams.edit', ['team' => $team])
            ->call('updateMember', $owner->id, 'member')->assertHasErrors('role');
        Livewire::test('pages::teams.remove-member-modal', ['team' => $team])
            ->set('memberId', $owner->id)->call('removeMember')->assertHasErrors('member');
        Livewire::test('pages::teams.invite-member-modal', ['team' => $team])
            ->set('inviteEmail', 'new@example.com')->set('inviteRole', 'owner')
            ->call('createInvitation')->assertHasErrors('inviteRole');
        self::assertSame(TeamRole::Owner, $owner->teamRole($team));
    }

    public function test_only_owner_can_transfer_and_transfer_updates_both_roles_and_owner_id(): void
    {
        $owner = User::factory()->withTwoFactor()->create();
        $member = User::factory()->withTwoFactor()->create();
        $team = $owner->personalTeam();
        $team->members()->attach($member, ['role' => TeamRole::Admin]);
        $this->actingAs($member);
        self::assertFalse($member->can('transferOwnership', $team));
        $this->actingAs($owner);
        app(ManageTeamMember::class)->transfer($team, $member->id);
        self::assertSame($member->id, $team->fresh()->owner_id);
        self::assertSame(TeamRole::Admin, $owner->teamRole($team));
        self::assertSame(TeamRole::Owner, $member->teamRole($team));
        self::assertSame(1, $team->memberships()->where('role', 'owner')->count());
        $this->assertDatabaseHas('audit_log', ['team_id' => $team->id, 'action' => 'team.ownership_transfer']);
    }

    public function test_invitation_token_is_encrypted_hidden_and_lookup_uses_its_hash(): void
    {
        $invitation = TeamInvitation::factory()->create();
        $raw = DB::table('team_invitations')->where('id', $invitation->id)->first();
        self::assertNotSame($invitation->token, $raw->token);
        self::assertSame(hash('sha256', $invitation->token), $raw->token_hash);
        self::assertArrayNotHasKey('token', $invitation->toArray());
    }

    public function test_mfa_remains_optional_after_user_no_longer_owns_any_team(): void
    {
        $owner = User::factory()->withTwoFactor()->create();
        $successor = User::factory()->withTwoFactor()->create();
        $team = $owner->personalTeam();
        $team->members()->attach($successor, ['role' => TeamRole::Member]);
        $this->actingAs($owner)->withSession(['auth.password_confirmed_at' => time()]);
        app(ManageTeamMember::class)->transfer($team, $successor->id);
        $this->deleteJson('/user/two-factor-authentication')->assertSuccessful();
        self::assertFalse($owner->fresh()->requiresOwnerMfa());
        $this->get(route('dashboard'))->assertOk();
    }

    public function test_password_reset_job_is_queued_with_an_encrypted_payload(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();
        $user->sendPasswordResetNotification('temporary-reset-token');
        $payload = DB::table('jobs')->value('payload');
        self::assertNotNull($payload);
        self::assertStringNotContainsString('temporary-reset-token', $payload);
        $job = json_decode($payload, true);
        self::assertIsString($job['data']['command']);
        self::assertStringNotContainsString('SendQueuedNotifications', $job['data']['command']);
    }

    public function test_invitation_rate_limit_blocks_an_eleventh_attempt(): void
    {
        \Illuminate\Support\Facades\Notification::fake();
        $owner = User::factory()->withTwoFactor()->create();
        $team = $owner->personalTeam();
        $this->actingAs($owner);
        for ($i = 0; $i < 10; $i++) {
            Livewire::test('pages::teams.invite-member-modal', ['team' => $team])
                ->set('inviteEmail', 'invite'.$i.'@example.com')->call('createInvitation')->assertHasNoErrors();
        }
        Livewire::test('pages::teams.invite-member-modal', ['team' => $team])
            ->set('inviteEmail', 'one-more@example.com')->call('createInvitation')->assertHasErrors('inviteEmail');
        self::assertSame(10, $team->invitations()->count());
    }
}
