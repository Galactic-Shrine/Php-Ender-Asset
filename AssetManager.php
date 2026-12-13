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

/** 
 * Generates local, deterministic URLs. Does not fetch or serve files.
 * 
 * Génére des URL locales et déterministes. Ne récupère ni ne sert de fichiers.
 */
final readonly class AssetManager {

    /** @param array<string,string> $Published */
    public function __construct(private string $BasePath = '/Assets', private ?string $Version = null,
        private array $Published = [], private bool $PublicLayout = false) {

        if (!preg_match('#\A/(?:[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*)?\z#D', $BasePath)) {

            throw new AssetException('ender.asset.invalid_base', 'Asset base path must be a local absolute URL path.');
        }
        if ($Version !== null && (strlen($Version) > 128 || preg_match('/[\x00-\x1f\x7f]/', $Version))) {

            throw new AssetException('ender.asset.invalid_version', 'Invalid asset version.');
        }
    }

    public function Url(string $Path): string {

        if ($Path === '' || strlen($Path) > 1024 || !preg_match('#\A[A-Za-z0-9._@-]+(?:/[A-Za-z0-9._@-]+)*\z#D', $Path)) {

            throw new AssetException('ender.asset.invalid_path', 'Asset paths must be relative local paths.');
        }

        foreach (explode('/', $Path) as $Segment) {

            if ($Segment === '.' || $Segment === '..') {

                throw new AssetException('ender.asset.traversal', 'Asset path traversal is forbidden.');
            }
        }

        $Published = $this->Published[$Path] ?? null;
        if ($Published === null && str_starts_with($Path, 'styles/')) {
            $Published = $this->Published['CSS/' . substr($Path, strlen('styles/'))] ?? null;
        }
        if ($Published !== null) {
            return '/' . AssetFiles::Relative($Published);
        }
        if ($this->PublicLayout && AssetConfiguration::Allows($Path)) {
            return '/' . AssetFiles::Relative($Path);
        }
        $Url = rtrim($this->BasePath, '/') . '/' . $Path;
        return $this->Version === null ? $Url : $Url . '?v=' . rawurlencode($this->Version);
    }
}
