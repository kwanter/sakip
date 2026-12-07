<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class AccountSettingsController extends Controller
{
    /**
     * Show the account settings page for the authenticated user.
     */
    public function show(Request $request)
    {
        $user = $request->user();

        return view('sakip.settings.account', [
            'user' => $user,
        ]);
    }

    /**
     * Update the user's password.
     */
    public function updatePassword(Request $request)
    {
        $user = $request->user();

        // SECURITY: Explicit authorization check to prevent account takeover
        $this->authorize('updatePassword', $user);

        // Validate the request (the application-wide policy, AppServiceProvider)
        $validator = Validator::make($request->all(), [
            'current_password' => ['required', 'string'],
            'password' => ['required', 'confirmed', Password::defaults()],
        ], [
            'current_password.required' => 'Kata sandi saat ini wajib diisi.',
            'password.required' => 'Kata sandi baru wajib diisi.',
            'password.min' => 'Kata sandi baru minimal 12 karakter.',
            'password.letters' => 'Kata sandi baru harus mengandung huruf.',
            'password.mixed' => 'Kata sandi baru harus mengandung huruf besar dan huruf kecil.',
            'password.numbers' => 'Kata sandi baru harus mengandung angka.',
            'password.symbols' => 'Kata sandi baru harus mengandung simbol.',
            'password.confirmed' => 'Konfirmasi kata sandi tidak cocok.',
        ]);

        if ($validator->fails()) {
            return back()
                ->withErrors($validator)
                ->withInput();
        }

        // Verify current password
        if (! Hash::check($request->current_password, $user->password)) {
            return back()
                ->withErrors(['current_password' => 'Kata sandi saat ini tidak sesuai.'])
                ->withInput();
        }

        // Update password
        $user->password = Hash::make($request->password);
        $user->save();

        return back()
            ->with('success', 'Kata sandi berhasil diperbarui.');
    }
}
