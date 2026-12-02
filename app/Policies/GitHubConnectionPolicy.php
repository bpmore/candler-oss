<?php
namespace App\Policies;
use App\Models\{GitHubConnection,Team,User};
use App\Enums\TeamPermission;
class GitHubConnectionPolicy
{
    public function view(User $user, GitHubConnection $record): bool
    {
        $team=Team::find($record->team_id);
        return $team && $user->hasTeamPermission($team,TeamPermission::ManageGitHub);
    }
}
