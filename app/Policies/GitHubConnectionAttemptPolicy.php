<?php
namespace App\Policies;
use App\Models\{GitHubConnectionAttempt,Team,User};
use App\Enums\TeamPermission;
class GitHubConnectionAttemptPolicy
{
    public function view(User $user, GitHubConnectionAttempt $record): bool
    {
        $team=Team::find($record->team_id);
        return $user->id===$record->user_id && $team && $user->hasTeamPermission($team,TeamPermission::ManageGitHub);
    }
}
