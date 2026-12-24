<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(
            Admin::orderBy('role')->orderBy('nom')->get()->map(fn (Admin $a) => $this->format($a))
        );
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nom'       => 'required|string|max:255',
            'telephone' => 'nullable|string',
            'email'     => 'required|email|unique:admins,email',
            'password'  => 'required|string|min:6',
        ]);

        $admin = Admin::create($data);
        $admin->forceFill(['role' => 'secondaire', 'must_change_password' => true])->save();

        return response()->json($this->format($admin), 201);
    }

    public function desactiver(Admin $admin): JsonResponse
    {
        if ($admin->estPrincipal()) {
            return response()->json(['message' => "Le compte principal ne peut pas être désactivé."], 422);
        }

        $admin->forceFill(['is_active' => false])->save();
        $admin->tokens()->delete();

        return response()->json($this->format($admin));
    }

    public function reactiver(Admin $admin): JsonResponse
    {
        $admin->forceFill(['is_active' => true])->save();

        return response()->json($this->format($admin));
    }

    private function format(Admin $admin): array
    {
        return [
            'id'                   => $admin->id,
            'nom'                  => $admin->nom,
            'email'                => $admin->email,
            'telephone'            => $admin->telephone,
            'role'                 => $admin->role,
            'is_active'            => $admin->is_active,
            'must_change_password' => $admin->must_change_password,
        ];
    }
}
