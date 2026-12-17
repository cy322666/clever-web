<?php

namespace Tests\Unit;

use App\Services\ContactMerge\Rules\ContactMergeRules;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ContactMergeRulesTest extends TestCase
{
    private function card(int $id, string $phone, string $email, string $custom = ''): array
    {
        return [
            'id' => $id,
            'account_id' => 100,
            'name' => 'Имя '.$id,
            'created_at' => $id * 100,
            'responsible_user_id' => $id + 10,
            '_embedded' => ['leads' => [], 'tags' => []],
            'custom_fields_values' => [
                ['field_id' => 1, 'field_code' => 'PHONE', 'values' => [['value' => $phone, 'enum_id' => 50]]],
                ['field_id' => 2, 'field_code' => 'EMAIL', 'values' => [['value' => $email, 'enum_id' => 60]]],
                ['field_id' => 3, 'values' => [['value' => $custom]]],
            ],
        ];
    }

    public function test_candidate_hits_must_pass_the_entire_group_and_never_match_other_accounts_or_deleted_contacts(): void
    {
        $rules = new ContactMergeRules(['groups' => [['phone', 'cf:3'], ['email']]]);
        $a = $this->card(1, '+7 (999) 123-45-67', '', 'Красный');
        $b = $this->card(2, '8 999 123 45 67', '', 'Синий');
        $this->assertCount(1, array_intersect($rules->indexKeys($a), $rules->indexKeys($b)));
        $this->assertSame([], $rules->matchReasons($a, $b));
        $b['custom_fields_values'][2]['values'][0]['value'] = ' КРАСНЫЙ ';
        $this->assertSame(['phone', 'cf:3'], $rules->matchReasons($a, $b));
        $this->assertSame([], $rules->matchReasons($a, array_replace($b, ['account_id' => 101])));
        $this->assertSame([], $rules->indexKeys(array_replace($a, ['is_deleted' => true])));
        $this->assertSame([], $rules->matchReasons($a, $a));
    }

    public function test_full_phone_country_codes_and_invalid_phone_inputs_do_not_collapse(): void
    {
        $rules = new ContactMergeRules;
        $a = $this->card(1, '+1 202 555 0199', '');
        $b = $this->card(2, '+7 202 555 0199', '');
        $this->assertSame([], $rules->matchReasons($a, $b));
        $this->assertSame(['phone'], $rules->matchReasons($a, $this->card(2, '001 (202) 5550199', '')));
        $this->assertSame(['phone'], $rules->matchReasons($b, $this->card(3, '2025550199', '')));
        $this->assertSame([], $rules->indexKeys($this->card(2, '2025550199 доб. 23', '@')));
    }

    public function test_excluded_card_cannot_generate_a_candidate_via_another_matching_key(): void
    {
        $a = $this->card(1, '89991234567', 'a@example.com', 'Архив');
        $b = $this->card(2, '9991234567', 'A@example.com');
        $a['_embedded']['tags'] = [['id' => 9, 'name' => 'Партнёры']];
        foreach ([
            ['exclude_tags' => ['ПАРТНЁРЫ']],
            ['exclude_tags' => [9]],
            ['exclude_fields' => ['cf:3' => ['архив']]],
            ['exclude_phones' => ['+7 (999) 123-45-67']],
            ['exclude_fields' => ['cf:1' => ['+7 (999) 123-45-67']]],
        ] as $settings) {
            $rules = new ContactMergeRules($settings);
            $this->assertSame([], $rules->indexKeys($a));
            $this->assertSame([], $rules->matchReasons($b, $a));
        }
    }

    public function test_plan_preserves_unique_values_and_enum_metadata_and_applies_field_priorities(): void
    {
        $older = $this->card(1, '8 (999) 123-45-67', 'SHARED@example.com', '123');
        $newer = $this->card(2, '+7 999 123 45 67', 'shared@example.com', '456');
        $older['_embedded']['tags'] = [['id' => 8, 'name' => 'общий'], ['id' => 5, 'name' => 'старый']];
        $newer['_embedded']['tags'] = [['id' => 8, 'name' => 'общий']];
        $newer['_embedded']['leads'] = [['id' => 7]];
        $older['custom_fields_values'][0]['values'][] = ['value' => '8 911 456-78-90', 'enum_id' => 51];
        $older['custom_fields_values'][1]['values'][] = ['value' => 'old@example.com', 'enum_id' => 61];
        $rules = new ContactMergeRules([
            'primary' => 'with_leads', 'responsible' => 'oldest', 'field_priority' => ['cf:3' => 'secondary', 'name' => 'oldest'],
        ]);
        $plan = $rules->plan($older, $newer);
        $this->assertSame($plan, $rules->plan($newer, $older));
        $this->assertSame(2, $plan['primary_id']);
        $this->assertSame(1, $plan['secondary_id']);
        $this->assertSame(['phone', 'email'], $plan['reasons']);
        $this->assertSame(11, $plan['contact']['responsible_user_id']);
        $this->assertSame('Имя 1', $plan['contact']['name']);
        $this->assertSame([8, 5], array_column($plan['contact']['_embedded']['tags'], 'id'));
        [$phone, $email, $custom] = $plan['contact']['custom_fields_values'];
        $this->assertSame([['value' => '+7 999 123 45 67', 'enum_id' => 50], ['value' => '8 911 456-78-90', 'enum_id' => 51]], $phone['values']);
        $this->assertSame(['shared@example.com', 'old@example.com'], array_column($email['values'], 'value'));
        $this->assertSame('123', $custom['values'][0]['value']);
    }

    public function test_completeness_counts_fields_once_and_accepts_zero_as_filled(): void
    {
        $a = $this->card(1, '89991234567', '', '');
        $a['custom_fields_values'][0]['values'][] = ['value' => '89112223344'];
        $b = $this->card(2, '89991234567', '', '0');
        $rules = new ContactMergeRules(['primary' => 'most_filled']);
        $this->assertSame(2, $rules->plan($a, $b)['primary_id']);
    }

    public function test_structured_addresses_require_all_components_to_match(): void
    {
        $rules = new ContactMergeRules(['groups' => [['cf:3']]]);
        $a = $this->card(1, '', '');
        $address = [
            'field_id' => 3,
            'field_type' => 'smart_address',
            'values' => [
                ['enum_code' => 'city', 'value' => 'Москва'],
                ['enum_code' => 'address_line_1', 'value' => 'Первая улица, 10'],
            ],
        ];
        $a['custom_fields_values'] = [$address];
        $b = array_replace($a, ['id' => 2]);
        $b['custom_fields_values'][0]['values'] = array_reverse($address['values']);
        $this->assertSame(['cf:3'], $rules->matchReasons($a, $b));
        $b['custom_fields_values'][0]['values'][0]['value'] = 'Третья улица, 5';
        $this->assertSame([], $rules->matchReasons($a, $b));
    }

    public function test_plan_refuses_to_merge_two_cards_without_any_match(): void
    {
        $this->expectException(DomainException::class);
        (new ContactMergeRules)->plan($this->card(1, '', ''), $this->card(2, '', ''));
    }

    public function test_empty_and_group_is_rejected_instead_of_matching_everything(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ContactMergeRules(['groups' => [[]]]);
    }
}
