<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\SystemSetting;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class SystemSettingsController extends Controller
{
    public function index(): View
    {
        return view('admin.settings.index', [
            'companyProfile' => SystemSetting::companyProfile(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $profile = array_replace([
            'company_name' => '',
            'contact_email' => '',
            'contact_phone' => '',
            'address' => '',
            'receipt_footer' => '',
        ], $request->validate([
            'company_name' => ['required', 'string', 'max:120'],
            'contact_email' => ['nullable', 'email', 'max:254'],
            'contact_phone' => ['nullable', 'string', 'max:40'],
            'address' => ['nullable', 'string', 'max:500'],
            'receipt_footer' => ['nullable', 'string', 'max:500'],
        ]));

        DB::transaction(function () use ($request, $profile): void {
            $setting = SystemSetting::query()->updateOrCreate(
                ['key' => 'profile'],
                [
                    'group' => 'company',
                    'value' => $profile,
                    'updated_by' => $request->user()->id,
                ],
            );

            ActivityLog::query()->create([
                'user_id' => $request->user()->id,
                'action' => 'admin.settings_updated',
                'subject_type' => SystemSetting::class,
                'subject_id' => $setting->id,
                'details' => ['setting' => 'company.profile'],
                'ip_address' => $request->ip(),
                'user_agent' => $request->userAgent(),
            ]);
        });

        Cache::store('file')->forget('system-settings.company-profile');

        return redirect()
            ->route('admin.settings.index')
            ->with('status', 'Company settings saved.');
    }
}
