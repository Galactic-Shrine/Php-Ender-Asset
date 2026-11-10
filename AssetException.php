<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Asset;

final class AssetException extends \InvalidArgumentException
{
    public function __construct(public readonly string $MessageKey, string $Fallback)
    {
        parent::__construct($Fallback);
    }
}
