<?php

namespace Tests\Feature;

use App\Http\Requests\Sakip\StorePerformanceIndicatorRequest;
use App\Http\Requests\Sakip\UpdatePerformanceIndicatorRequest;
use App\Models\Instansi;
use App\Models\PerformanceIndicator;
use App\Models\Permission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\Rules\In;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The vocabulary of `collection_method` was enforced on create and free on
 * update: StorePerformanceIndicatorRequest restricted the field to six
 * canonical values, while UpdatePerformanceIndicatorRequest accepted any
 * string up to 100 characters. Both Blade forms offer exactly the six
 * canonical values, so the update request accepted values the form cannot
 * produce and rejected nothing the create request allows.
 *
 * These tests pin the shared vocabulary on the update path.
 */
class IndicatorCollectionMethodTest extends TestCase
{
    use RefreshDatabase;

    private Instansi $instansi;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'create performance indicators',
            'update performance indicators',
            'view performance indicators',
        ] as $name) {
            Permission::firstOrCreate(['name' => $name]);
        }

        $this->instansi = Instansi::factory()->create();
        $this->user = User::factory()->create([
            'email_verified_at' => now(),
            'instansi_id' => $this->instansi->id,
        ]);
        $this->user->givePermissionTo([
            'create performance indicators',
            'update performance indicators',
            'view performance indicators',
        ]);
    }

    private function makeIndicator(): PerformanceIndicator
    {
        return PerformanceIndicator::factory()->create([
            'instansi_id' => $this->instansi->id,
            'category' => 'output',
            'collection_method' => 'manual',
            'frequency' => 'monthly',
            'weight' => 50,
        ]);
    }

    private function updatePayload(PerformanceIndicator $indicator, array $overrides = []): array
    {
        return array_merge([
            'instansi_id' => $this->instansi->id,
            'code' => $indicator->code,
            'name' => $indicator->name,
            'measurement_unit' => $indicator->measurement_unit,
            'data_source' => $indicator->data_source,
            'collection_method' => 'manual',
            'frequency' => 'monthly',
            'category' => 'output',
            'weight' => 50,
        ], $overrides);
    }

    public static function canonicalMethods(): array
    {
        return [
            'manual' => ['manual'],
            'automated' => ['automated'],
            'survey' => ['survey'],
            'interview' => ['interview'],
            'observation' => ['observation'],
            'document_review' => ['document_review'],
        ];
    }

    #[Test]
    #[DataProvider('canonicalMethods')]
    public function every_canonical_collection_method_is_accepted_on_update(string $method)
    {
        $indicator = $this->makeIndicator();

        $this->actingAs($this->user)
            ->put(route('sakip.indicators.update', $indicator), $this->updatePayload($indicator, [
                'collection_method' => $method,
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame($method, $indicator->fresh()->collection_method);
    }

    #[Test]
    public function a_collection_method_outside_the_vocabulary_is_rejected()
    {
        $indicator = $this->makeIndicator();

        $this->actingAs($this->user)
            ->put(route('sakip.indicators.update', $indicator), $this->updatePayload($indicator, [
                'collection_method' => 'automatique',
            ]))
            ->assertSessionHasErrors('collection_method');

        $this->assertSame('manual', $indicator->fresh()->collection_method);
    }

    #[Test]
    public function the_create_and_update_requests_share_one_vocabulary()
    {
        $store = new StorePerformanceIndicatorRequest;
        $update = new UpdatePerformanceIndicatorRequest;

        $storeRule = $this->vocabularyRule($store->rules()['collection_method']);
        $updateRule = $this->vocabularyRule($update->rules()['collection_method']);

        $this->assertNotNull($storeRule, 'The create request no longer restricts collection_method.');
        $this->assertNotNull(
            $updateRule,
            'The update request no longer restricts collection_method to a fixed vocabulary.',
        );

        $this->assertEquals($storeRule, $updateRule);
    }

    /** The Rule::in() entry of a rule list, or null when the list has none. */
    private function vocabularyRule(array $rules): ?In
    {
        foreach ($rules as $rule) {
            if ($rule instanceof In) {
                return $rule;
            }
        }

        return null;
    }
}
