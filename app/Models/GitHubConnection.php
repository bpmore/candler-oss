<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class GitHubConnection extends Model
{
    use BelongsToTenant;
    protected $table = 'github_connections';
    protected $guarded = ['id','team_id'];
    protected function casts(): array { return ['verified_at'=>'immutable_datetime']; }
}
