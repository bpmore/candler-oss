<?php
namespace App\Notifications;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\{ShouldQueue,ShouldBeEncrypted};
use Illuminate\Notifications\Notification;

class CandlerAlert extends Notification implements ShouldQueue,ShouldBeEncrypted
{
    use Queueable;
    public int $tries=1;
    public int $timeout=120;
    public function __construct(public int $teamId,public array $deliveryIds,public string $type) { $this->onQueue('alerts'); $this->afterCommit(); }
    public function via(object $notifiable): array
    {
        return [match ($this->type) {
            'email'=>Channels\CandlerEmailChannel::class,
            'slack'=>Channels\CandlerSlackChannel::class,
            'teams'=>Channels\CandlerTeamsChannel::class,
            default=>throw new \LogicException('Unsupported alert channel.'),
        }];
    }
    public function failed(?\Throwable $error): void
    {
        app(\App\Alerts\AlertDelivery::class)->failed($this->teamId,$this->deliveryIds);
    }
}
