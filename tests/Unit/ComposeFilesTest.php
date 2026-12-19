<?php

function extractAppEnvironmentAnchor(string $path): string
{
    $contents = file_get_contents($path);
    if ($contents === false) {
        return '';
    }

    $lines = preg_split("/\R/", $contents);
    if ($lines === false) {
        return '';
    }

    $start = null;
    $end = count($lines);

    foreach ($lines as $index => $line) {
        if ($start === null) {
            if (preg_match('/^x-app-environment: &app-environment$/', $line) === 1) {
                $start = $index;
            }

            continue;
        }

        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]*:/', $line) === 1) {
            $end = $index;
            break;
        }
    }

    if ($start === null) {
        return '';
    }

    return implode("\n", array_slice($lines, $start, $end - $start));
}

it('keeps the x-app-environment anchor identical across compose files', function (): void {
    $root = dirname(__DIR__, 2);

    $devAnchor = extractAppEnvironmentAnchor($root.'/docker-compose.yml');
    $prodAnchor = extractAppEnvironmentAnchor($root.'/docker-compose.prod.yml');

    expect($devAnchor)->not->toBe('')
        ->and($prodAnchor)->not->toBe('')
        ->and(rtrim($devAnchor))->toBe(rtrim($prodAnchor));
});
