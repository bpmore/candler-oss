<?php
namespace App\Mail;
use Illuminate\Mail\Mailable;
class CandlerAlertMail extends Mailable
{
    public function __construct(public array $messageData,public string $deliveryKey) {}
    public function build(): static
    {
        return $this->subject($this->messageData['title'])->view('mail.candler-alert')
            ->withSymfonyMessage(function ($message) {
                $message->getHeaders()->addTextHeader('Resend-Idempotency-Key',$this->deliveryKey);
            });
    }
}
