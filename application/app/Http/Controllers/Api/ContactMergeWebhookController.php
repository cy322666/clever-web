<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Integrations\ContactMerge\Setting;
use App\Services\ContactMerge\Discovery;
use App\Services\ContactMerge\Webhooks;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContactMergeWebhookController extends Controller
{
    public function __invoke(Request $request, Setting $setting, string $signature, Webhooks $webhooks, Discovery $discovery): JsonResponse
    {
        abort_unless(hash_equals($webhooks->signature($setting), $signature), 403);
        $account = $setting->account;
        $input = $request->validate([
            'account.id' => 'required|integer|min:1',
            'account.subdomain' => 'sometimes|string',
            'contacts' => 'required_without:leads|array',
            'contacts.add' => 'sometimes|array',
            'contacts.update' => 'sometimes|array',
            'contacts.add.*' => 'required|array',
            'contacts.update.*' => 'required|array',
            'contacts.add.*.id' => 'required|integer|min:1',
            'contacts.update.*.id' => 'required|integer|min:1',
            'leads' => 'required_without:contacts|array',
            'leads.update' => 'required_with:leads|array',
            'leads.update.*' => 'required|array',
            'leads.update.*.id' => 'required|integer|min:1',
        ]);
        abort_unless($account && (int) $account->user_id === (int) $setting->user_id
            && (int) $input['account']['id'] === (int) $account->amo_account_id
            && (! isset($input['account']['subdomain']) || strcasecmp($input['account']['subdomain'], $account->subdomain) === 0), 403);

        return response()->json(['accepted' => $discovery->receive(
            $setting, $request->input('contacts', []), $request->input('leads.update', [])
        )]);
    }
}
