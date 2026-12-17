<?php

namespace Tests\Unit;

use App\Services\ContactMerge\Api\AmoContactMergeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ContactMergeVerifyRelationsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        DB::purge('sqlite');
        Storage::fake('local');
        Schema::create('accounts', function (Blueprint $t) {
            $t->id();
            $t->integer('user_id');
            $t->integer('amo_account_id');
            $t->string('subdomain');
            $t->boolean('active');
        });
        Schema::create('contact_merge_settings', function (Blueprint $t) {
            $t->id();
            $t->integer('user_id');
            $t->integer('account_id');
        });
        DB::table('accounts')->insert(['id' => 3, 'user_id' => 9, 'amo_account_id' => 333, 'subdomain' => 'demo', 'active' => true]);
        DB::table('contact_merge_settings')->insert(['id' => 1, 'user_id' => 9, 'account_id' => 3]);
    }

    public function test_verification_command_detects_lost_links_and_wrong_owners_after_rollback(): void
    {
        $a = ['leads' => [30], 'tasks' => [40], 'notes' => [50], 'chats' => ['chat-a']];
        $b = ['leads' => [31], 'tasks' => [41], 'notes' => [51], 'chats' => ['chat-b']];
        $union = $a;
        foreach ($union as $type => &$ids) {
            $ids = array_merge($ids, $b[$type]);
        }
        unset($ids);
        $relations = [101 => $a, 202 => $b];
        $api = $this->createMock(AmoContactMergeService::class);
        $api->method('relatedIds')->willReturnCallback(function ($id) use (&$relations) {
            return $relations[$id];
        });
        $this->app->bind(AmoContactMergeService::class, fn () => $api);
        $args = ['account' => 3, 'primary' => 101, 'duplicate' => 202];
        $this->artisan('contact-merge:verify-relations', ['stage' => 'before'] + $args)->assertExitCode(0);
        $relations = [101 => $union, 202 => null];
        $this->artisan('contact-merge:verify-relations', ['stage' => 'merged'] + $args)->assertExitCode(0);
        $relations[101]['chats'] = ['chat-a'];
        $this->artisan('contact-merge:verify-relations', ['stage' => 'merged'] + $args)->assertExitCode(1);
        $relations = [101 => $a, 202 => $b];
        $this->artisan('contact-merge:verify-relations', ['stage' => 'restored'] + $args)->assertExitCode(0);
        $relations[101]['notes'][] = 51;
        $this->artisan('contact-merge:verify-relations', ['stage' => 'restored'] + $args)->assertExitCode(1);
    }

    public function test_subset_survives_all_stages_without_a_chat_channel_and_requires_same_baseline(): void
    {
        $a = ['leads' => [30], 'tasks' => [40], 'notes' => [50]];
        $b = ['leads' => [31], 'tasks' => [41], 'notes' => [51]];
        $relations = [101 => $a, 202 => $b];
        $api = $this->createMock(AmoContactMergeService::class);
        $api->expects($this->exactly(6))->method('relatedIds')->willReturnCallback(function ($id, $types) use (&$relations) {
            $this->assertSame(['leads', 'tasks', 'notes'], $types);

            return $relations[$id];
        });
        $this->app->bind(AmoContactMergeService::class, fn () => $api);
        $cmd = 'contact-merge:verify-relations';
        $args = ['account' => 3, 'primary' => 101, 'duplicate' => 202];
        $subset = ['--types' => 'notes,tasks,leads'];
        $this->artisan($cmd, ['stage' => 'before'] + $args + $subset)
            ->expectsOutput('Типы для проверки: leads, tasks, notes')->assertExitCode(0);
        $this->artisan($cmd, ['stage' => 'merged'] + $args)->assertExitCode(1);
        $this->artisan($cmd, ['stage' => 'merged', '--types' => 'unknown'] + $args)->assertExitCode(2);
        $relations = [101 => ['leads' => [30, 31], 'tasks' => [40, 41], 'notes' => [50, 51]], 202 => null];
        $this->artisan($cmd, ['stage' => 'merged', '--types' => 'leads,tasks,notes'] + $args)->assertExitCode(0);
        $relations = [101 => $a, 202 => $b];
        $this->artisan($cmd, ['stage' => 'restored'] + $args + $subset)->assertExitCode(0);
    }
}
