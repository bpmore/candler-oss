<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class AlertRule extends Model
{
    use BelongsToTenant;
    
    protected $table='alert_rules';
    protected $guarded=['id','team_id'];
    protected function casts(): array { return ['digest_hour'=>'integer']; }
}
