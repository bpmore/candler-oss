<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
class DependabotReport extends Model
{
    use BelongsToTenant;
    protected $guarded=['id','team_id'];
    protected $dateFormat='Y-m-d H:i:s.u';
    protected $hidden=['evidence','content_hash'];
    protected function casts(): array { return ['evidence'=>'encrypted:array','seen_in_latest'=>'boolean','source_updated_at'=>'immutable_datetime']; }
}
