<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class DependabotRepository extends Model
{
    use BelongsToTenant;
    protected $guarded=['id','team_id'];
    protected function casts(): array { return ['automatic_refresh'=>'boolean','enabled'=>'boolean','revision'=>'integer','last_attempt_at'=>'immutable_datetime','last_success_at'=>'immutable_datetime']; }
}
