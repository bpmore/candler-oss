<?php
namespace App\Policies;
use App\Enums\TeamPermission;
use App\Models\{Asset,Team,User};
class AssetPolicy
{
    public function view(User $user, Asset $asset): bool { return $user->belongsToTeam(Team::findOrFail($asset->team_id)) && !$user->requiresOwnerMfa(); }
    public function update(User $user, Asset $asset): bool { return $user->hasTeamPermission(Team::findOrFail($asset->team_id), TeamPermission::ManageAssets); }
    public function delete(User $user, Asset $asset): bool { return $this->update($user,$asset); }
}
