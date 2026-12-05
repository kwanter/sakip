<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-04): at 900px viewport height the
 * sidebar's "Admin Panel" entry sat below the fold with no scroll affordance,
 * because the navigation column could not shrink and the footer had no fixed
 * basis. The shell is a three-row flex column: header, scrollable nav, pinned
 * footer.
 */
class ModernLayoutSidebarLayoutTest extends TestCase
{
    use RefreshDatabase;

    public static function layoutProvider(): array
    {
        return [
            'modern shell' => ['layouts/modern.blade.php'],
        ];
    }

    #[Test]
    #[DataProvider('layoutProvider')]
    public function the_sidebar_keeps_its_three_rows_in_order(string $view): void
    {
        $markup = file_get_contents(resource_path('views/'.$view));

        $logo = strpos($markup, 'sidebar-logo');
        $nav = strpos($markup, 'sidebar-nav');
        $footer = strpos($markup, 'sidebar-footer');

        $this->assertNotFalse($logo, "{$view} has no sidebar logo row");
        $this->assertNotFalse($nav, "{$view} has no sidebar navigation row");
        $this->assertNotFalse($footer, "{$view} has no sidebar footer row");

        $this->assertTrue($logo < $nav, "{$view}: the logo row must precede the navigation");
        $this->assertTrue($nav < $footer, "{$view}: the navigation must precede the footer");
    }

    #[Test]
    public function the_navigation_row_may_shrink_and_scroll(): void
    {
        $css = $this->sidebarNavRule();

        $this->assertStringContainsString('overflow-y: auto', $css);
        $this->assertStringContainsString('min-height: 0', $css);
    }

    #[Test]
    public function the_footer_row_keeps_its_height(): void
    {
        $css = $this->cssRule('.sidebar-footer');

        $this->assertStringContainsString('flex-shrink: 0', $css);
    }

    private function sidebarNavRule(): string
    {
        return $this->cssRule('.sidebar-nav');
    }

    private function cssRule(string $selector): string
    {
        $css = file_get_contents(public_path('css/modern-sakip.css'));

        // Match the first top-level rule whose selector is exactly this one,
        // so nested/derived selectors (.sidebar-nav.foo) do not satisfy it.
        $pattern = '/\n'.preg_quote($selector, '/').'\s*\{([^}]*)\}/';

        $this->assertSame(1, preg_match($pattern, $css, $matches), "no rule found for {$selector}");

        return $matches[1];
    }
}
