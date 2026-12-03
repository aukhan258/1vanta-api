<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $roleId = DB::table('roles')->where('name', 'System Owner')->value('id');

        if ($roleId === null) {
            throw new \RuntimeException('Run RoleSeeder before UserSeeder.');
        }

        if (! User::query()->where('email', 'aukhan288@gmail.com')->exists()) {
            User::factory()->create([
                'firstname' => 'Asad',
                'lastname' => 'Khan',
                'email' => 'aukhan288@gmail.com',
                'role_id' => $roleId,
                'password' => Hash::make('Admin12#'),
            ]);
        }
    }
}