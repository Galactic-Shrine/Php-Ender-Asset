<?php

declare(strict_types=1);

namespace GalacticShrine\Ender\Asset;

/** Stages local files, publishes releases and keeps the private publication index. */
final readonly class AssetPublisher
{
    private const STORAGE = 'var/storage/assets/';
    private const INSTALLED = self::STORAGE . 'installed.json';
    private const STATE = self::STORAGE . 'releases.json';
    private AssetFiles $Files;

    public function __construct(string $ProjectDirectory)
    {
        $this->Files = new AssetFiles($ProjectDirectory);
    }

    /** @return array<string,string> Logical paths mapped to public relative paths. */
    public function Urls(): array
    {
        $State = $this->State();
        return $State['active'] === null ? [] : self::Layout($State['releases'][$State['active']])[0];
    }

    public function Install(): int
    {
        return $this->Locked(function (): int {
            $Configuration = AssetConfiguration::Load($this->Files);
            $Installed = [];
            foreach ($Configuration->Sources as $Target => $Source) {
                $Root = $this->Files->Path($Source);
                if (!is_dir($Root)) {
                    throw new AssetException('ender.asset.invalid_path', 'A configured asset source does not exist.');
                }
                $Iterator = new \RecursiveCallbackFilterIterator(
                    new \RecursiveDirectoryIterator($Root, \FilesystemIterator::SKIP_DOTS),
                    function (\SplFileInfo $File) use ($Configuration, $Target, $Root, $Source): bool {
                        $Suffix = substr(str_replace('\\', '/', $File->getPathname()), strlen($Root) + 1);
                        if (str_starts_with($File->getFilename(), '.') || $Configuration->Excludes(
                            $Target . '/' . $Suffix . ($File->isDir() ? '/' : ''),
                        )) {
                            return false;
                        }
                        if ($File->isLink()) {
                            throw new AssetException('ender.assets.file_links_forbidden', 'Links cannot be installed as assets.');
                        }
                        if ($File->isDir()) {
                            // Check the physical path before the iterator descends into a directory.
                            $this->Files->Path($Source . '/' . $Suffix);
                        }
                        return true;
                    },
                );
                foreach (new \RecursiveIteratorIterator($Iterator) as $File) {
                    $Relative = substr(str_replace('\\', '/', $File->getPathname()), strlen($Root) + 1);
                    $Logical = $Target . '/' . $Relative;
                    if (!AssetConfiguration::Allows($Logical)) {
                        continue;
                    }
                    AssetFiles::Relative($Logical);
                    $Bytes = $this->Files->Read($Source . '/' . $Relative);
                    $Hash = hash('sha256', $Bytes);
                    $Blob = self::STORAGE . 'blobs/' . $Hash;
                    if (!is_file($this->Files->Path($Blob))) {
                        $this->Files->Write($Blob, $Bytes);
                    } else {
                        $this->Blob($Hash);
                    }
                    $Installed[$Logical] = $Hash;
                }
            }
            AssetConfiguration::AssertUniquePaths(array_keys($Installed));
            ksort($Installed, SORT_STRING);
            $this->Files->Write(self::INSTALLED, self::Json($Installed));
            return count($Installed);
        });
    }

    public function Publish(): string
    {
        return $this->Locked(function (): string {
            if (!is_file($this->Files->Path(self::INSTALLED))) {
                throw new AssetException('ender.assets.copy_failed', 'Install the private asset sources before publishing.');
            }
            $Assets = self::ValidateAssets($this->Files->Json(self::INSTALLED));
            $Id = hash('sha256', self::Json($Assets));
            return $this->Activate($this->State(), $Id, $Assets);
        });
    }

    public function Restore(string $Id): string
    {
        return $this->Locked(function () use ($Id): string {
            $State = $this->State();
            if (!isset($State['releases'][$Id])) {
                throw new AssetException('ender.asset.invalid_path', 'Unknown asset release.');
            }
            return $this->Activate($State, $Id, $State['releases'][$Id]);
        });
    }

    private function Activate(array $State, string $Id, array $Assets): string
    {
        [, $Public] = self::Layout($Assets);
        $Owned = self::Ownership($State['releases']);
        AssetConfiguration::AssertUniquePaths(array_keys($Owned + $Public));
        $Changes = [];
        foreach ($Public as $Path => $Hash) {
            $Current = $this->PublicHash($Path);
            if ($Current !== null && !isset($Owned[$Path][$Current])) {
                throw new AssetException('ender.assets.copy_failed', 'Publication would overwrite an unmanaged or locally modified file.');
            }
            if ($Current !== $Hash) {
                // Check the private snapshot before recording or writing any public changes.
                $this->Blob($Hash);
                if ($Current !== null) {
                    $this->Blob($Current);
                }
                $Changes[$Path] = $Current;
            }
        }
        if (!isset($State['releases'][$Id])) {
            // Record ownership before writing, so a stopped publication can be retried.
            $State['releases'][$Id] = $Assets;
            $this->Files->Write(self::STATE, self::Json($State));
        }
        $Written = [];
        try {
            foreach ($Changes as $Path => $Current) {
                if ($this->PublicHash($Path) !== $Current) {
                    throw new AssetException('ender.assets.copy_failed', 'A public asset changed during publication.');
                }
                $this->Files->Write('public/' . $Path, $this->Blob($Public[$Path]));
                $Written[$Path] = $Current;
            }
            if ($State['active'] !== $Id) {
                $State['active'] = $Id;
                $this->Files->Write(self::STATE, self::Json($State));
            }
        } catch (\Throwable $Error) {
            foreach ($Written as $Path => $Current) {
                if ($Current !== null && $this->PublicHash($Path) === $Public[$Path]) {
                    $this->Files->Write('public/' . $Path, $this->Blob($Current));
                }
            }
            throw $Error;
        }
        return $Id;
    }

    /** @return array{releases:list<string>, files:list<string>, snapshots:list<string>, retained:list<string>, token:string, executed:bool} */
    public function Prune(int $Oldest, ?string $Confirm = null): array
    {
        if ($Oldest < 1) {
            throw new AssetException('ender.asset.invalid_path', 'The number of old releases must be positive.');
        }
        return $this->Locked(function () use ($Oldest, $Confirm): array {
            $State = $this->State();
            $Old = $State['releases'];
            unset($Old[$State['active'] ?? '']);
            $Selected = array_slice($Old, 0, $Oldest, true);
            $Retained = array_diff_key($State['releases'], $Selected);
            $Candidates = array_diff_key(self::Ownership($Selected), self::Ownership($Retained));
            $Delete = [];
            $Keep = [];
            foreach ($Candidates as $Path => $Hashes) {
                $Current = $this->PublicHash($Path);
                if ($Current !== null) {
                    if (isset($Hashes[$Current])) {
                        $Delete[$Path] = $Current;
                    } else {
                        $Keep[] = $Path;
                    }
                }
            }
            $Installed = self::ValidateAssets($this->Files->Json(self::INSTALLED));
            $Protected = self::Hashes([$Installed, ...array_values($Retained)]);
            $Snapshots = array_keys(array_diff_key(self::Hashes($Selected), $Protected));
            $Snapshots = array_values(array_filter($Snapshots, $this->HasSnapshot(...)));
            $Token = hash('sha256', self::Json([$State, array_keys($Selected), $Delete, $Snapshots, $Keep]));
            if ($Confirm !== null) {
                if (!hash_equals($Token, $Confirm)) {
                    throw new AssetException('ender.asset.invalid_path', 'The cleanup approval does not match the current preview.');
                }
                foreach ($Delete as $Path => $Hash) {
                    if ($this->PublicHash($Path) !== $Hash || !unlink($this->Files->Path('public/' . $Path))) {
                        throw new AssetException('ender.assets.copy_failed', 'A public file changed or could not be removed.');
                    }
                }
                $State['releases'] = $Retained;
                $this->Files->Write(self::STATE, self::Json($State));
                foreach ($Snapshots as $Hash) {
                    if ($this->HasSnapshot($Hash) && !unlink($this->Files->Path(self::STORAGE . 'blobs/' . $Hash))) {
                        throw new AssetException('ender.assets.copy_failed', 'A private asset snapshot could not be removed.');
                    }
                }
            }
            return ['releases' => array_keys($Selected), 'files' => array_keys($Delete), 'snapshots' => $Snapshots, 'retained' => $Keep,
                'token' => $Token, 'executed' => $Confirm !== null];
        });
    }

    private function State(): array
    {
        $State = $this->Files->Json(self::STATE, ['active' => null, 'releases' => []]);
        if (array_keys($State) !== ['active', 'releases'] || !is_array($State['releases'])
            || ($State['active'] !== null && (!is_string($State['active']) || !isset($State['releases'][$State['active']])))) {
            throw new AssetException('ender.asset.invalid_path', 'The private asset index is invalid.');
        }
        foreach ($State['releases'] as $Id => $Assets) {
            if (!is_array($Assets) || $Id !== hash('sha256', self::Json(self::ValidateAssets($Assets)))) {
                throw new AssetException('ender.asset.invalid_path', 'An asset release does not match its private index.');
            }
        }
        return $State;
    }

    private static function ValidateAssets(array $Assets): array
    {
        foreach ($Assets as $Path => $Hash) {
            if (!is_string($Path) || !AssetConfiguration::Allows(AssetFiles::Relative($Path))
                || !is_string($Hash) || !preg_match('/\A[a-f0-9]{64}\z/D', $Hash)) {
                throw new AssetException('ender.asset.invalid_path', 'An invalid asset entry was rejected.');
            }
        }
        AssetConfiguration::AssertUniquePaths(array_keys($Assets));
        ksort($Assets, SORT_STRING);
        return $Assets;
    }

    private static function Layout(array $Assets): array
    {
        $Urls = [];
        $Files = $Assets;
        foreach ($Assets as $Path => $Hash) {
            $Public = strtolower(pathinfo($Path, PATHINFO_EXTENSION)) === 'css'
                ? substr($Path, 0, -4) . '.' . $Hash . substr($Path, -4) : $Path;
            if (isset($Files[$Public]) && $Files[$Public] !== $Hash) {
                throw new AssetException('ender.asset.invalid_path', 'A versioned asset name conflicts with another file.');
            }
            $Files[$Public] = $Hash;
            $Urls[$Path] = $Public;
        }
        AssetConfiguration::AssertUniquePaths(array_keys($Files));
        return [$Urls, $Files];
    }

    private static function Ownership(array $Releases): array
    {
        $Owned = [];
        foreach ($Releases as $Assets) {
            foreach (self::Layout($Assets)[1] as $Path => $Hash) {
                $Owned[$Path][$Hash] = true;
            }
        }
        return $Owned;
    }

    private static function Hashes(array $Releases): array
    {
        $Hashes = [];
        foreach ($Releases as $Assets) {
            foreach ($Assets as $Hash) {
                $Hashes[$Hash] = true;
            }
        }
        return $Hashes;
    }

    private function PublicHash(string $Path): ?string
    {
        $File = $this->Files->Path('public/' . $Path);
        if (!file_exists($File)) {
            return null;
        }
        $Hash = is_file($File) ? hash_file('sha256', $File) : false;
        if ($Hash === false) {
            throw new AssetException('ender.assets.copy_failed', 'A public asset destination is not a readable file.');
        }
        return $Hash;
    }

    private function Blob(string $Hash): string
    {
        $Bytes = $this->Files->Read(self::STORAGE . 'blobs/' . $Hash);
        if (hash('sha256', $Bytes) !== $Hash) {
            throw new AssetException('ender.assets.copy_failed', 'A private asset snapshot has been modified.');
        }
        return $Bytes;
    }

    private function HasSnapshot(string $Hash): bool
    {
        $File = $this->Files->Path(self::STORAGE . 'blobs/' . $Hash);
        return is_file($File) && hash_file('sha256', $File) === $Hash;
    }

    private function Locked(\Closure $Operation): mixed
    {
        $Handle = fopen($this->Files->Path(self::STORAGE . 'workflow.lock', true), 'c+b');
        if ($Handle === false) {
            throw new AssetException('ender.assets.copy_failed', 'Unable to open the private asset lock.');
        }
        try {
            if (!flock($Handle, LOCK_EX)) {
                throw new AssetException('ender.assets.copy_failed', 'Unable to lock the asset workflow.');
            }
            return $Operation();
        } finally {
            fclose($Handle);
        }
    }

    private static function Json(array $Data): string
    {
        return json_encode($Data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
