<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class Component extends Model
{
    use BelongsToTenant;
    protected $guarded = ['id', 'team_id'];
    protected function casts(): array { return ['is_dev'=>'boolean','removed_at'=>'immutable_datetime','last_checked_at'=>'immutable_datetime']; }
    public function asset() { return $this->belongsTo(Asset::class); }
    public function findings() { return $this->hasMany(Finding::class); }
}
