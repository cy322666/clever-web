<?php

namespace App\Console\Commands\Distribution;

use App\Models\amoCRM\Staff;
use App\Models\Core\Account;
use App\Models\Integrations\Distribution\DistributionOutcome;
use App\Models\Integrations\Distribution\Transaction;
use App\Models\Integrations\Distribution\Setting;
use App\Models\User;
use App\Services\amoCRM\Client;
use Illuminate\Console\Command;

class ResponsibleSend extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'app:distribution-responsible-send {transaction} {account} {setting} {user}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Command description';

    /**
     * Execute the console command.
     * @throws \Exception
     */
    public function handle()
    {
        $transaction = Transaction::findOrFail($this->argument('transaction'));
        if ($transaction->status) {
            return;
        }
        $user = User::findOrFail($this->argument('user'));
        $account = Account::where('user_id', $user->id)->findOrFail($this->argument('account'));
        $setting = Setting::where('user_id', $user->id)->findOrFail($this->argument('setting'));
        if ((int) $transaction->distribution_setting_id !== (int) $setting->id
            || (int) $transaction->user_id !== (int) $user->id) {
            return;
        }

        if (!$setting->active) {
            $transaction->markUnassigned(DistributionOutcome::Disabled);
            return;
        }

        $strategy = $transaction->matchStrategy()->setModels($user, $transaction, $setting)->sliceSchedule();
        if ($strategy->activeStaff === []) {
            $transaction->markUnassigned($strategy->noStaffReason());
            return;
        }
        $amoApi = app()->makeWith(Client::class, ['account' => $account])
            ->initLogs(config('app.debug', false));
        $staffId = (int) $transaction->staff_amocrm_id;
        if (!in_array($staffId, $strategy->activeStaff, true)) {
            $staffId = $strategy->checkActiveGetStaff($amoApi, $transaction) ?: $strategy->getStaffId();
            $transaction->staff_amocrm_id = $staffId;
            $transaction->save();
        }

        $lead = $strategy->changeResponsible($amoApi, $staffId);
        if (!$lead) {
            $transaction->markUnassigned(DistributionOutcome::MissingLead);
            return;
        }

        $staff = Staff::query()
            ->where('user_id', $user->id)
            ->where('staff_id', $staffId)
            ->first();

        $transaction->contact_id = $lead->contact->id ?? null;
        $transaction->status = true;
        $transaction->outcome = null;
        $transaction->staff_id = $staff->id ?? null;
        $transaction->staff_name = $staff->name ?? null;
        $transaction->staff_amocrm_id = $staffId;
        $strategy->saveAssignment();
    }
}
