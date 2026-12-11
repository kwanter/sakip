<?php

namespace Tests\Feature;

use App\Constants\SystemRoles;
use App\Models\EvidenceDocument;
use App\Models\Instansi;
use App\Models\PerformanceData;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Target;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\EvidenceIntegrityTestCase;

/**
 * Ticket-008 (spec 4.6): the existing edit form must carry the PUT contract.
 * These tests read the HTML the application actually renders; the browser
 * transport (FormData, pressed-button intent, response states) is pinned
 * separately by the reproducible browser case.
 *
 * @seam S1 (PUT route), S5 (GET edit/show render)
 */
class EvidenceIntegrityPresentationTest extends EvidenceIntegrityTestCase
{
    private const FORM = '//form[@id="dataCollectionForm"]';

    public function test_edit_form_binds_the_update_contract_for_an_owning_collector(): void
    {
        [$collector, $record] = $this->draftWithDocuments();
        $documents = $record->evidenceDocuments()->orderBy('file_name')->get();

        $response = $this->actingAs($collector)->get(route('sakip.data-collection.edit', $record));

        $response->assertOk();
        $x = $this->xpath($response->getContent());

        $form = $this->element($x, self::FORM);
        $this->assertNotNull($form, 'the edit page must render the data collection form');
        $this->assertSame('POST', strtoupper($form?->getAttribute('method') ?? ''));
        $this->assertSame('multipart/form-data', $form?->getAttribute('enctype'));
        $this->assertSame(route('sakip.data-collection.update', $record), $form?->getAttribute('action'));
        $this->assertSame('PUT', $this->inputValue($x, self::FORM.'//input[@name="_method"]'));
        $this->assertSame('1', $this->inputValue($x, self::FORM.'//input[@name="existing_files_present"]'));

        foreach ($documents as $document) {
            // A collector cannot remove old attachments through the UI: each one
            // travels as a hidden retained UUID with its name shown escaped.
            $this->assertSame(
                $document->id,
                $this->inputValue($x, self::FORM.'//input[@type="hidden"][@name="existing_files[]"][@value="'.$document->id.'"]'),
            );
            $response->assertSee($document->file_name, false);
        }
        $this->assertSame(2, $x->query(self::FORM.'//input[@name="existing_files[]"]')->length);
        $this->assertSame(
            0,
            $x->query(self::FORM.'//input[@type="checkbox"][@name="existing_files[]"]')->length,
            'collectors must not be offered removal controls',
        );

        $fileInputs = $x->query(self::FORM.'//input[@type="file"][@multiple][@name="evidence_files" or @name="evidence_files[]"]');
        $this->assertSame(1, $fileInputs->length, 'one multiple file input named per the contract');

        foreach (['actual_value', 'data_source', 'collection_method', 'collected_at', 'notes'] as $field) {
            $this->assertGreaterThan(0, $x->query(self::FORM.'//*[@name="'.$field.'"]')->length, "missing the {$field} input");
        }

        // The contract never writes these; the form must not keep sending them.
        foreach (['status', 'delete_evidence', 'delete_evidence[]', 'indicator_id', 'instansi_id', 'period', 'year', 'target_value'] as $field) {
            $this->assertSame(0, $x->query(self::FORM.'//*[@name="'.$field.'"]')->length, "the form still sends {$field}");
        }
    }

    public function test_edit_form_offers_explicit_intent_and_enter_defaults_to_save_draft(): void
    {
        [$collector, $record] = $this->draftWithDocuments();

        $html = $this->actingAs($collector)->get(route('sakip.data-collection.edit', $record))->assertOk()->getContent();
        $x = $this->xpath($html);

        $buttons = $x->query(self::FORM.'//button[@type="submit"]');
        $this->assertGreaterThanOrEqual(2, $buttons->length);

        // An implicit (Enter key) submission activates the first submit button
        // in tree order, so that button must carry the draft intent.
        $default = $this->element($x, self::FORM.'//button[@type="submit"]');
        $this->assertNotNull($default);
        $this->assertSame('intent', $default?->getAttribute('name'));
        $this->assertSame('save_draft', $default?->getAttribute('value'));

        $intents = [];
        foreach ($buttons as $button) {
            if ($button instanceof \DOMElement) {
                $intents[] = $button->getAttribute('name').'='.$button->getAttribute('value');
            }
        }
        $this->assertContains('intent=submit', $intents);
        $this->assertNotContains('status=submitted', $intents);

        // FormData built from the form does not reliably include the pressed
        // button, so the handler must set intent from the submitter itself.
        $this->assertMatchesRegularExpression('/name=[\'"]intent[\'"]|\.set\([\'"]intent[\'"]|\.append\([\'"]intent[\'"]/', $html);
        $this->assertDoesNotMatchRegularExpression('/querySelectorAll\([\'"]button\[type="submit"\]\[name="status"\]/', $html);

        // The handler joins the existing page script stack behind the CSP nonce.
        $this->assertMatchesRegularExpression('/<script[^>]+nonce="[^"]+"/', $html);
    }

    public function test_removal_controls_require_deletion_authority_on_a_draft_parent(): void
    {
        [$superAdmin, $record] = $this->draftWithDocuments('super-admin');
        $documents = $record->evidenceDocuments()->orderBy('file_name')->get();

        $x = $this->xpath($this->actingAs($superAdmin)->get(route('sakip.data-collection.edit', $record))->assertOk()->getContent());

        foreach ($documents as $document) {
            $this->assertSame(
                $document->id,
                $this->inputValue($x, self::FORM.'//input[@type="checkbox"][@name="existing_files[]"][@value="'.$document->id.'"]'),
            );
        }
        $this->assertSame(0, $x->query(self::FORM.'//input[@type="hidden"][@name="existing_files[]"]')->length);

        // Unchecking every retained box must still encode an explicit empty set.
        $this->assertSame('1', $this->inputValue($x, self::FORM.'//input[@name="existing_files_present"]'));
    }

    /**
     * @return array<string, array{float|null, mixed, string}>
     */
    public static function officialTargetProvider(): array
    {
        return [
            'annual target 100' => [100.0, 80, '80.0%'],
            'no official target' => [null, null, '-'],
            'zero official target' => [0.0, null, '-'],
        ];
    }

    #[DataProvider('officialTargetProvider')]
    public function test_save_result_and_get_pages_agree_on_the_official_annual_target(?float $targetValue, mixed $expected, string $rendered): void
    {
        [$collector, $record, , $indicator] = $this->draftWithDocuments();
        if ($targetValue !== null) {
            Target::factory()->create([
                'performance_indicator_id' => $indicator->id, 'year' => (int) now()->format('Y'),
                'target_value' => $targetValue, 'minimum_value' => 0, 'created_by' => $collector->id, 'updated_by' => $collector->id,
            ]);
        }

        $this->actingAs($collector)
            ->putJson(route('sakip.data-collection.update', $record), ['actual_value' => 80, 'intent' => 'save_draft'])
            ->assertOk()
            ->assertJsonPath('data.performance_percentage', $expected);

        $pages = [
            'show' => $this->get(route('sakip.data-collection.show', $record))->assertOk(),
            'edit' => $this->get(route('sakip.data-collection.edit', $record))->assertOk(),
        ];
        foreach ($pages as $page => $response) {
            $this->assertSame(
                $rendered,
                $this->achievementSlot($response),
                "the {$page} page must render the saved achievement",
            );
        }
    }

    public function test_saved_server_errors_are_rendered_on_the_next_edit(): void
    {
        [$collector, $record] = $this->draftWithDocuments(withoutValidationDate: true);

        $this->actingAs($collector)
            ->putJson(route('sakip.data-collection.update', $record), ['actual_value' => 150, 'intent' => 'submit'])
            ->assertOk()
            ->assertHeader('X-Performance-Data-Status', 'draft');
        $errors = $record->fresh()->metadata['data_collection']['validation_result']['errors'];
        $this->assertContains('Nilai pengukuran melebihi batas maksimum 100.', $errors);

        $response = $this->get(route('sakip.data-collection.edit', $record))->assertOk();

        foreach ($errors as $error) {
            $response->assertSee($error, false);
        }
    }

    /**
     * A draft record with two existing attachments, owned by a collector or
     * held by a Super Admin who is not the owner.
     *
     * @return array{User, PerformanceData, Instansi, PerformanceIndicator}
     */
    private function draftWithDocuments(string $actor = 'collector', bool $withoutValidationDate = false): array
    {
        Permission::findOrCreate('view-performance-data', 'web');
        Permission::findOrCreate('edit-own-data-submissions', 'web');

        $institution = Instansi::factory()->create();
        $owner = User::factory()->create(['instansi_id' => $institution->id]);
        $owner->givePermissionTo(['view-performance-data', 'edit-own-data-submissions']);

        // A percentage indicator makes the real validator cap the value at 100.
        $indicator = PerformanceIndicator::factory()->create(['instansi_id' => $institution->id, 'measurement_type' => 'percentage']);
        $record = PerformanceData::factory()->create([
            'performance_indicator_id' => $indicator->id,
            'period' => now()->format('Y-m'),
            'actual_value' => 50,
            'status' => 'draft',
            'created_by' => $owner->id,
            'submitted_by' => $owner->id,
            ...($withoutValidationDate ? ['validated_at' => null] : []),
        ]);

        foreach (['bukti-a.pdf', 'bukti-b.pdf'] as $name) {
            EvidenceDocument::forceCreate([
                'performance_data_id' => $record->id,
                'file_name' => $name,
                'file_path' => 'evidence-documents/'.$record->id.'/'.$name,
                'file_type' => 'application/pdf',
                'file_size' => 16,
                'uploaded_by' => $owner->id,
            ]);
        }

        if ($actor === 'super-admin') {
            $superAdmin = User::factory()->create(['instansi_id' => null]);
            $superAdmin->assignRole(Role::firstOrCreate(['name' => SystemRoles::SUPER_ADMIN], ['guard_name' => 'web']));

            return [$superAdmin, $record, $institution, $indicator];
        }

        return [$owner, $record, $institution, $indicator];
    }

    private function xpath(string $html): \DOMXPath
    {
        $document = new \DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    private function element(\DOMXPath $x, string $xpath): ?\DOMElement
    {
        $node = $x->query($xpath)->item(0);

        return $node instanceof \DOMElement ? $node : null;
    }

    private function inputValue(\DOMXPath $x, string $xpath): ?string
    {
        return $this->element($x, $xpath)?->getAttribute('value');
    }

    /**
     * The text inside the achievement stat that follows the "Pencapaian"
     * label, the same slot on both GET pages.
     */
    private function achievementSlot(TestResponse $response): ?string
    {
        $x = $this->xpath($response->getContent());
        $label = $x->query('//div[contains(@class, "stat-label")][normalize-space(.)="Pencapaian"]')->item(0);

        if ($label === null) {
            return null;
        }

        $slot = $x->query('following-sibling::*[contains(@class, "stat-value")][1]', $label)->item(0);

        return $slot === null ? null : trim(preg_replace('/\s+/', ' ', $slot->textContent));
    }
}
