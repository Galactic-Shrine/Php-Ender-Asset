<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Asset;

/** Project-owned declarations for local asset sources. */
final readonly class AssetConfiguration
{
    public const APPLICATION = [
        'CSS' => ['css'],
        'JS' => ['js', 'mjs'],
        'Images' => ['apng', 'avif', 'gif', 'ico', 'jpg', 'jpeg', 'png', 'svg', 'webp'],
        'JSON' => ['json'],
    ];

    private const VENDOR = ['css', 'js', 'mjs', 'apng', 'avif', 'gif', 'ico', 'jpg', 'jpeg', 'png', 'svg', 'webp',
        'json', 'woff', 'woff2', 'ttf', 'otf', 'eot', 'wasm'];

    /** @param array<string,string> $Sources @param list<string> $Exclude */
    private function __construct(public array $Sources, public array $Exclude) {}

    public static function Load(AssetFiles $Files): self
    {
        $Default = [
            'application' => [],
            'vendor' => [],
            'exclude' => [],
        ];
        $Path = 'config/packages/assets.json';
        $Config = file_exists($Files->Path($Path)) ? $Files->Json($Path)
            : ['application' => self::DefaultApplication($Files)] + $Default;
        foreach ($Config as $Key => $Value) {
            if (!array_key_exists($Key, $Default) || !is_array($Value)) {
                throw new AssetException('ender.asset.invalid_path', 'Unknown or invalid asset configuration option.');
            }
        }
        $Sources = [];
        foreach ($Config['application'] ?? [] as $Target => $Source) {
            if (!isset(self::APPLICATION[$Target])) {
                throw new AssetException('ender.asset.invalid_path', 'Unknown application asset destination.');
            }
            $Sources[$Target] = self::Source($Source, ['assets']);
        }
        foreach ($Config['vendor'] ?? [] as $Package => $Source) {
            if (!is_string($Package) || !preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/D', $Package)) {
                throw new AssetException('ender.asset.invalid_path', 'A front-end dependency requires a single package name.');
            }
            $Sources['Vendor/' . $Package] = self::Source($Source, ['assets', 'vendor', 'node_modules']);
        }
        self::AssertUniquePaths(array_keys($Sources));
        $Exclude = $Config['exclude'] ?? [];
        if (!array_is_list($Exclude)) {
            throw new AssetException('ender.asset.invalid_path', 'Asset exclusions must be a list.');
        }
        foreach ($Exclude as $Pattern) {
            if (!is_string($Pattern) || !preg_match('#\A[A-Za-z0-9_@*-][A-Za-z0-9_@.*?/-]*\z#D', $Pattern)
                || in_array('..', explode('/', $Pattern), true)) {
                throw new AssetException('ender.asset.invalid_path', 'Invalid asset exclusion pattern.');
            }
        }
        return new self($Sources, $Exclude);
    }

    private static function DefaultApplication(AssetFiles $Files): array
    {
        $Directory = $Files->Path('assets');
        $Names = is_dir($Directory) ? scandir($Directory, SCANDIR_SORT_NONE) : [];
        $Sources = [];
        foreach (['CSS' => 'styles', 'JS' => 'scripts', 'Images' => 'images', 'JSON' => 'json'] as $Target => $Legacy) {
            foreach ([$Target, $Legacy] as $DirectoryName) {
                if (in_array($DirectoryName, $Names ?: [], true)) {
                    $Sources[$Target] = 'assets/' . $DirectoryName;
                    break;
                }
            }
        }
        return $Sources;
    }

    /** @param list<string> $Roots */
    private static function Source(mixed $Source, array $Roots): string
    {
        if (!is_string($Source) || !in_array(explode('/', $Source, 2)[0], $Roots, true)) {
            throw new AssetException('ender.asset.invalid_path', 'Asset sources must use a supported local source directory.');
        }
        return AssetFiles::Relative($Source);
    }

    public function Excludes(string $Path): bool
    {
        foreach ($this->Exclude as $Pattern) {
            if (str_ends_with($Pattern, '/') ? str_starts_with($Path, $Pattern) : fnmatch($Pattern, $Path, FNM_PATHNAME)) {
                return true;
            }
        }
        return false;
    }

    public static function Allows(string $Logical): bool
    {
        $Parts = explode('/', $Logical);
        $Root = $Parts[0];
        $Formats = $Root === 'Vendor' && count($Parts) >= 3 && preg_match('/\A[A-Za-z][A-Za-z0-9_-]*\z/D', $Parts[1])
            ? self::VENDOR : (self::APPLICATION[$Root] ?? []);
        return count($Parts) >= 2 && in_array(strtolower(pathinfo($Logical, PATHINFO_EXTENSION)), $Formats, true)
            && !preg_match('#\.(?:php[0-9]*|phtml|phar|scss|sass)(?:[./]|\z)#i', $Logical);
    }

    /** @param list<string> $Paths */
    public static function AssertUniquePaths(array $Paths): void
    {
        $Seen = [];
        foreach ($Paths as $Path) {
            $Prefix = '';
            foreach (explode('/', $Path) as $Part) {
                $Prefix .= '/' . $Part;
                $Folded = strtolower($Prefix);
                if (isset($Seen[$Folded]) && $Seen[$Folded] !== $Prefix) {
                    throw new AssetException('ender.asset.invalid_path', 'Asset paths cannot differ only by letter case.');
                }
                $Seen[$Folded] = $Prefix;
            }
        }
    }
}
