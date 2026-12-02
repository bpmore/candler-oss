<?php

namespace App\Actions\Teams;

use App\Enums\TeamRole;
use App\Models\Team;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ManageTeamMember
{
    public function update(Team $team, int $userId, TeamRole $role): void
    {
        Gate::authorize('updateMember', $team);
        DB::transaction(function () use ($team, $userId, $role) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();
            $member = $team->memberships()->where('user_id', $userId)->lockForUpdate()->firstOrFail();
            if ($member->role === TeamRole::Owner || $role === TeamRole::Owner) {
                throw ValidationException::withMessages(['role' => 'Use ownership transfer to change the owner.']);
            }
            $member->update(['role' => $role]);
        });
    }

    public function remove(Team $team, int $userId): void
    {
        Gate::authorize('removeMember', $team);
        DB::transaction(function () use ($team, $userId) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();
            $member = $team->memberships()->where('user_id', $userId)->lockForUpdate()->firstOrFail();
            if ($member->role === TeamRole::Owner) {
                throw ValidationException::withMessages(['member' => 'Transfer ownership before removing the owner.']);
            }
            $member->delete();
            $user = User::findOrFail($userId);
            if ($user->isCurrentTeam($team)) {
                $fallback = $user->fallbackTeam($team);
                if ($fallback) {
                    $user->switchTeam($fallback);
                } else {
                    $user->update(['current_team_id' => null]);
                }
            }
        });
    }

    public function transfer(Team $team, int $userId): void
    {
        Gate::authorize('transferOwnership', $team);
        DB::transaction(function () use ($team, $userId) {
            $team = Team::whereKey($team->id)->lockForUpdate()->firstOrFail();
            // Recheck after the row lock, in case ownership changed concurrently.
            Gate::authorize('transferOwnership', $team);
            $newOwner = $team->memberships()->where('user_id', $userId)->lockForUpdate()->firstOrFail();
            if ($newOwner->role === TeamRole::Owner) {
                throw ValidationException::withMessages(['owner' => 'Choose another team member.']);
            }
            $team->memberships()->where('role', TeamRole::Owner->value)->firstOrFail()->update(['role' => TeamRole::Admin]);
            $newOwner->update(['role' => TeamRole::Owner]);
            $team->update(['owner_id' => $userId]);
            \App\Models\AuditLog::record($team->id, 'team.ownership_transfer', $team, ['owner_id' => $userId]);
        });
    }
}
