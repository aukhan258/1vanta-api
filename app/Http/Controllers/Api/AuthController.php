<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    private const SYSTEM_OWNER_ROLE_ID = 1;

    private const ADMIN_ROLE_ID = 2;

    private const MEMBER_ROLE_ID = 3;

    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::query()
            ->with('role:id,name')
            ->where('email', $credentials['email'])
            ->first();

        if ($user === null || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json(['message' => 'Invalid credentials.'], 401);
        }

        return response()->json([
            'token' => $user->createToken('auth-token')->plainTextToken,
            'token_type' => 'Bearer',
            'user' => [
                ...$user->only(['id', 'firstName', 'lastName', 'email','created_at', 'updated_at']),
                'role' => $user->role?->only(['id', 'name']),
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out successfully.']);
    }

    public function users(Request $request): JsonResponse
    {
        $roleId = match ((int) $request->user()->role_id) {
            self::SYSTEM_OWNER_ROLE_ID => self::ADMIN_ROLE_ID,
            self::ADMIN_ROLE_ID => self::MEMBER_ROLE_ID,
            default => null,
        };

        if ($roleId === null) {
            return response()->json(['message' => 'You are not allowed to view users.'], 403);
        }

        $users = User::query()
            ->where('role_id', $roleId)
            ->get(['id', 'firstname', 'lastname', 'email', 'created_at', 'updated_at']);

        return response()->json(['users' => $users]);
    }
}