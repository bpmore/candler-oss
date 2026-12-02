<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class AlertChannel extends Model
{
    use BelongsToTenant;
    use \Illuminate\Database\Eloquent\SoftDeletes;
    protected $attributes=['revision'=>1];
    protected $table='alert_channels';
    protected $guarded=['id','team_id'];
    protected $hidden=['config'];
    protected function casts(): array { return ['config'=>'encrypted:array','verified_at'=>'immutable_datetime','revision'=>'integer']; }
}
