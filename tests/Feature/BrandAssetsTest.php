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
}
