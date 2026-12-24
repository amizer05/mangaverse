<?php

/*
|--------------------------------------------------------------------------
| Initial administrator account
|--------------------------------------------------------------------------
|
| Used only by Database\Seeders\AdminUserSeeder. There is deliberately no
| default password: seeding stops with an error when ADMIN_PASSWORD is not
| set. Set these values in .env (never in a tracked file).
|
*/

return [
    'name' => env('ADMIN_NAME', 'Admin User'),
    'username' => env('ADMIN_USERNAME', 'admin'),
    'email' => env('ADMIN_EMAIL'),
    'password' => env('ADMIN_PASSWORD'),
    'password_min_length' => 12,
];
