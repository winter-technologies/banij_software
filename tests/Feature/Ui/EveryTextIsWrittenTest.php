<?php

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Symfony\Component\Finder\SplFileInfo;

/*
 * A text that is asked for but not written shows its key instead, as the
 * Partner code box did with "auth.register.referral_placeholder" (owner,
 * 2027-01-02). Every key named in the code must be in the English files, which
 * the other language falls back to.
 */

/** @return array<string, array<string, mixed>> */
function writtenTexts(): array
{
    return collect(File::files(lang_path('en')))
        ->mapWithKeys(fn (SplFileInfo $file): array => [$file->getFilenameWithoutExtension() => require $file->getPathname()])
        ->all();
}

/**
 * The keys among these that no English file has, each with the file asking.
 *
 * @param  array<string, list<string>>  $asked
 * @return list<string>
 */
function unwrittenTexts(array $asked): array
{
    $texts = writtenTexts();
    $missing = [];

    foreach ($asked as $file => $keys) {
        foreach (array_unique($keys) as $key) {
            if (! Arr::has($texts, $key)) {
                $missing[] = "{$key} ({$file})";
            }
        }
    }

    return $missing;
}

it('has every text a screen asks for by name', function () {
    $groups = implode('|', array_keys(writtenTexts()));
    $asked = [];

    foreach (File::allFiles(resource_path('js')) as $file) {
        if (! in_array($file->getExtension(), ['ts', 'tsx'], true) || str_contains($file->getFilename(), '.test.')) {
            continue;
        }

        // Everything between the brackets of `t(…)`, so a choice of two keys counts as both.
        preg_match_all('/\bt\(((?:[^()]|\([^()]*\))*)\)/', $file->getContents(), $calls);
        preg_match_all("/'((?:{$groups})(?:\.[A-Za-z0-9_-]+)+)'/", implode("\n", $calls[1]), $keys);

        $asked[$file->getRelativePathname()] = $keys[1];
    }

    expect(array_sum(array_map(count(...), $asked)))->toBeGreaterThan(5000)
        ->and(unwrittenTexts($asked))->toBe([]);
});

it('has every text the server asks for by name', function () {
    $groups = implode('|', array_keys(writtenTexts()));
    $asked = [];

    foreach ([app_path(), resource_path('views'), base_path('routes')] as $folder) {
        foreach (File::allFiles($folder) as $file) {
            // A key that goes on (`'group.'.$value`) is not whole, and a comment asks for nothing.
            $code = preg_replace('#^\s*(?:\*|//).*$#m', '', $file->getContents());
            preg_match_all("/(?:\b__|\btrans|\btrans_choice|@lang)\(\s*'((?:{$groups})(?:\.[A-Za-z0-9_-]+)+)'\s*[,)]/", (string) $code, $keys);

            $asked[$file->getRelativePathname()] = $keys[1];
        }
    }

    expect(array_sum(array_map(count(...), $asked)))->toBeGreaterThan(1000)
        ->and(unwrittenTexts($asked))->toBe([]);
});
