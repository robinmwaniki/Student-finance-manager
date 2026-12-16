<?php

namespace App\Http\Controllers;

use App\Services\AccountSecurityAuditService;
use App\Services\CurrencyRateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class AccountSettingsController extends Controller
{
    public function profile(Request $request): View
    {
        $user = $request->user();

        return view('profile.show', ['user' => $user, 'avatarUrl' => $user->avatar ? Storage::disk('public')->url($user->avatar) : null]);
    }

    public function index(Request $request, CurrencyRateService $currencies): View
    {
        $user = $request->user();
        $preferences = array_merge([
            'show_daily_quote' => true,
            'show_weather' => true,
            'show_forecast' => true,
            'show_recommendations' => true,
        ], $user->dashboard_preferences ?? []);

        return view('settings.index', [
            'user' => $user,
            'preferences' => $preferences,
            'supportedCurrencies' => $currencies->currencies(),
            'avatarUrl' => $user->avatar ? Storage::disk('public')->url($user->avatar) : null,
            'soundEffectsEnabled' => (bool) data_get($user->notification_preferences ?? [], 'sound.enabled', false),
            'notificationPreferences' => array_replace_recursive([
                'email' => [
                    'bill_reminders' => false,
                    'budget_alerts' => false,
                    'recurring_processing' => false,
                    'account_security' => false,
                ],
            ], $user->notification_preferences ?? []),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'fullname' => ['required', 'string', 'max:100'],
            'avatar' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048'],
            'remove_avatar' => ['sometimes', 'boolean'],
        ]);

        if ($request->boolean('remove_avatar') && $request->hasFile('avatar')) {
            return back()->withErrors(['avatar' => 'Upload a new avatar or remove the current one, not both.'])->withInput();
        }

        $user = $request->user();
        $oldAvatar = $user->avatar;
        $newAvatar = $request->hasFile('avatar')
            ? $request->file('avatar')->store('avatars', 'public')
            : ($request->boolean('remove_avatar') ? null : $oldAvatar);

        $user->fullname = $validated['fullname'];
        $user->avatar = $newAvatar;
        $user->save();

        if ($oldAvatar && $oldAvatar !== $newAvatar && str_starts_with($oldAvatar, 'avatars/') && str_contains($oldAvatar, '..') === false) {
            Storage::disk('public')->delete($oldAvatar);
        }

        return back()->with('success', 'Your profile has been updated.');
    }

    public function updateBaseCurrency(
        Request $request,
        CurrencyRateService $currencies,
        AccountSecurityAuditService $audit,
    ): RedirectResponse {
        $currency = strtoupper(trim((string) $request->input('base_currency', '')));
        $request->merge(['base_currency' => $currency]);

        $validated = $request->validate([
            'base_currency' => ['required', 'string', 'size:3', Rule::in($currencies->currencies())],
        ]);

        $user = $request->user();
        $previousCurrency = strtoupper((string) ($user->base_currency ?: 'KES'));
        $nextCurrency = $validated['base_currency'];

        if ($previousCurrency === $nextCurrency) {
            return back()->with('success', 'Your reporting currency is already '.$nextCurrency.'.');
        }

        DB::transaction(function () use ($user, $nextCurrency, $audit): void {
            $user->forceFill(['base_currency' => $nextCurrency])->save();
            $audit->record($user, 'base_currency_changed', ['base_currency']);
        });

        return back()->with('success', 'Reporting currency changed to '.$nextCurrency.'. Existing transactions, budgets and recurring schedules keep their saved currency snapshots.');
    }

    public function updateNotificationPreferences(Request $request): RedirectResponse
    {
        $request->validate([
            'email' => ['sometimes', 'array'],
            'email.bill_reminders' => ['sometimes', 'boolean'],
            'email.budget_alerts' => ['sometimes', 'boolean'],
            'email.recurring_processing' => ['sometimes', 'boolean'],
            'email.account_security' => ['sometimes', 'boolean'],
        ]);

        $preferences = $request->user()->notification_preferences ?? [];
        $preferences['email'] = [
            'bill_reminders' => $request->boolean('email.bill_reminders'),
            'budget_alerts' => $request->boolean('email.budget_alerts'),
            'recurring_processing' => $request->boolean('email.recurring_processing'),
            'account_security' => $request->boolean('email.account_security'),
        ];
        $request->user()->forceFill(['notification_preferences' => $preferences])->save();

        return back()->with('success', 'Your notification delivery preferences have been saved.');
    }

    public function updateSoundPreferences(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'sound' => ['required', 'array'],
            'sound.enabled' => ['required', 'boolean'],
        ]);

        $preferences = $request->user()->notification_preferences ?? [];
        $preferences['sound'] = ['enabled' => (bool) $validated['sound']['enabled']];
        $request->user()->forceFill(['notification_preferences' => $preferences])->save();

        return back()->with('success', 'Sound effect preferences have been saved.');
    }

    public function updatePassword(Request $request, AccountSecurityAuditService $audit): RedirectResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'password' => ['required', 'confirmed', Password::min(10)->letters()->mixedCase()->numbers()],
        ]);

        $user = $request->user();
        DB::transaction(function () use ($user, $validated, $audit): void {
            $user->forceFill([
                'password' => $validated['password'],
                'remember_token' => Str::random(60),
            ])->save();
            $audit->record($user, 'password_changed', ['password']);
        });

        // The auth.session middleware also invalidates other browser sessions
        // when they next make a request with the previous password hash.
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'Your password has been changed. Sign in again with your new password.');
    }

    public function updatePreferences(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'theme' => ['required', 'in:light,dark,blue,red'],
            'show_daily_quote' => ['sometimes', 'boolean'],
            'show_weather' => ['sometimes', 'boolean'],
            'show_forecast' => ['sometimes', 'boolean'],
            'show_recommendations' => ['sometimes', 'boolean'],
        ]);

        $preferences = array_merge($request->user()->dashboard_preferences ?? [], [
            'show_daily_quote' => $request->boolean('show_daily_quote'),
            'show_weather' => $request->boolean('show_weather'),
            'show_forecast' => $request->boolean('show_forecast'),
            'show_recommendations' => $request->boolean('show_recommendations'),
        ]);

        $request->user()->forceFill([
            'theme' => $validated['theme'],
            'dashboard_preferences' => $preferences,
        ])->save();

        return back()->with('success', 'Your appearance and dashboard preferences have been saved.');
    }

    public function deactivate(Request $request, AccountSecurityAuditService $audit): RedirectResponse
    {
        $request->validate(['current_password' => ['required', 'current_password:web'], 'confirmation' => ['required', 'in:DEACTIVATE']]);
        $user = $request->user();
        DB::transaction(function () use ($user, $audit): void {
            $user->forceFill(['is_active' => false, 'remember_token' => Str::random(60)])->save();
            $audit->record($user, 'account_deactivated', ['is_active']);
        });
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'Your account has been deactivated. Contact support if you want to reactivate it.');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'confirmation' => ['required', 'in:DELETE'],
        ]);

        $user = $request->user();
        $avatar = $user->avatar;

        DB::transaction(function () use ($user): void {
            // This legacy table uses SET NULL for user_id, so remove personal
            // achievement rows explicitly before the account is deleted.
            $user->achievements()->delete();
            $user->delete();
        });

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($avatar && str_starts_with($avatar, 'avatars/') && str_contains($avatar, '..') === false) {
            Storage::disk('public')->delete($avatar);
        }

        return redirect()->route('home')->with('success', 'Your account and all associated financial records have been permanently deleted.');
    }
}
