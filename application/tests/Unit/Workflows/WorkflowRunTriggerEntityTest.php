<?php

namespace Tests\Unit\Workflows;

use App\Filament\WorkflowBuilder\Resources\WorkflowRunResource;
use App\Models\Core\Account;
use App\Models\User;
use App\Models\Workflows\WorkflowRun;
use App\Models\Workflows\WorkflowRunEntity;
use App\Services\Workflows\Testing\WorkflowEventSamples;
use App\Services\Workflows\WorkflowAmoCrmActionExecutor;
use App\Services\Workflows\WorkflowAmoCrmLoopGuard;
use App\Services\Workflows\WorkflowRunEntityIndexService;
use App\Services\Workflows\WorkflowRunEntityLinkService;
use App\Workflows\Context\WorkflowContext;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Leek\FilamentWorkflows\Models\WorkflowRunStep;
use Tests\Support\WorkflowListDatabase;
use Tests\TestCase;

class WorkflowRunTriggerEntityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        WorkflowListDatabase::prepare();
        Http::preventStrayRequests();
        Schema::create('workflow_run_entities', function (Blueprint $table) {
            $table->id();
            $table->integer('workflow_run_id');
            $table->integer('workflow_run_step_id')->nullable();
            $table->integer('workflow_id');
            $table->integer('user_id');
            $table->string('source');
            $table->string('entity_type');
            $table->integer('entity_id');
            $table->string('url')->nullable();
            $table->timestamps();
        });
    }

    public function test_note_id_is_never_indexed_as_a_card_for_live_or_normalized_events(): void
    {
        $samples = WorkflowEventSamples::samples();
        foreach (['lead', 'contact', 'company', 'customer'] as $entity) {
            $context = $samples['amocrm-note-'.$entity]['output']['trigger_context'];
            // Older runs stored the original note in both aliases.
            foreach ([$context['item'], $context[$entity]] as $alias) {
                $run = $this->makeRun([$entity => $alias] + $context);
                $index = new WorkflowRunEntityIndexService;
                $index->indexRun($run);
                $index->indexStep($this->step($run, ['target_entity' => $entity]));
                $this->assertSame([900001, 900001], $run->entityLinks()->where('entity_type', $entity)->pluck('entity_id')->all());
                $this->assertSame(900001, (new WorkflowRunEntityLinkService)->forStep($run, $this->step($run))[0]['id']);
            }
        }
    }

    public function test_history_prefers_note_parent_over_an_old_incorrect_index_and_never_guesses_it(): void
    {
        $run = $this->makeRun(['entity' => 'lead', 'action' => 'note', 'item' => ['id' => 99, 'element_id' => 42]]);
        $run->setRelation('entityLinks', collect([$this->indexed('lead', 99), $this->indexed('lead', 42)]));
        $this->assertSame('Сделка #42', WorkflowRunResource::triggerEntity($run)['label']);

        $missing = $this->makeRun(['entity' => 'lead', 'action' => 'note', 'item' => ['id' => 99]]);
        $missing->setRelation('entityLinks', collect([$this->indexed('lead', 99)]));
        (new WorkflowRunEntityIndexService)->indexRun($missing);
        $this->assertFalse($missing->entityLinks()->exists());
        $this->assertNull(WorkflowRunResource::triggerEntity($missing));
        $this->assertSame([], (new WorkflowRunEntityLinkService)->forStep($missing, $this->step($missing)));
    }

    public function test_incoming_outgoing_and_talk_events_link_to_the_card_behind_the_event(): void
    {
        $samples = WorkflowEventSamples::samples();
        foreach (['add-message', 'add-outgoing-message', 'add-talk', 'update-talk'] as $event) {
            $run = $this->makeRun($samples['amocrm-'.$event]['output']['trigger_context']);
            (new WorkflowRunEntityIndexService)->indexRun($run);
            $this->assertSame(['lead' => 900020], $run->entityLinks()->pluck('entity_id', 'entity_type')->all());
            $this->assertSame('Сделка #900020', WorkflowRunResource::triggerEntity($run)['label']);
            $this->assertSame(900020, (new WorkflowRunEntityLinkService)->forStep($run, $this->step($run))[0]['id']);
        }
    }

    public function test_task_stays_searchable_but_its_card_opens_even_when_only_the_index_remains(): void
    {
        $run = $this->makeRun(WorkflowEventSamples::samples()['amocrm-update-task']['output']['trigger_context']);
        (new WorkflowRunEntityIndexService)->indexRun($run);
        $this->assertSame(['lead' => 900020, 'task' => 900001], $run->entityLinks()->orderBy('entity_type')->pluck('entity_id', 'entity_type')->all());
        $this->assertSame('Сделка #900020', WorkflowRunResource::triggerEntity($run)['label']);
        $this->assertSame(900020, (new WorkflowRunEntityLinkService)->forStep($run, $this->step($run))[0]['id']);

        $run->context_data = [];
        $run->setRelation('entityLinks', $run->entityLinks()->orderByDesc('entity_type')->get());
        $this->assertSame('Сделка #900020', WorkflowRunResource::triggerEntity($run)['label']);
    }

    public function test_numeric_and_plural_card_types_work_and_unknown_types_never_become_deals(): void
    {
        foreach ([1 => 'contacts', 'companies' => 'companies', 12 => 'customers'] as $type => $path) {
            $run = $this->makeRun(['entity' => 'message', 'item' => ['id' => 88, 'element_type' => $type, 'element_id' => '77']]);
            $this->assertSame("https://audit.amocrm.ru/$path/detail/77", WorkflowRunResource::triggerEntity($run)['url']);
        }
        $unknown = $this->makeRun(['entity' => 'task', 'item' => ['id' => 88, 'element_type' => 777, 'element_id' => 77]]);
        $this->assertNull(WorkflowRunResource::triggerEntity($unknown));
        $this->assertSame([], (new WorkflowRunEntityLinkService)->forStep($unknown, $this->step($unknown)));
    }

    public function test_step_target_takes_precedence_and_full_zone_is_not_duplicated(): void
    {
        $run = $this->makeRun(['entity' => 'lead', 'item' => ['id' => 42], 'account' => ['subdomain' => 'audit', 'zone' => 'amocrm.ru']]);
        $service = new WorkflowRunEntityLinkService;
        $step = $this->step($run, ['target_entity' => 'company', 'target_entity_id' => 33]);
        $this->assertSame('https://audit.amocrm.ru/companies/detail/33', $service->forStep($run, $step)[0]['url']);
        $this->assertSame([], $service->forStep($run, $this->step($run, ['target_entity' => 'company'])));
    }

    public function test_context_updates_the_parent_card_instead_of_the_note_or_message(): void
    {
        Http::fake(['https://audit.test/*' => Http::response(['id' => 42])]);
        $note = ['id' => 999, 'element_id' => 42];
        foreach ([
            ['entity' => 'lead', 'action' => 'note', 'item' => $note, 'lead' => $note],
            ['entity' => 'message', 'item' => ['id' => 'msg', 'entity_type' => 'leads', 'entity_id' => '42']],
            ['entity' => 'task', 'item' => ['id' => 88, 'element_type' => '1', 'element_id' => '42']],
        ] as $trigger) {
            $result = $this->updateFields($trigger);
            $this->assertTrue($result['success']);
            $this->assertSame(42, $result['output']['entity_id']);
        }
        $this->assertSame([
            'https://audit.test/api/v4/leads/42',
            'https://audit.test/api/v4/leads/42',
            'https://audit.test/api/v4/contacts/42',
        ], Http::recorded()->map(fn ($pair) => $pair[0]->url())->all());
    }

    public function test_note_without_valid_parent_cannot_update_the_note_id_as_a_lead(): void
    {
        Http::fake();
        foreach ([null, 0, '2.5', 'invalid'] as $id) {
            $note = ['id' => 999, 'element_id' => $id];
            $result = $this->updateFields(['entity' => 'lead', 'action' => 'note', 'item' => $note, 'lead' => $note]);
            $this->assertFalse($result['success']);
        }
        Http::assertNothingSent();
    }

    private function updateFields(array $trigger): array
    {
        $executor = new WorkflowAmoCrmActionExecutor($this->createMock(WorkflowAmoCrmLoopGuard::class));
        $account = (new Account)->forceFill(['id' => 1, 'endpoint' => 'https://audit.test', 'access_token' => 'test-only']);
        $client = (new \ReflectionClass(\App\Services\amoCRM\Client::class))->newInstanceWithoutConstructor();

        return (new \ReflectionMethod($executor, 'updateFields'))->invoke($executor, $client, $account, [
            'entity_source' => 'context', 'target_entity' => 'lead', 'standard_fields' => ['name' => 'Проверка'],
        ], new WorkflowContext($trigger));
    }

    private function makeRun(array $trigger): WorkflowRun
    {
        static $id = 0;
        $trigger += ['account' => ['subdomain' => 'audit']];
        $run = (new WorkflowRun)->forceFill(['id' => ++$id, 'user_id' => 1, 'workflow_id' => 1, 'context_data' => ['trigger_data' => $trigger]]);
        $owner = (new User)->setRelation('accounts', collect([(new Account)->forceFill(['subdomain' => 'audit', 'widget' => 'workflows'])]));

        return $run->setRelation('owner', $owner);
    }

    private function step(WorkflowRun $run, array $input = []): WorkflowRunStep
    {
        return (new WorkflowRunStep)->forceFill(['id' => 1, 'input_data' => $input])->setRelation('workflowRun', $run);
    }

    private function indexed(string $entity, int $id): WorkflowRunEntity
    {
        return (new WorkflowRunEntity)->forceFill(['source' => 'trigger', 'entity_type' => $entity, 'entity_id' => $id]);
    }
}
