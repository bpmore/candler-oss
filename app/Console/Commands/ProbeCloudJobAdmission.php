<?php

namespace App\Console\Commands;

use App\Actions\CloudAdmissionFixture;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('candler:probe-cloud-admission {--mode= : control or extension} {--run-id= : A fresh 16-64 character lowercase run ID} {--max-seconds=180 : Safety cap, from 90 to 180 seconds} {--start-gate : Wait for the disposable private cache start token} {--native-separation : Gated 110s control or single-ingress 80s extension}')]
#[Description('Run a disabled-by-default disposable Cloud lifecycle fixture once per run ID')]
class ProbeCloudJobAdmission extends Command
{
    public function handle(CloudAdmissionFixture $fixture): int
    {
        return $fixture->run((string) $this->option('mode'), (string) $this->option('run-id'),
            (string) $this->option('max-seconds'), function (array $state): void {
                $this->line(json_encode($state, JSON_THROW_ON_ERROR));
            }, (bool) $this->option('start-gate'), (bool) $this->option('native-separation'));
    }
}
