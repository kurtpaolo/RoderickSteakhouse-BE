<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;

class AuthController extends Controller
{
    // Register a new patron account and create their customer profile
    public function register(Request $request): JsonResponse
    {
        if ($conflict = $this->activeSessionConflictResponse($request)) {
            return $conflict;
        }

        if (is_string($request->input('email'))) $request->merge(['email'=>strtolower(trim($request->input('email')))]);
        if (is_string($request->input('phone'))) $request->merge(['phone'=>preg_replace('/\D+/', '', $request->input('phone'))]);
        $validated = $request->validate([
            'first_name' => ['required', 'string', 'max:60', 'regex:/^(?=.*\p{L})[\p{L}\s.\'-]+$/u'],
            'last_name'  => ['required', 'string', 'max:60', 'regex:/^(?=.*\p{L})[\p{L}\s.\'-]+$/u'],
            'email'      => ['required', 'string', 'lowercase', 'email', 'max:150', 'unique:users,email'],
            'phone'      => ['required', 'string', 'regex:/^\d{11}$/'],
            'password'   => ['required', 'string', 'confirmed', 'min:8', 'max:72', function($attribute,$value,$fail){ if (strlen($value)>72) $fail('Password must fit within 72 UTF-8 bytes.'); }],
        ], [
            'first_name.regex' => 'First name may only contain letters, spaces, periods, hyphens, and apostrophes.',
            'last_name.regex'  => 'Last name may only contain letters, spaces, periods, hyphens, and apostrophes.',
            'phone.regex'      => 'Phone number must be exactly 11 digits.',
        ]);

        // Create both user login and customer profile together so one cannot exist without the other
        $user = DB::transaction(function () use ($validated) {
            $user = User::create([
                'role_id'  => \App\Models\Role::where('name','customer')->firstOrFail()->id,
                'email'    => $validated['email'],
                'password' => $validated['password'],
            ]);

            Customer::create([
                'user_id'    => $user->id,
                'first_name' => $validated['first_name'],
                'last_name'  => $validated['last_name'],
                'phone'      => $validated['phone'],
            ]);

            return $user->load(['role', 'customer']);
        });

        $token = $user->createToken('spa-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'message' => 'Welcome to Roderick Steak House. Your patron account has been created.',
            'data'    => $this->formatAuthUser($user, $token),
        ], 201);
    }

    // Check email/password against Supabase users table and return a Sanctum API token
    public function login(Request $request): JsonResponse
    {
        if ($conflict = $this->activeSessionConflictResponse($request)) {
            return $conflict;
        }

        $validated = $request->validate([
            'email'    => ['required', 'string', 'email'],
            'password' => ['required', 'string'],
            'portal'   => ['nullable', 'string', 'in:admin'],
        ]);

        $normalizedEmail = strtolower(trim($validated['email']));

        abort_unless(\Illuminate\Support\Facades\Schema::hasColumn('users', 'is_active'), 503,
            'Database setup is incomplete. Import the current database/sql/schema.sql before signing in.');

        $user = User::with(['role', 'customer', 'staff'])
            ->where('email', $normalizedEmail)
            ->first();

        if (!$user || !$user->is_active || !Hash::check($validated['password'], $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid email or password.',
            ], 401);
        }

        // Reject customer credentials on the Operations Portal before issuing any token
        if (($validated['portal'] ?? null) === 'admin' && !in_array($user->roleName(), ['admin', 'staff'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Access denied. Staff or Administrator account required.',
            ], 403);
        }

        $token = $user->createToken('spa-token')->plainTextToken;

        return response()->json([
            'success' => true,
            'data'    => $this->formatAuthUser($user, $token),
        ]);
    }

    // Return the currently logged-in user's details and profile (reuses preloaded token relations when cached)
    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->loadMissing(['role', 'customer', 'staff']);

        return response()->json([
            'success' => true,
            'data'    => $this->formatAuthUser($user),
        ]);
    }

    // Delete the active Bearer token when the user signs out
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json([
            'success' => true,
            'message' => 'Signed out successfully.',
        ]);
    }

    // Block signing in or registering while another active session token is still attached to this browser
    private function activeSessionConflictResponse(Request $request): ?JsonResponse
    {
        if (!$this->findActiveBearerUser($request)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'code'    => 'ACTIVE_SESSION_CONFLICT',
            'message' => 'Another account is already signed in on this browser. Please sign out first before switching accounts.',
        ], 409);
    }

    // Check whether the incoming Bearer token belongs to a live, non-expired, active user
    private function findActiveBearerUser(Request $request): ?User
    {
        $plainTextToken = $request->bearerToken();
        if (!$plainTextToken) {
            return null;
        }

        $tokenModel = Sanctum::personalAccessTokenModel();
        $accessToken = $tokenModel::findToken($plainTextToken);
        if (!$accessToken) {
            return null;
        }

        if ($accessToken->expires_at && $accessToken->expires_at->isPast()) {
            return null;
        }

        $expiration = config('sanctum.expiration');
        if ($expiration && $accessToken->created_at && $accessToken->created_at->lte(now()->subMinutes((int) $expiration))) {
            return null;
        }

        $tokenable = $accessToken->tokenable;
        if (!($tokenable instanceof User) || !$tokenable->is_active) {
            return null;
        }

        return $tokenable;
    }

    // Shape user + profile cleanly for the Vue frontend
    private function formatAuthUser(User $user, ?string $token = null): array
    {
        $roleName = $user->roleName();
        $profile = $roleName === 'customer'
            ? $user->customer
            : ($user->staff ?: $user->customer);

        $payload = [
            'user' => [
                'id'      => $user->id,
                'role_id' => $user->role_id,
                'role'    => $roleName,
                'email'   => $user->email,
            ],
            'profile' => $profile ? [
                'id'         => $profile->id,
                'first_name' => $profile->first_name,
                'last_name'  => $profile->last_name,
                'phone'      => $profile->phone ?? null,
            ] : null,
        ];

        if ($token !== null) {
            $payload['token'] = $token;
        }

        return $payload;
    }
}
