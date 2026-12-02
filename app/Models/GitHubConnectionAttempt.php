<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class GitHubConnectionAttempt extends Model
{
    use BelongsToTenant;
    protected $table = 'github_connection_attempts';
    protected $guarded = ['id','team_id'];
    protected $hidden = ['verifier','code','state_hash'];
    protected function casts(): array { return ['verifier'=>'encrypted','code'=>'encrypted','expires_at'=>'immutable_datetime']; }
}
