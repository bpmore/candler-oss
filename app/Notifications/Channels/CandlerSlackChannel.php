<?php
namespace App\Notifications\Channels;
use App\Alerts\AlertDelivery;
use App\Notifications\CandlerAlert;
class CandlerSlackChannel
{
    public function send(object $notifiable,CandlerAlert $notification): void
    {
        app(AlertDelivery::class)->send($notification->teamId,$notification->deliveryIds,'slack');
    }
}
