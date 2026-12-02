<?php

namespace Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Symfony\Component\Mime\Header\ParameterizedHeader;

/** Guard the CVE-2026-45070 boundary in the package actually installed. */
class MimeHeaderSecurityTest extends TestCase
{
    public function test_new_headers_reject_parameter_names_containing_header_breaks(): void
    {
        $this->expectException(RfcComplianceException::class);
        new ParameterizedHeader('Content-Type', 'text/plain', ["charset\r\nX-Candler-Injection" => 'utf-8']);
    }

    public function test_replacing_parameters_rejects_invalid_parameter_names(): void
    {
        $header = new ParameterizedHeader('Content-Type', 'text/plain', ['charset' => 'utf-8']);
        $this->expectException(RfcComplianceException::class);
        $header->setParameters(['charset;X-Candler-Injection' => 'utf-8']);
    }

    public function test_legitimate_email_parameters_still_render(): void
    {
        $header = new ParameterizedHeader('Content-Type', 'text/plain', ['charset' => 'utf-8']);
        $this->assertStringContainsString('Content-Type: text/plain; charset=utf-8', $header->toString());
    }
}
