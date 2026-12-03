<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserResource;
use App\Models\ImpersonationLog;
use App\Models\User;
use App\Services\ActivityLogService;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function forgotPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email'],
        ]);

        // Selalu kembalikan respons yang sama agar endpoint ini tidak dapat
        // dipakai untuk menebak email mana yang terdaftar di Tracko.
        Password::sendResetLink(['email' => $validated['email']]);

        return response()->json([
            'message' => 'Jika email terdaftar, tautan reset password telah dikirim.',
        ]);
    }

    public function resetPassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::reset(
            $validated,
            function (User $user, string $password): void {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();

                $user->tokens()->delete();

                ActivityLogService::log(
                    $user,
                    'user',
                    (string) $user->id,
                    'password_recovery',
                    'Mengubah password melalui tautan pemulihan akun.',
                    ['method' => 'recovery_link'],
                );

                event(new PasswordReset($user));
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return response()->json([
            'message' => 'Password berhasil direset. Silakan masuk dengan password baru.',
        ]);
    }

    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $request->email)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            throw ValidationException::withMessages([
                'email' => ['Email atau password salah.'],
            ]);
        }

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login berhasil.',
            'token' => $token,
            'user' => new UserResource($user),
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();

        $user->clearPresence();
        $user->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Logout berhasil.',
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json([
            'user' => new UserResource($request->user()),
        ]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        $request->validate([
            'name' => 'sometimes|string|max:255',
            'phone' => 'sometimes|string|max:20',
            'avatar' => 'sometimes|image|mimes:jpg,jpeg,png|max:2048',
        ]);

        $user = $request->user();
        $data = $request->only(['name', 'phone']);

        if ($request->hasFile('avatar')) {
            $path = $request->file('avatar')->store('avatars', 'public');
            $data['avatar'] = $path;
        }

        $user->update($data);

        return response()->json([
            'message' => 'Profil berhasil diupdate.',
            'user' => new UserResource($user),
        ]);
    }

    public function updatePassword(Request $request): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string',
            'password' => 'required|string|min:8|confirmed',
        ]);

        $user = $request->user();

        if (! Hash::check($request->current_password, $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => ['Password lama tidak sesuai.'],
            ]);
        }

        $user->update([
            'password' => Hash::make($request->password),
        ]);

        ActivityLogService::log(
            $user,
            'user',
            (string) $user->id,
            'password_changed',
            'Mengubah password akun sendiri.',
            ['method' => 'self_service'],
        );

        return response()->json([
            'message' => 'Password berhasil diupdate.',
        ]);
    }

    public function bypass(User $user, Request $request)
    {
        $adminUser = $request->user();

        abort_unless(
            $adminUser->managesDivision() || $adminUser->isSuperAdmin(),
            403,
            'Hanya Manager, SPV, dan Super Admin yang dapat melakukan bypass.'
        );

        if ($adminUser->id === $user->id) {
            return response()->json(['message' => 'Tidak bisa bypass ke akun sendiri.'], 400);
        }

        // Akun dengan hak istimewa hanya boleh di-bypass oleh Super Admin.
        // Manager/SPV tetap dilarang menargetkan akun istimewa lain,
        // termasuk Admin dan Koordinator.
        abort_if(
            ! $adminUser->isSuperAdmin()
                && $user->isPrivilegedAccount(),
            403,
            'Akun dengan hak istimewa tidak dapat menjadi target bypass.'
        );

        if (! $adminUser->isSuperAdmin()) {
            $adminDivisionIds = $adminUser->divisions()->pluck('divisions.id');
            $sharesDivision = $user->divisions()
                ->whereIn('divisions.id', $adminDivisionIds)
                ->exists();

            abort_unless($sharesDivision, 403, 'User berada di luar divisi Admin.');
        }

        $newToken = $user
            ->createToken('bypass-token-from-'.$adminUser->id, ['impersonated'])
            ->plainTextToken;

        ImpersonationLog::create([
            'admin_id' => $adminUser->id,
            'target_user_id' => $user->id,
            'ip_address' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 255),
        ]);

        // 4. Return token baru beserta flag impersonated
        return response()->json([
            'message' => 'Bypass berhasil',
            'token' => $newToken,
            'impersonated_by' => [
                'id' => $adminUser->id,
                'name' => $adminUser->name,
            ],
            'user' => new UserResource($user),
        ]);
    }

    public function updateAvatar(Request $request)
    {
        $request->validate([
            'avatar' => [
                'required',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:2048',
            ],
        ]);

        $user = $request->user();

        if ($user->avatar) {
            Storage::disk('public')->delete($user->avatar);
        }

        $path = $request
            ->file('avatar')
            ->store('avatars', 'public');

        $user->update([
            'avatar' => $path,
        ]);

        return response()->json([
            'message' => 'Avatar updated successfully.',
            'avatar' => asset('storage/'.$path),
            'user' => $user->fresh(),
        ]);
    }
}
