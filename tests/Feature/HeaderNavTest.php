<?php

namespace Tests\Feature;

use App\Models\Category;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Regression: PR #5 dynamic desktop nav used take(2), which cut
 * Royal Mukhwas (sort_order 3) from the desktop header.
 */
class HeaderNavTest extends TestCase
{
    use RefreshDatabase;

    public function test_desktop_header_shows_royal_mukhwas_category(): void
    {
        foreach ([
            ['Traditional Pickles (Achar)', 'traditional-pickles', 1, true],
            ['Sweet Pickles & Murabba', 'sweet-pickles-murabba', 2, true],
            ['Royal Mukhwas', 'royal-mukhwas', 3, true],
            ['Ayurvedic Digestives & Candies', 'ayurvedic-digestives', 4, true],
            ['Hidden Category', 'hidden-category', 5, false],
        ] as [$name, $slug, $sortOrder, $isActive]) {
            Category::create([
                'name' => $name,
                'slug' => $slug,
                'is_active' => $isActive,
                'sort_order' => $sortOrder,
            ]);
        }

        $html = $this->get('/')->assertOk()->getContent();

        $start = strpos($html, 'Desktop Nav Links');
        $end = strpos($html, 'Search &amp; Actions');
        if ($end === false) {
            $end = strpos($html, 'Search & Actions');
        }
        $this->assertNotFalse($start, 'Desktop nav marker not found');
        $this->assertNotFalse($end, 'Desktop nav end marker not found');

        $desktopNav = substr($html, $start, $end - $start);

        $this->assertStringContainsString('Royal Mukhwas', $desktopNav);
        $this->assertStringContainsString('/category/royal-mukhwas', $desktopNav);
        $this->assertStringContainsString('Ayurvedic Digestives', $desktopNav);
        $this->assertStringNotContainsString('Hidden Category', $desktopNav);
    }
}
