<?php
namespace App\Alerts;
final class Severity
{
    public const LEVELS=['Unknown'=>0,'None'=>0,'Low'=>1,'Medium'=>2,'High'=>3,'Critical'=>4];
    public static function display(string $value): string { $label=ucfirst(strtolower($value)); return in_array($label,['Critical','High','Medium','Low'],true) ? $label : 'Unknown'; }
    public static function rank(string $value): int { return self::LEVELS[ucfirst(strtolower($value))]??0; }
}
