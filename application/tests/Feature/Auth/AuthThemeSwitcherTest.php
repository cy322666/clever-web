<?php

namespace Tests\Feature\Auth;

use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AuthThemeSwitcherTest extends TestCase
{
    #[TestWith(['login'])]
    #[TestWith(['register'])]
    public function test_the_header_offers_the_three_panel_themes_outside_the_form(string $page): void
    {
        $response = $this->get(route("filament.app.auth.{$page}"))->assertOk();
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent(), LIBXML_NONET);
        $xpath = new DOMXPath($document);

        $this->assertCount(1, $xpath->query('//*[@class="fi-theme-switcher"]'));
        $buttons = $xpath->query('//*[@class="fi-simple-layout-header"]//*[@class="fi-theme-switcher"]//button');
        $this->assertCount(3, $buttons);
        foreach (['light', 'dark', 'system'] as $index => $mode) {
            $button = $buttons->item($index);
            $this->assertSame('button', $button->getAttribute('type'));
            $this->assertSame(__("filament-panels::layout.actions.theme_switcher.{$mode}.label"), $button->getAttribute('aria-label'));
            $this->assertCount(1, $button->getElementsByTagName('svg'));
        }
        $this->assertCount(0, $xpath->query('//form//*[@class="fi-theme-switcher"]'));
    }

    public function test_other_simple_pages_keep_their_existing_header(): void
    {
        $this->get(route('filament.app.auth.password-reset.request'))->assertOk()->assertDontSee('fi-theme-switcher');
    }
}
