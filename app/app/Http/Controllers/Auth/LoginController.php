<?php

namespace App\Http\Controllers\Auth;

use App\Services\Auth\DemoAccounts;
use Illuminate\Contracts\View\View;

final class LoginController
{
    public function __invoke(): View
    {
        return view('auth.login', [
            'demoAccounts' => DemoAccounts::enabled() ? DemoAccounts::ACCOUNTS : [],
        ]);
    }
}
