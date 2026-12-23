<?php

namespace App\Console\Commands;

use App\Services\CompanySetup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class Install extends Command
{
    protected $signature = 'packo:company {name? : Company name} {admin? : Admin name} {email? : Admin email}';

    protected $description = 'Add a company and its first admin, and show a link for choosing the password';

    public function handle(): int
    {
        $data = ['name' => $this->argument('name') ?? $this->ask('Company name'), 'admin' => $this->argument('admin') ?? $this->ask('Admin name'), 'email' => strtolower($this->argument('email') ?? $this->ask('Admin email'))];
        $check = Validator::make($data, ['name' => 'required|max:120', 'admin' => 'required|max:120', 'email' => 'required|email|unique:users']);
        if ($check->fails()) {
            array_map($this->error(...), $check->errors()->all());

            return self::FAILURE;
        }
        $user = CompanySetup::create(['name' => $data['name']], ['name' => $data['admin'], 'email' => $data['email'], 'password' => Str::random(60)]);
        $this->info("Company {$data['name']} is ready. Open this link within 60 minutes to choose the admin password:");
        $this->line(route('password.reset', ['token' => Password::broker()->createToken($user), 'email' => $user->email]));

        return self::SUCCESS;
    }
}
