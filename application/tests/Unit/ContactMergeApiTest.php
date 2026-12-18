<?php

namespace Tests\Unit;

use App\Models\Core\Account;
use App\Services\amoCRM\Client;
use App\Services\ContactMerge\Api\AmoContactMergeService;
use App\Services\ContactMerge\Api\UnsupportedMergeField;
use App\Services\ContactMerge\CardSnapshot;
use App\Services\ContactMerge\Rules\ContactMergeRules;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ContactMergeApiTest extends TestCase
{
    private AmoContactMergeService $api;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $client = $this->createMock(Client::class);
        $this->app->bind(Client::class, fn () => $client);
        $account = (new Account)->forceFill(['subdomain' => 'demo', 'zone' => 'ru', 'amo_account_id' => 3456, 'access_token' => 'test-token']);
        $this->api = $this->app->makeWith(AmoContactMergeService::class, ['account' => $account]);
    }

    public function test_adapter_uses_pair_specific_values_and_submits_one_encoded_form(): void
    {
        $wireEmail = '{"DESCRIPTION":"WORK","VALUE":"ivan@example.test"}';
        $raw = fn ($value) => ['values' => [['value' => $value]]];
        $compare = [
            'NAME' => [101 => $raw('Иван &amp; Ко'), 202 => $raw('Иван')],
            'MAIN_USER_ID' => [101 => $raw('123456')],
            'DATE_CREATE' => [101 => $raw('2026-01-10 12:00:00'), 202 => $raw('2026-02-15 14:00:00')],
            'cfv_1266321' => [101 => $raw(htmlspecialchars($wireEmail))],
            'cfv_1266317' => [202 => $raw('Директор')],
        ];
        Http::fake([
            '*/info/' => Http::response(['status' => 'success', 'response' => ['elements' => [202, 101], 'compare_values' => $compare]]),
            '*/save' => Http::response(['response' => ['multiactions' => ['set' => [
                'errors' => [], 'data' => [['job_id' => 'job', 'request_id' => 'request']],
            ]]]], 202),
        ]);
        $plan = ['primary_id' => 101, 'secondary_id' => 202, 'contact' => [
            'id' => 101, 'name' => 'Иван & Ко', 'responsible_user_id' => 123456, 'custom_fields_values' => [
                ['field_id' => 1266321, 'field_code' => 'EMAIL', 'values' => [['value' => 'ivan@example.test', 'enum_code' => 'WORK']]],
                ['field_id' => 1266317, 'field_type' => 'text', 'values' => [['value' => 'Директор']]],
            ],
        ]];
        $fields = $this->api->resultElement($this->api->compare(101, 202), $plan);
        $this->assertSame(['job_id' => 'job', 'request_id' => 'request'], $this->api->save(101, 202, $fields));
        Http::assertSent(function (Request $r) use ($wireEmail) {
            if (! str_ends_with($r->url(), '/contacts/save')) {
                return false;
            }
            parse_str($r->body(), $body);
            $this->assertSame(['101', '202'], $body['id']);
            $this->assertSame(['ID' => '101', 'NAME' => 'Иван & Ко', 'MAIN_USER_ID' => '123456', 'DATE_CREATE' => '2026-01-10 12:00:00',
                'cfv' => [1266321 => [$wireEmail], 1266317 => 'Директор']], $body['result_element']);
            $this->assertStringContainsString('id%5B%5D=101&id%5B%5D=202', $r->body());

            return $r->hasHeader('Authorization', 'Bearer test-token')
                && $r->hasHeader('X-Requested-With', 'XMLHttpRequest')
                && $r->hasHeader('Content-Type', 'application/x-www-form-urlencoded; charset=UTF-8');
        });
        Http::assertSentCount(2);
    }

    public function test_lead_links_include_non_primary_contacts_and_reject_other_accounts(): void
    {
        Http::fakeSequence()
            ->push(['id' => 10, 'account_id' => 3456, '_embedded' => ['contacts' => [
                ['id' => 6, 'is_main' => true], ['id' => 7, 'is_main' => false], ['id' => 6],
            ]]])
            ->push([], 404)
            ->push(['id' => 12, 'account_id' => 3456, '_embedded' => ['contacts' => []]])
            ->push(['id' => 13, 'account_id' => 4444, '_embedded' => ['contacts' => [['id' => 7]]]]);
        $this->assertSame([6, 7], $this->api->leadContactIds(10));
        Http::assertSent(fn (Request $request) => $request->method() === 'GET'
            && $request->url() === 'https://demo.amocrm.ru/api/v4/leads/10?with=contacts');
        $this->assertSame([], $this->api->leadContactIds(11));
        $this->assertSame([], $this->api->leadContactIds(12));
        $this->expectException(RuntimeException::class);
        $this->api->leadContactIds(13);
    }

    public function test_change_windows_follow_pages_and_refuse_unfiltered_results(): void
    {
        Http::fakeSequence()
            ->push(['_embedded' => ['contacts' => [['id' => 1, 'account_id' => 3456, 'updated_at' => 100]]],
                '_links' => ['next' => ['href' => 'https://demo.amocrm.ru/api/v4/contacts?page=2']]])
            ->push(['_embedded' => ['contacts' => [['id' => 2, 'account_id' => 3456, 'updated_at' => 129]]]])
            ->push(['_embedded' => ['leads' => [['id' => 3, 'account_id' => 3456, 'updated_at' => 90]]]]);
        $this->assertSame([['id' => 1, 'updated_at' => 100], ['id' => 2, 'updated_at' => 129]],
            iterator_to_array($this->api->changes('contacts', 100, 130)));
        Http::assertSent(function (Request $request) {
            parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);

            return ($query['page'] ?? null) === '2' && $query['filter']['updated_at'] === ['from' => '100', 'to' => '130'];
        });
        $this->expectException(RuntimeException::class);
        iterator_to_array($this->api->changes('leads', 100, 130));
    }

    public function test_lead_maps_are_checked_per_card_and_only_distinct_ids_are_submitted(): void
    {
        $a = ['id' => 101, 'name' => 'Test', '_embedded' => ['leads' => [['id' => 7], ['id' => 8]]]];
        $b = ['id' => 202, 'name' => 'Test', '_embedded' => ['leads' => [['id' => 8], ['id' => 9]]]];
        $plan = (new ContactMergeRules(['groups' => [['name']]]))->plan($b, $a);
        $lead = ['name' => 'Private', 'price' => '100', 'status' => [], 'pipeline' => []];
        $compare = [
            'NAME' => [101 => ['values' => [['value' => 'Test']]]],
            'LEADS' => [
                202 => ['values' => [['value' => [9 => $lead, 8 => $lead]]]],
                101 => ['values' => [['value' => [7 => $lead, 8 => $lead], 'selected' => true]]],
            ],
        ];
        Http::fake([
            '*/info/' => Http::response(['status' => 'success', 'response' => ['elements' => [101, 202], 'compare_values' => $compare]]),
            '*/save' => Http::response(['response' => ['multiactions' => ['set' => ['errors' => [], 'data' => [['job_id' => 'test']]]]]], 202),
        ]);
        $result = $this->api->resultElement($this->api->compare(101, 202), $plan);
        $this->assertSame(CardSnapshot::expected($plan['contact'], $b)['leads'], $result['LEADS']);
        $this->api->save(101, 202, $result);
        Http::assertSent(function (Request $request) {
            if (! str_ends_with($request->url(), '/contacts/save')) {
                return false;
            }
            parse_str($request->body(), $body);
            $this->assertSame(['ID' => '101', 'NAME' => 'Test', 'LEADS' => ['7', '8', '9']], $body['result_element']);

            return true;
        });
        Http::assertSentCount(2);
    }

    public function test_leads_on_secondary_only_are_kept(): void
    {
        $plan = (new ContactMergeRules(['groups' => [['name']]]))->plan(
            ['id' => 101, 'name' => 'Test'],
            ['id' => 202, 'name' => 'Test', '_embedded' => ['leads' => [['id' => 7]]]],
        );
        $result = $this->api->resultElement([
            'NAME' => [101 => ['values' => [['value' => 'Test']]]],
            'LEADS' => [202 => ['values' => [['value' => [7 => ['name' => 'Private']]]]]],
        ], $plan);
        $this->assertSame([7], $result['LEADS']);
    }

    #[DataProvider('invalidLeadMaps')]
    public function test_missing_changed_or_malformed_leads_block_preparation(array $comparison): void
    {
        $plan = (new ContactMergeRules(['groups' => [['name']]]))->plan(
            ['id' => 101, 'name' => 'Test', '_embedded' => ['leads' => [['id' => 7]]]],
            ['id' => 202, 'name' => 'Test', '_embedded' => ['leads' => [['id' => 8]]]],
        );
        $this->expectException(UnsupportedMergeField::class);
        $this->api->resultElement($comparison + ['NAME' => [101 => ['values' => [['value' => 'Test']]]]], $plan);
    }

    public static function invalidLeadMaps(): array
    {
        $source = fn ($value) => ['values' => [['value' => $value]]];
        $a = $source([7 => []]);
        $b = $source([8 => []]);

        return [
            'field missing' => [[]],
            'one contact missing' => [['LEADS' => [101 => $a]]],
            'swapped contacts' => [['LEADS' => [101 => $b, 202 => $a]]],
            'unexpected link' => [['LEADS' => [101 => $a, 202 => $source([8 => [], 9 => []])]]],
            'scalar' => [['LEADS' => [101 => $source(7), 202 => $b]]],
            'invalid details' => [['LEADS' => [101 => $source([7 => false]), 202 => $b]]],
        ];
    }

    public function test_unknown_format_blocks_save_instead_of_discarding_nonempty_field(): void
    {
        $this->expectException(\DomainException::class);
        $this->api->resultElement(['COMPANY' => [101 => ['values' => [['value' => ['unknown' => 42]]]]]],
            ['primary_id' => 101, 'secondary_id' => 202, 'contact' => ['id' => 101]]);
    }

    #[DataProvider('unsuccessfulReceipts')]
    public function test_uncertain_post_never_retried_or_reported_as_success(int $status, array $body): void
    {
        Http::fake(['*/unmerge' => Http::response($body, $status)]);
        try {
            $this->api->unmerge(str_repeat('F', 40));
            $this->fail('Malformed response accepted.');
        } catch (RuntimeException $error) {
            $this->assertStringNotContainsString(str_repeat('F', 40), $error->getMessage());
        }
        Http::assertSentCount(1);
    }

    public static function unsuccessfulReceipts(): array
    {
        return [[503, []], [200, []], [202, ['response' => ['multiactions' => ['set' => ['errors' => [], 'data' => []]]]]]];
    }

    public function test_connection_loss_during_save_is_not_replayed(): void
    {
        $sends = 0;
        Http::fake(function () use (&$sends) {
            $sends++;
            throw new ConnectionException('synthetic timeout');
        });
        try {
            $this->api->save(101, 202, ['ID' => 101, 'NAME' => 'Иван']);
            $this->fail('Expected connection loss.');
        } catch (ConnectionException) {
            $this->assertSame(1, $sends);
        }
    }

    public function test_timeline_correlates_public_event_both_ids_date_and_exact_membership(): void
    {
        $event = fn ($id) => ['id' => $id, 'type' => 'entity_merged', 'entity_type' => 'contact', 'entity_id' => 101, 'created_at' => 900];
        $timeline = fn ($id, $other, $date, $hidden) => ['id' => $id, 'type' => 92, 'element_type' => 1, 'element_id' => 101, 'date_create' => $date,
            'data' => ['params' => [
                'main' => ['base_fields' => ['id' => 101]], 'doubles' => ['base_fields' => ['id' => $other]],
                'hidden_entities' => [1 => $hidden], 'unmerge_hash' => sha1($id),
            ]]];
        Http::fake([
            '*/api/v4/events?*' => Http::response(['_embedded' => ['events' => array_map($event, ['valid', 'extra', 'old', 'wrong_double'])]]),
            '*/events_timeline?*' => Http::response(['_embedded' => ['items' => [
                $timeline('unrelated', 202, 900, [202]), $timeline('old', 202, 899, [202]),
                $timeline('extra', 202, 900, [202, 203]), $timeline('wrong_double', 203, 900, [202]), $timeline('valid', 202, 900, [202]),
            ]]]),
            '*/unmerge' => Http::response(['response' => ['multiactions' => ['set' => ['errors' => [], 'data' => [['job_id' => 1010]]]]]], 202),
        ]);
        $result = $this->api->mergeEvent(101, 202, 900);
        $this->assertSame(['event_id' => 'valid', 'unmerge_hash' => sha1('valid')], $result);
        $this->assertSame(['job_id' => '1010', 'request_id' => null], $this->api->unmerge($result['unmerge_hash']));
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/unmerge') && $r->data() === ['hash' => sha1('valid')]);
        $this->assertNull($this->api->mergeEvent(101, 202, 900, 'extra'));
    }

    #[DataProvider('contactReads')]
    public function test_missing_account_identity_is_rejected(bool $list): void
    {
        $contact = ['id' => 202];
        Http::fake(['*/contacts*' => Http::response($list ? ['_embedded' => ['contacts' => [$contact]]] : $contact)]);
        $this->expectException(\RuntimeException::class);
        if ($list) {
            $this->api->contacts(1);
        } else {
            $this->api->contact(202);
        }
    }

    public static function contactReads(): array
    {
        return [[true], [false]];
    }

    public function test_public_api_pages_ignore_foreign_next_url_and_204_is_absent(): void
    {
        Http::fake(['https://demo.amocrm.ru/api/v4/contacts*' => Http::sequence()
            ->push(['_embedded' => ['contacts' => [['id' => 101, 'account_id' => 3456]]], '_links' => ['next' => ['href' => 'https://elsewhere.example']]])
            ->push([], 204)->push([], 204)->push(['id' => 202, 'account_id' => 789])]);
        $page = $this->api->contacts(1, 10);
        $this->assertSame(2, $page['next_page']);
        $this->assertSame(['contacts' => [], 'next_page' => null], $this->api->contacts(2, 10));
        $this->assertNull($this->api->contact(101));
        $this->expectExceptionMessage('другому аккаунту');
        $this->api->contact(202);
    }

    public function test_fixture_reads_related_ids_from_all_pages_and_checks_contact_owner(): void
    {
        Http::fake([
            '*/contacts/202?*' => Http::response(['id' => 202, 'account_id' => 3456, '_embedded' => ['leads' => [['id' => 6]]]]),
            '*/tasks?*' => Http::sequence()->push(['_embedded' => ['tasks' => [['entity_type' => 'contacts', 'entity_id' => 202, 'id' => 7]]],
                '_links' => ['next' => ['href' => 'next']]])->push(['_embedded' => ['tasks' => [['entity_type' => 'contacts', 'entity_id' => 202, 'id' => 8]]]]),
            '*/contacts/202/notes*' => Http::response(['_embedded' => ['notes' => [['entity_id' => 202, 'id' => 9]]]]),
            '*/contacts/chats?*' => Http::response(['_embedded' => ['chats' => [['contact_id' => 202, 'id' => 11, 'chat_id' => 'chat-uuid']]]]),
        ]);
        $this->assertSame(['leads' => [6], 'tasks' => [7, 8], 'notes' => [9], 'chats' => ['chat-uuid']], $this->api->relatedIds(202));
    }

    public function test_relation_subset_sends_only_the_selected_feeds(): void
    {
        Http::fake([
            '*/contacts/202?*' => Http::response(['id' => 202, 'account_id' => 3456]),
            '*/contacts/202/notes*' => Http::response(['_embedded' => ['notes' => [['entity_id' => 202, 'id' => 9]]]]),
        ]);
        $this->assertSame(['notes' => [9]], $this->api->relatedIds(202, ['notes']));
        Http::assertSentCount(2);
    }

    public function test_fields_returns_labels_from_all_pages(): void
    {
        Http::fake(['*/contacts/custom_fields?*' => Http::sequence()
            ->push(['_embedded' => ['custom_fields' => [['id' => 13, 'name' => 'Телефоны']]],
                '_links' => ['next' => ['href' => 'next']]])
            ->push(['_embedded' => ['custom_fields' => [['id' => 14, 'name' => 'Город', 'type' => 'select',
                'code' => 'CITY', 'enums' => [['id' => 8, 'value' => 'Псков', 'sort' => 1]]]]]])]);
        $this->assertSame([
            ['id' => 13, 'name' => 'Телефоны', 'type' => null, 'code' => null, 'enums' => []],
            ['id' => 14, 'name' => 'Город', 'type' => 'select', 'code' => 'CITY', 'enums' => [['id' => 8, 'value' => 'Псков']]],
        ], $this->api->fields());
    }

    public function test_tag_picker_uses_only_contact_tags_and_includes_later_pages(): void
    {
        Http::fake(['*/contacts/tags?*' => Http::sequence()
            ->push(['_embedded' => ['tags' => [['id' => 5, 'name' => 'Клиент']]], '_links' => ['next' => ['href' => 'next']]])
            ->push(['_embedded' => ['tags' => [['id' => 9, 'name' => 'Партнёр']]]])]);
        $this->assertSame([['id' => 5, 'name' => 'Клиент'], ['id' => 9, 'name' => 'Партнёр']], $this->api->tags());
        Http::assertSentCount(2);
    }
}
