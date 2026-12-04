<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;

class LoginController extends Controller
{
    public function showLogin()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required'],
        ]);

        if (Auth::attempt($credentials, $request->boolean('remember'))) {
            $request->session()->regenerate();

            $user = Auth::user();

            $request->session()->put('auth_user', [
                'id' => Crypt::encryptString((string) $user->id),
                'name' => $user->name,
                'email' => $user->email,
            ]);

            return redirect()->intended(route('dashboard'));
        }

        return back()
            ->withErrors(['email' => 'Invalid email or password.'])
            ->onlyInput('email');
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    public function dashboard()
    {
        $encryptedId = session('auth_user.id');
        $meId = null;

        if (is_string($encryptedId) && $encryptedId !== '') {
            try {
                $meId = (int) Crypt::decryptString($encryptedId);
            } catch (DecryptException) {
                $meId = Auth::id();
            }
        } else {
            $meId = Auth::id();
        }

        return view('welcome', ['meId' => $meId]);
    }

    protected function meId(): ?int
    {
        $enc = session('auth_user.id');

        if (! is_string($enc) || $enc === '') {
            return null;
        }

        try {
            return (int) Crypt::decryptString($enc);
        } catch (DecryptException) {
            return null;
        }
    }
}
