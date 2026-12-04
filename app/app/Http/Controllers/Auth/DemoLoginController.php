<?php

namespace App\Http\Controllers\Auth;

use App\Services\Auth\DemoAccounts;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

final class DemoLoginController
{
    public function __invoke(Request $request): RedirectResponse
    {
        abort_unless(DemoAccounts::enabled(), 404);

        $validated = $request->validate([
            'account' => ['required', 'string', Rule::in(array_keys(DemoAccounts::ACCOUNTS))],
        ]);

        Auth::login(DemoAccounts::user($validated['account']));
        $request->session()->regenerate(true);

        return redirect()->intended(route('home'));
    }
}
