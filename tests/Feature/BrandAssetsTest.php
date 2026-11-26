<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class BrandAssetsTest extends TestCase
{
    public function test_app_logo_icon_contains_storvanta_checkmark_and_not_starter_kit_paths(): void
    {
        $rendered = Blade::render('<x-app-logo-icon />');

        $this->assertStringContainsString('text-recovery-teal', $rendered);
        $this->assertStringNotContainsString('M17.2 5.633', $rendered);
    }

    public function test_favicon_svg_contains_storvanta_title_and_midnight_navy_background(): void
    {
        $faviconPath = public_path('favicon.svg');
        $this->assertFileExists($faviconPath);

        $content = file_get_contents($faviconPath);

        $this->assertStringContainsString('Storvanta', $content);
        $this->assertStringContainsString('14243A', $content);
    }

    public function test_primary_accent_binds_to_access_blue_with_dark_pairs(): void
    {
        $cssPath = base_path('resources/css/app.css');
        $this->assertFileExists($cssPath);

        $content = file_get_contents($cssPath);

        // Locate the @theme block region (between @theme { and the next } at root level)
        $themeStart = strpos($content, '@theme {');
        $this->assertNotFalse($themeStart, '@theme block not found');
        $themeEnd = strpos($content, '}', $themeStart);
        $this->assertNotFalse($themeEnd, '@theme block closing not found');
        $themeBlock = substr($content, $themeStart, $themeEnd - $themeStart + 1);

        // (a) Inside @theme block: --color-accent and --color-accent-content bind to access-blue
        $this->assertStringContainsString('--color-accent: var(--color-access-blue)', $themeBlock);
        $this->assertStringContainsString('--color-accent-content: var(--color-access-blue)', $themeBlock);
        // --color-accent-foreground unchanged (var(--color-white))
        $this->assertStringContainsString('--color-accent-foreground: var(--color-white)', $themeBlock);

        // Locate the .dark block region inside @layer theme
        $darkStart = strpos($content, '@layer theme {');
        $this->assertNotFalse($darkStart, '@layer theme not found');
        $darkStart = strpos($content, '.dark {', $darkStart);
        $this->assertNotFalse($darkStart, '.dark block not found');
        $darkEnd = strpos($content, '}', $darkStart);
        $this->assertNotFalse($darkEnd, '.dark block closing not found');
        $darkBlock = substr($content, $darkStart, $darkEnd - $darkStart + 1);

        // (b) Inside .dark block: --color-accent-foreground binds to midnight-navy
        $this->assertStringContainsString('--color-accent-foreground: var(--color-midnight-navy)', $darkBlock);
        // Also verify dark block has accent and accent-content pointing to access-blue
        $this->assertStringContainsString('--color-accent: var(--color-access-blue)', $darkBlock);
        $this->assertStringContainsString('--color-accent-content: var(--color-access-blue)', $darkBlock);

        // (c) No line beginning exactly with --color-accent: references neutral-800 or white anymore
        $lines = explode("\n", $content);
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, '--color-accent:')) {
                $this->assertStringNotContainsString('var(--color-neutral-800)', $trimmed, 'Found neutral-800 reference in accent line: '.$trimmed);
                $this->assertStringNotContainsString('var(--color-white)', $trimmed, 'Found white reference in accent line: '.$trimmed);
            }
        }
    }

    public function test_site_asset_copies_are_byte_identical_to_app_copies(): void
    {
        foreach (['favicon.svg', 'apple-touch-icon.png', 'favicon.ico'] as $asset) {
            $this->assertFileExists("site/public/{$asset}");
            $this->assertFileExists("public/{$asset}");

            $this->assertSame(
                hash_file('sha256', "public/{$asset}"),
                hash_file('sha256', "site/public/{$asset}"),
                "site/public/{$asset} has drifted from public/{$asset}"
            );
        }
    }

    public function test_favicon_svg_site_copy_carries_the_storvanta_mark(): void
    {
        $siteContent = file_get_contents('site/public/favicon.svg');

        $this->assertStringContainsString('Storvanta', $siteContent);
        $this->assertStringContainsString('#14243A', $siteContent);
    }
}
