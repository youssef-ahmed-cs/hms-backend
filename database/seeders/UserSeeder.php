<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class UserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $users = [
//            [
//                'name' => 'Manar Abdheleem (Hotel Receptionist)',
//                'email' => 'manar.abdheleem.receptionist@hms.com',
//                'password' => Hash::make('A44611697Yy&'),
//                'role' => 'receptionist',
//                'email_verified_at' => now(),
//            ],
//            [
//                'name' => 'Manar Abdheleem (Hotel Manager)',
//                'email' => 'manar.abdheleem.manager@hms.com',
//                'password' => Hash::make('A44611697Yy&'),
//                'role' => 'manager',
//                'email_verified_at' => now(),
//            ],
//            [
//                'name' => 'Manar Abdheleem (Front Desk Lead)',
//                'email' => 'manar.abdheleem.frontdesk@hms.com',
//                'password' => Hash::make('A44611697Yy&'),
//                'role' => 'front_desk',
//                'email_verified_at' => now(),
//            ],
//            [
//                'name' => 'Emily Davis (Support Specialist)',
//                'email' => 'helpdesk@hms.com',
//                'password' => Hash::make('password'),
//                'role' => 'help_desk',
//                'email_verified_at' => now(),
//            ],
            [
                'name' => 'Manar Abdheleem (Admin)',
                'email' => 'manar.abdheleem.admin@hms.com',
                'password' => Hash::make('A44611697Yy&'),
                'role' => 'admin',
                'email_verified_at' => now(),
            ]
//            [
//                'name' => 'Manar Abdheleem (Loyal Member)',
//                'email' => 'manar.abdheleem.customer@hms.com',
//                'password' => Hash::make('A44611697Yy&'),
//                'role' => 'customer',
//                'email_verified_at' => now(),
//            ],
        ];

        foreach ($users as $userData) {
            $roleName = $userData['role'];
            $user = User::updateOrCreate(
                ['email' => $userData['email']],
                $userData
            );

            // Assign Spatie Role if defined
            if (Role::where('name', $roleName)->exists()) {
                $user->syncRoles([$roleName]);
            }
        }
    }
}
