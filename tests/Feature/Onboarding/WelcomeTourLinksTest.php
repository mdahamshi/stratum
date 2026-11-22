<?php

it('renders five welcome tour slides whose Learn more links resolve to live docs pages', function () {
    $source = file_get_contents(base_path('resources/views/pages/onboarding/⚡welcome-tour.blade.php'));

    expect($source)->not->toBeFalse();

    // (a) five slide headings present
    foreach ([
        'Welcome to Storvanta',
        'Connect & discover',
        'Backup plans & repositories',
        'Restore & verification',
        "You're ready",
    ] as $heading) {
        expect(str_contains($source, $heading))->toBeTrue("missing slide heading: {$heading}");
    }

    // (b) every docs.storvanta.app URL maps to an existing site/<path>.md file
    preg_match_all('/https:\/\/docs\.storvanta\.app(\/[^\s"\'<>)]+)/', $source, $matches);
    $urls = $matches[1] ?? [];

    expect(count($urls))->toBe(5);

    foreach ($urls as $rawPath) {
        [$path, $fragment] = array_pad(explode('#', $rawPath, 2), 2, null);
        $file = base_path('site'.$path.'.md');

        expect(file_exists($file))->toBeTrue("missing docs page: site{$path}.md");

        // (c) any fragment's hyphen-separated words appear in the target file
        if ($fragment !== null && $fragment !== '') {
            $content = strtolower((string) file_get_contents($file));
            foreach (explode('-', $fragment) as $word) {
                if ($word === '') {
                    continue;
                }
                expect(str_contains($content, strtolower($word)))->toBeTrue(
                    "fragment word '{$word}' not found in site{$path}.md"
                );
            }
        }
    }
});
