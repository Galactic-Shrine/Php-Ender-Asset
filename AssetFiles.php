<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Asset;

/** Project-relative paths with exact spelling and no link traversal. */
final readonly class AssetFiles
{
    private string $Root;

    public function __construct(string $Root)
    {
        $Resolved = realpath($Root);
        if ($Resolved === false || !is_dir($Resolved)) {
            throw new AssetException('ender.asset.invalid_path', 'The asset project directory does not exist.');
        }
        $this->Root = str_replace('\\', '/', $Resolved);
    }

    public static function Relative(string $Path): string
    {
        if ($Path === '' || strlen($Path) > 1024) {
            throw new AssetException('ender.asset.invalid_path', 'An asset path must be relative to the project.');
        }
        foreach (explode('/', $Path) as $Part) {
            if (!preg_match('/\A[A-Za-z0-9_@][A-Za-z0-9_.@-]*\z/D', $Part)
                || str_ends_with($Part, '.') || preg_match('/\A(?:aux|con|nul|prn|com[0-9]|lpt[0-9])(?:\.|\z)/i', $Part)) {
                throw new AssetException('ender.asset.invalid_path', 'An unsafe asset path segment was rejected.');
            }
        }
        return $Path;
    }

    public function Path(string $Relative, bool $CreateParents = false): string
    {
        $Parts = explode('/', self::Relative($Relative));
        $Path = $this->Root;
        foreach ($Parts as $Index => $Part) {
            $Next = rtrim($Path, '/') . '/' . $Part;
            clearstatcache(true, $Next);
            if (is_dir($Path)) {
                $Names = scandir($Path, SCANDIR_SORT_NONE);
                if ($Names === false) {
                    throw new AssetException('ender.asset.invalid_path', 'Unable to inspect an asset directory.');
                }
                foreach ($Names as $Name) {
                    if ($Part !== $Name && strcasecmp($Part, $Name) === 0) {
                        throw new AssetException('ender.asset.invalid_path', 'An asset path conflicts with the exact spelling on disk.');
                    }
                }
            } elseif (file_exists($Path)) {
                throw new AssetException('ender.asset.invalid_path', 'An asset parent path is not a directory.');
            }
            if (is_link($Next)) {
                throw new AssetException('ender.assets.file_links_forbidden', 'Links cannot be used for asset paths.');
            }
            if (file_exists($Next)) {
                $Real = realpath($Next);
                $Actual = $Real === false ? '' : str_replace('\\', '/', $Real);
                $Matches = DIRECTORY_SEPARATOR === '\\' ? strcasecmp($Actual, $Next) === 0 : $Actual === $Next;
                if (!$Matches) {
                    throw new AssetException('ender.assets.directory_links_forbidden', 'An asset path resolves through a linked directory.');
                }
            } elseif ($CreateParents && $Index < count($Parts) - 1 && !mkdir($Next, 0755)) {
                throw new AssetException('ender.assets.directory_create_failed', 'An asset directory could not be created.');
            }
            $Path = $Next;
        }
        return $Path;
    }

    public function Read(string $Relative): string
    {
        $Path = $this->Path($Relative);
        $Content = is_file($Path) ? file_get_contents($Path) : false;
        if ($Content === false) {
            throw new AssetException('ender.assets.copy_failed', 'An asset file could not be read.');
        }
        return $Content;
    }

    public function Json(string $Relative, array $Default = []): array
    {
        $Path = $this->Path($Relative);
        if (!file_exists($Path)) {
            return $Default;
        }
        try {
            $Value = json_decode($this->Read($Relative), true, 64, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $Value = null;
        }
        if (!is_array($Value)) {
            throw new AssetException('ender.asset.invalid_path', 'An asset JSON file is invalid.');
        }
        return $Value;
    }

    public function Write(string $Relative, string $Content): void
    {
        $Path = $this->Path($Relative, true);
        $Temporary = tempnam(dirname($Path), 'ender-asset-');
        if ($Temporary === false) {
            throw new AssetException('ender.assets.copy_failed', 'Unable to prepare an asset file.');
        }
        try {
            $Directory = str_replace('\\', '/', dirname($Temporary));
            if ($Directory !== str_replace('\\', '/', dirname($Path))
                || file_put_contents($Temporary, $Content) !== strlen($Content)
                || (str_starts_with($Relative, 'public/') && !chmod($Temporary, 0644))
                || !rename($Temporary, $Path)) {
                throw new AssetException('ender.assets.copy_failed', 'An asset file could not be written.');
            }
        } finally {
            if (is_file($Temporary)) {
                unlink($Temporary);
            }
        }
    }
}
