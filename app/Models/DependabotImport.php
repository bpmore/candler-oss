<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class DependabotImport extends Model
{
    use BelongsToTenant;
    public $timestamps=false;
    protected $guarded=['id','team_id'];
    protected function casts(): array { return ['requested_revision'=>'integer','started_at'=>'immutable_datetime','finished_at'=>'immutable_datetime']; }
}
