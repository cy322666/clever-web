<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('amocrm_staffs', fn (Blueprint $table) => $table->boolean('distribution_available')->default(true));
        Schema::table('distribution_transactions', fn (Blueprint $table) => $table->timestamp('pipeline_queued_at')->nullable());

        // Older queues addressed by position need stable identities in saved amoCRM actions.
        DB::table('distribution_settings')->whereNotNull('settings')->select('id')->chunkById(100, function ($rows): void {
            foreach ($rows as $row) {
                DB::transaction(function () use ($row): void {
                    $model = DB::table('distribution_settings')->where('id', $row->id);
                    $setting = $model->lockForUpdate()->first(['settings', 'cursors', 'user_id']);
                    $queues = json_decode($setting->settings ?? '', true);
                    $cursors = json_decode($setting->cursors ?? '', true);
                    $cursors = is_array($cursors) ? $cursors : [];
                    if (!is_array($queues)) {
                        return;
                    }
                    $changed = false;
                    foreach ($queues as $index => &$queue) {
                        if (is_array($queue) && empty($queue['queue_uuid'])) {
                            $queue['queue_uuid'] = (string) Str::uuid();
                            $key = $queue['queue_uuid'];
                            if (isset($cursors['legacy:'.$index])) {
                                $cursors[$key] = $cursors['legacy:'.$index];
                            }
                            // Preserve indexed schedules for already queued jobs and older settings.
                            $schedules = DB::table('distribution_schedulers')->where('user_id', $setting->user_id)
                                ->whereNull('queue_uuid')->where('template', $index)->get();
                            foreach ($schedules as $schedule) {
                                $copy = (array) $schedule;
                                unset($copy['id']);
                                $copy['queue_uuid'] = $key;
                                DB::table('distribution_schedulers')->insert($copy);
                            }
                            $changed = true;
                        }
                    }
                    unset($queue);
                    if ($changed) {
                        $model->update([
                            'settings' => json_encode($queues, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                            'cursors' => $cursors ? json_encode($cursors, JSON_THROW_ON_ERROR) : $setting->cursors,
                        ]);
                    }
                });
            }
        });
    }

    public function down(): void
    {
        Schema::table('distribution_transactions', fn (Blueprint $table) => $table->dropColumn('pipeline_queued_at'));
        Schema::table('amocrm_staffs', fn (Blueprint $table) => $table->dropColumn('distribution_available'));
    }
};
