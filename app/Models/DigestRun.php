<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class DigestRun extends Model
{
    use BelongsToTenant;
    
    protected $table='digest_runs';
    protected $guarded=['id','team_id'];
    public $timestamps=false;
    protected function casts(): array { return ['created_at'=>'immutable_datetime']; }
}
