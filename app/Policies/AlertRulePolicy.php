<?php
namespace App\Policies;
use App\Enums\TeamPermission;
use App\Models\{AlertRule,Team,User};
class AlertRulePolicy
{
    public function view(User $user, AlertRule $record): bool
    {
        $team=Team::find($record->team_id);
        return $team && $user->hasTeamPermission($team,TeamPermission::ManageAlerts);
    }
}
