<?php
namespace App\Models;
use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Asset extends Model
{
    use BelongsToTenant, SoftDeletes;
    protected $guarded = ['id', 'team_id'];
    protected function casts(): array { return ['last_scanned_at' => 'immutable_datetime','github_repo_id'=>'integer','github_installation_id'=>'integer','inventory_revision'=>'integer']; }
    public function components() { return $this->hasMany(Component::class); }
    public function activeComponents() { return $this->components()->whereNull('removed_at'); }
    public function counts(): array
    {
        $counts = ['matched' => 0, 'clean' => 0, 'not_checked' => 0];
        foreach ($this->activeComponents()->get() as $component) {
            $key = in_array($component->check_status, ['matched', 'clean'], true) ? $component->check_status : 'not_checked';
            $counts[$key]++;
        }
        return $counts;
    }
}
