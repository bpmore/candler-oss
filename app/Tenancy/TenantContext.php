<?php
namespace App\Tenancy;

/** Explicit scope for a request or queued task. Missing scope fails closed. */
final class TenantContext
{
    private ?int $teamId = null;
    public function id(): ?int { return $this->teamId; }
    public function run(int $teamId, callable $callback): mixed
    {
        $previous = $this->teamId;
        $this->teamId = $teamId;
        try { return $callback(); } finally { $this->teamId = $previous; }
    }
}
