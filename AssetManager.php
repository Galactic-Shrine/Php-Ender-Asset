<?php
declare(strict_types=1);
namespace GalacticShrine\Ender\Asset;

/** Generates local, deterministic URLs. Does not fetch or serve files. */
final readonly class AssetManager
{
    public function __construct(private string $BasePath = '/assets', private ?string $Version = null)
    {
        if (!preg_match('#\A/(?:[A-Za-z0-9_-]+(?:/[A-Za-z0-9_-]+)*)?\z#D', $BasePath)) {
            throw new AssetException('ender.asset.invalid_base', 'Asset base path must be a local absolute URL path.');
        }
        if ($Version !== null && (strlen($Version) > 128 || preg_match('/[\x00-\x1f\x7f]/', $Version))) {
            throw new AssetException('ender.asset.invalid_version', 'Invalid asset version.');
        }
    }

    public function Url(string $Path): string
    {
        if ($Path === '' || strlen($Path) > 1024 || !preg_match('#\A[A-Za-z0-9._-]+(?:/[A-Za-z0-9._-]+)*\z#D', $Path)) {
            throw new AssetException('ender.asset.invalid_path', 'Asset paths must be relative local paths.');
        }
        foreach (explode('/', $Path) as $Segment) {
            if ($Segment === '.' || $Segment === '..') {
                throw new AssetException('ender.asset.traversal', 'Asset path traversal is forbidden.');
            }
        }
        $Url = rtrim($this->BasePath, '/') . '/' . $Path;
        return $this->Version === null ? $Url : $Url . '?v=' . rawurlencode($this->Version);
    }
}
