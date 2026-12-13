<?php declare(strict_types=1);
/*
 * This file is part of Ender\Asset.
 *
 * Copyright (c) Galactic-Shrine <support@galactic-shrine.com> and Contributors
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */
namespace GalacticShrine\Ender\Asset;

final class AssetException extends \InvalidArgumentException implements \GalacticShrine\Translation\Contracts\TranslatableExceptionInterface {

    public function __construct(public readonly string $MessageKey, string $Fallback) {
        
        parent::__construct($Fallback);
    }

    public function GetTranslatableMessage(): \GalacticShrine\Translation\Contracts\TranslatableMessage
    {
        return new \GalacticShrine\Translation\Contracts\TranslatableMessage($this->MessageKey, [], $this->getMessage(), 'exceptions');
    }
}
