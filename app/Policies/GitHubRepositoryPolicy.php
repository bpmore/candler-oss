<?php
namespace App\Policies;
use App\Models\{GitHubRepository,Team,User};
use App\Enums\TeamPermission;
class GitHubRepositoryPolicy
{
    public function view(User $user, GitHubRepository $record): bool
    {
        $team=Team::find($record->team_id);
        return $team && $user->hasTeamPermission($team,TeamPermission::ManageGitHub);
    }
}
