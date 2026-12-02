<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class GitHubRepository extends Model
{
    use BelongsToTenant;
    protected $table = 'github_repositories';
    protected $guarded = ['id','team_id'];
    protected function casts(): array { return ['available'=>'boolean']; }
}
