#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Automated Release Metadata & Documentation Consistency Verifier
 *
 * Checks:
 *  1. composer.json metadata (name, description, license, require.php, autoload, providers)
 *  2. ServiceProvider::VERSION constant (if defined in src/*ServiceProvider.php)
 *  3. Latest git semver tag (or explicit --tag=<ref> on tag push)
 *  4. CHANGELOG.md top version heading
 *  5. README.md concrete `./lnms plugin:add <package> <version>` version(s)
 *  6. docs/INSTALL.md concrete `./lnms plugin:add <package> <version>` version(s) (if present)
 *  7. Upgrade / install instructions include Laravel cache clears (config:clear, view:clear, route:clear)
 */

$root = dirname(__DIR__);
$explicitTag = null;
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--tag=')) {
        $explicitTag = ltrim(trim(substr($arg, 6)), 'vV');
    }
}

$errors = [];
$checks = [];

$normalize = static function (?string $v): ?string {
    if ($v === null) {
        return null;
    }
    $clean = ltrim(trim($v), 'vV');

    return preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $clean) === 1 ? $clean : null;
};

// 1. Verify composer.json metadata
$composerPath = $root.'/composer.json';
if (! is_file($composerPath)) {
    $errors[] = 'composer.json is missing.';
    $composer = [];
} else {
    $composer = json_decode((string) file_get_contents($composerPath), true);
    if (! is_array($composer)) {
        $errors[] = 'composer.json contains invalid JSON.';
        $composer = [];
    }
}

$packageName = (string) ($composer['name'] ?? '');
if ($packageName === '' || ! str_contains($packageName, '/')) {
    $errors[] = 'composer.json missing valid "name" (vendor/package).';
}
if (trim((string) ($composer['description'] ?? '')) === '') {
    $errors[] = 'composer.json missing "description".';
}
if (empty($composer['license'])) {
    $errors[] = 'composer.json missing "license".';
}
if (empty($composer['require']['php'])) {
    $errors[] = 'composer.json missing "require.php".';
}
$psr4 = is_array($composer['autoload']['psr-4'] ?? null) ? $composer['autoload']['psr-4'] : [];
if ($psr4 === []) {
    $errors[] = 'composer.json missing "autoload.psr-4".';
}
$providers = is_array($composer['extra']['laravel']['providers'] ?? null)
    ? $composer['extra']['laravel']['providers']
    : [];
if ($providers === []) {
    $errors[] = 'composer.json missing "extra.laravel.providers".';
} else {
    foreach ($providers as $providerClass) {
        $mapped = false;
        foreach ($psr4 as $nsPrefix => $relDir) {
            if (str_starts_with((string) $providerClass, (string) $nsPrefix)) {
                $relPath = str_replace('\\', '/', substr((string) $providerClass, strlen((string) $nsPrefix))).'.php';
                $full = rtrim($root.'/'.trim((string) $relDir, '/'), '/').'/'.$relPath;
                if (is_file($full)) {
                    $mapped = true;
                }
                break;
            }
        }
        if (! $mapped) {
            $errors[] = "composer.json provider {$providerClass} does not resolve to an existing PSR-4 file.";
        }
    }
}
$composerVersion = isset($composer['version']) ? $normalize((string) $composer['version']) : null;
$checks[] = "composer.json: {$packageName} (license: ".(is_array($composer['license'] ?? null) ? implode(',', $composer['license']) : (string) ($composer['license'] ?? 'n/a')).')';

// 2. Detect ServiceProvider::VERSION constant (if defined)
$providerVersion = null;
$providerVersionFile = null;
foreach (glob($root.'/src/*ServiceProvider.php') ?: [] as $spFile) {
    $src = (string) file_get_contents($spFile);
    if (preg_match('/\bconst\s+VERSION\s*=\s*[\'"]([^\'"]+)[\'"]\s*;/', $src, $m) === 1) {
        $providerVersion = $normalize($m[1]);
        $providerVersionFile = basename($spFile);
        break;
    }
}
if ($providerVersion !== null) {
    $checks[] = "{$providerVersionFile}::VERSION = {$providerVersion}";
}

// 3. Detect latest git semver tag
$latestGitTag = null;
$gitTagsRaw = @shell_exec('git -C '.escapeshellarg($root).' tag --sort=-v:refname 2>/dev/null');
if (is_string($gitTagsRaw) && trim($gitTagsRaw) !== '') {
    foreach (preg_split('/\R/', trim($gitTagsRaw)) ?: [] as $t) {
        $norm = $normalize($t);
        if ($norm !== null) {
            $latestGitTag = $norm;
            break;
        }
    }
}
if ($latestGitTag !== null) {
    $checks[] = "Latest git tag: {$latestGitTag}";
}

// 4. Parse CHANGELOG.md top version heading
$changelogPath = $root.'/CHANGELOG.md';
$changelogVersion = null;
if (! is_file($changelogPath)) {
    $errors[] = 'CHANGELOG.md is missing.';
} else {
    $clContent = (string) file_get_contents($changelogPath);
    if (preg_match('/^##\s+\[?v?(\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?)\]?/m', $clContent, $m) === 1) {
        $changelogVersion = $normalize($m[1]);
        $checks[] = "CHANGELOG.md top version: {$changelogVersion}";
    } else {
        $errors[] = 'CHANGELOG.md does not contain a semver heading (expected `## vX.Y.Z` or `## X.Y.Z`).';
    }
}

// Determine authoritative expected release version
$expectedVersion = $explicitTag !== null
    ? $normalize($explicitTag)
    : ($providerVersion ?? $changelogVersion ?? $latestGitTag);

if ($expectedVersion === null) {
    $errors[] = 'Unable to determine expected release version from tag, ServiceProvider::VERSION, or CHANGELOG.md.';
} else {
    if ($explicitTag !== null) {
        $checks[] = "Release tag under verification: {$expectedVersion}";
    }
    if ($providerVersion !== null && $providerVersion !== $expectedVersion) {
        $errors[] = "{$providerVersionFile}::VERSION ({$providerVersion}) does not match expected release version ({$expectedVersion}).";
    }
    if ($composerVersion !== null && $composerVersion !== $expectedVersion) {
        $errors[] = "composer.json version ({$composerVersion}) does not match expected release version ({$expectedVersion}).";
    }
    if ($changelogVersion !== null && $changelogVersion !== $expectedVersion) {
        $errors[] = "CHANGELOG.md top version ({$changelogVersion}) does not match expected release version ({$expectedVersion}).";
    }
    if ($explicitTag === null && $latestGitTag !== null && version_compare($expectedVersion, $latestGitTag, '<')) {
        $errors[] = "Current documented/code version ({$expectedVersion}) lags behind latest git tag ({$latestGitTag}).";
    }
}

// 5 & 6. Verify README.md (and optional docs/INSTALL.md) install versions & Laravel cache-clear instructions
$docFiles = ['README.md'];
if (is_file($root.'/docs/INSTALL.md')) {
    $docFiles[] = 'docs/INSTALL.md';
}

$quotedPkg = preg_quote($packageName, '/');
foreach ($docFiles as $relDoc) {
    $fullDoc = $root.'/'.$relDoc;
    if (! is_file($fullDoc)) {
        $errors[] = "{$relDoc} is missing.";
        continue;
    }
    $content = (string) file_get_contents($fullDoc);

    $foundVersions = [];
    if ($packageName !== '' && preg_match_all('/lnms\s+plugin:add\s+'.$quotedPkg.'\s+v?(\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?)\b/', $content, $matches) > 0) {
        $foundVersions = array_values(array_unique($matches[1]));
    }

    if ($foundVersions === []) {
        $errors[] = "{$relDoc} is missing a concrete `./lnms plugin:add {$packageName} <x.y.z>` install command.";
    } else {
        $checks[] = "{$relDoc} install version(s): ".implode(', ', $foundVersions);
        if ($expectedVersion !== null) {
            foreach ($foundVersions as $fv) {
                if ($fv !== $expectedVersion) {
                    $errors[] = "{$relDoc} references outdated install version {$fv} (expected {$expectedVersion}).";
                }
            }
        }
    }

    foreach (['config:clear', 'view:clear', 'route:clear'] as $artisanCmd) {
        if (! str_contains($content, $artisanCmd)) {
            $errors[] = "{$relDoc} upgrade/install instructions are missing `php artisan {$artisanCmd}`.";
        }
    }
}

foreach ($checks as $line) {
    fwrite(STDOUT, "  [OK] {$line}\n");
}

if ($errors !== []) {
    fwrite(STDERR, "\nRelease consistency check FAILED:\n");
    foreach ($errors as $err) {
        fwrite(STDERR, "  [FAIL] {$err}\n");
    }
    exit(1);
}

fwrite(STDOUT, "\nRelease consistency check PASSED (version {$expectedVersion}).\n");
exit(0);
