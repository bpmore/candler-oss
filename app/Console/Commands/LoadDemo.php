<?php

namespace App\Console\Commands;

use App\Actions\Fortify\CreateNewUser;
use App\Feeds\WordfenceImporter;
use App\Inventory\Inventory;
use App\Jobs\ScanAsset;
use App\Models\Advisory;
use App\Models\FeedSync;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class LoadDemo extends Command
{
    protected $signature = 'candler:demo';

    protected $description = 'Load a fictional site and finding into a new local SQLite database';

    public function handle(CreateNewUser $register, TenantContext $tenant, Inventory $inventory, WordfenceImporter $importer): int
    {
        if (! app()->environment('local') || DB::connection()->getDriverName() !== 'sqlite') {
            $this->error('Sample data requires a local SQLite installation.');

            return self::FAILURE;
        }

        if (! $this->input->isInteractive() || User::exists() || Advisory::exists()) {
            $this->error('Run this command interactively in a new database before creating any accounts or importing feeds.');

            return self::FAILURE;
        }

        $password = $this->secret('Choose a password for demo@example.test', false);
        $confirmation = $this->secret('Confirm your demo password', false);

        DB::transaction(function () use ($register, $tenant, $inventory, $importer, $password, $confirmation) {
            $owner = $register->create([
                'name' => 'Demo Owner',
                'email' => 'demo@example.test',
                'password' => $password,
                'password_confirmation' => $confirmation,
            ]);
            $owner->markEmailAsVerified();

            $now = now();
            $wordfence = FeedSync::create([
                'source' => 'wordfence', 'mode' => 'cache', 'status' => 'success',
                'started_at' => $now, 'finished_at' => $now, 'data_as_of' => $now,
            ]);
            FeedSync::create([
                'source' => 'kev', 'mode' => 'cache', 'status' => 'success',
                'started_at' => $now, 'finished_at' => $now, 'data_as_of' => $now,
            ]);
            $sample = json_decode(file_get_contents(base_path('examples/advisory.json')), true, flags: JSON_THROW_ON_ERROR);
            $importer->batch([$sample], $wordfence->id, $now->format('Y-m-d H:i:s'));

            $tenant->run($owner->currentTeam->id, function () use ($inventory) {
                $asset = $inventory->createSite(['name' => 'Sample WordPress site', 'url' => 'https://sample.example.test']);
                $inventory->component($asset->id, ['ecosystem' => 'wp-plugin', 'name' => 'example-widget', 'version' => '1.0']);
                app()->call([new ScanAsset($asset->team_id, $asset->id), 'handle']);
            });
        });

        $this->info('Sign in as demo@example.test using your chosen password. Set up two-factor authentication to view the sample.');

        return self::SUCCESS;
    }
}
