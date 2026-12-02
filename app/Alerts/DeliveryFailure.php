<?php
namespace App\Alerts;
/** Safe text only. Never store a transport exception or provider response body. */
final class DeliveryFailure extends \RuntimeException
{
    public function __construct(string $message,public readonly bool $mayHaveSent=false) { parent::__construct($message); }
}
