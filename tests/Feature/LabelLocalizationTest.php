<?php

namespace Tests\Feature;

use App\Models\Instansi;
use App\Models\PerformanceIndicator;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * REGRESSION (ego-browser QA 2026-12-04, F-10): indicator views rendered the
 * raw stored frequency ("Quarterly") and the profile page read a
 * `last_login_at` column that does not exist while formatting dates with an
 * English month name. Every user-facing surface is Bahasa Indonesia.
 */
class LabelLocalizationTest extends TestCase
{
    use RefreshDatabase;

    protected $seed = false;

    private Instansi $instansi;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->instansi = Instansi::factory()->create(['kode_instansi' => 'INST-LABEL']);

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->user->assignRole(Role::firstOrCreate(['name' => 'Executive'], ['guard_name' => 'web']));
    }

    public static function frequencyProvider(): array
    {
        return [
            'monthly' => ['monthly', 'Bulanan', 'Monthly'],
            'quarterly' => ['quarterly', 'Triwulanan', 'Quarterly'],
            'semester' => ['semester', 'Semesteran', 'Semester'],
            'annual' => ['annual', 'Tahunan', 'Annual'],
        ];
    }

    #[Test]
    #[DataProvider('frequencyProvider')]
    public function the_indicator_list_translates_the_frequency(string $stored, string $expected, string $english): void
    {
        PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'frequency' => $stored,
        ]);

        $html = $this->actingAs($this->user)
            ->get(route('sakip.indicators.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($expected, $html);
        $this->assertStringNotContainsString('<td>'.ucfirst($stored).'</td>', $html);
    }

    #[Test]
    public function the_indicator_detail_translates_the_frequency(): void
    {
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'frequency' => 'quarterly',
        ]);

        $this->actingAs($this->user)
            ->get(route('sakip.indicators.show', $indicator))
            ->assertOk()
            ->assertSee('Triwulanan')
            ->assertDontSee('Quarterly');
    }

    #[Test]
    public function an_unknown_frequency_falls_back_to_the_stored_value(): void
    {
        $indicator = PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'frequency' => 'quarterly',
        ]);

        // The accessor reads config('sakip.frequency_labels'); an unmapped
        // value must render as stored rather than blank or throwing.
        config()->set('sakip.frequency_labels', ['monthly' => 'Bulanan']);

        $this->assertSame('quarterly', $indicator->frequency_label);
    }

    #[Test]
    public function the_profile_page_renders_a_dd_mm_yyyy_date_and_no_missing_column(): void
    {
        $html = $this->actingAs($this->user)
            ->get(route('profile.show'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Terakhir Diperbarui', $html);
        $this->assertStringNotContainsString('Terakhir Login', $html);
        $this->assertMatchesRegularExpression(
            '/\d{2}\/\d{2}\/\d{4}/',
            $html,
            'the profile must render dates as dd/mm/yyyy',
        );
        // Scan date-shaped text only: Faker names such as "Juliet Armstrong"
        // contain month abbreviations and made a whole-page scan flaky. The
        // optional day covers "M d, Y" (toFormattedDateString) as well as "F Y".
        $englishDate = '/\b(?:Jan|Feb|Mar|Apr|May|Jun|Jul|Aug|Sep|Sept|Oct|Nov|Dec)[a-z]*\.?\s+(?:\d{1,2},?\s+)?\d{4}\b/';

        $this->assertDoesNotMatchRegularExpression(
            $englishDate,
            $html,
            'English month names must not appear in the rendered dates',
        );

        // Guard the guard: a pattern that misses the shipped English formats
        // would make the assertion above pass for the wrong reason.
        foreach (['Jan 15, 2026', 'Dec 5, 2025', 'January 2026', 'Sept. 7, 2026', '15 Jan 2026'] as $leak) {
            $this->assertMatchesRegularExpression($englishDate, $leak, "{$leak} must be treated as an English date");
        }

        // A proper name that merely starts with a month prefix must stay legal.
        $this->assertDoesNotMatchRegularExpression($englishDate, 'Juliet Armstrong');
    }
}
