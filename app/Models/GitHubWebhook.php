<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
/** Global routing receipt. Never exposed by a customer route. Payload encrypted. */
class GitHubWebhook extends Model
{
    protected $table='github_webhooks';
    public $timestamps=false;
    protected $guarded=[];
    protected $hidden=['payload'];
    protected function casts(): array { return ['payload'=>'encrypted:array','received_at'=>'immutable_datetime','processed_at'=>'immutable_datetime']; }
}
