<?php

namespace Tests\Feature;

use Tests\TestCase;

class SiteSocialCardTest extends TestCase
{
    private function configSource(): string
    {
        $path = base_path('site/.vitepress/config.mts');
        $this->assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private function staticHeadBlock(string $source): string
    {
        $start = strpos($source, 'head: [');
        $this->assertNotFalse($start, 'head array not found');

        $end = strpos($source, "\n    ],", $start);
        $this->assertNotFalse($end, 'head array closing not found');

        return substr($source, $start, $end - $start + strlen("\n    ],"));
    }

    public function test_static_head_carries_no_og_title_description_or_url_meta_entry(): void
    {
        $head = $this->staticHeadBlock($this->configSource());

        foreach (['og:title', 'og:description', 'og:url'] as $property) {
            $this->assertStringNotContainsString($property, $head, "static head still carries {$property}");
        }
    }

    public function test_a_transform_hook_emits_og_url_title_and_description(): void
    {
        $source = $this->configSource();

        $this->assertStringContainsString('transformPageData', $source, 'transformPageData hook missing');

        foreach (['og:url', 'og:title', 'og:description'] as $property) {
            $this->assertStringContainsString($property, $source, "hook does not reference {$property}");
        }
    }

    public function test_static_og_image_site_name_and_twitter_card_remain(): void
    {
        $head = $this->staticHeadBlock($this->configSource());

        $this->assertStringContainsString('og:image', $head);
        $this->assertStringContainsString('og:site_name', $head);
        $this->assertStringContainsString('twitter:card', $head);
    }
}
