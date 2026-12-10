<?php

namespace App\Http\Controllers\Pharmacy\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rules\Password;
use Illuminate\View\View;

class FirstPasswordController extends Controller
{
    public function edit(Request $request): View|RedirectResponse
    {
        if (! $request->user('web')->must_change_password) {
            return redirect()->route('pharmacy.dashboard');
        }

        return view('pharmacy.auth.first-password');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'current_password' => ['required', 'current_password:web'],
            'password' => ['required', 'confirmed', 'different:current_password', Password::min(12)],
        ]);
        $request->user('web')->forceFill(['password' => $data['password'], 'must_change_password' => false])->save();
        $request->session()->regenerate();

        return redirect()->route('pharmacy.dashboard')->with('success', 'Password updated.');
    }
}
