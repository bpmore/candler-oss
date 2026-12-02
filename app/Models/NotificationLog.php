<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class NotificationLog extends Model
{
    use BelongsToTenant;
    
    protected $table='notifications_log';
    protected $guarded=['id','team_id'];
    protected function casts(): array { return ['attempted_at'=>'immutable_datetime','sent_at'=>'immutable_datetime','channel_revision'=>'integer']; }
}
