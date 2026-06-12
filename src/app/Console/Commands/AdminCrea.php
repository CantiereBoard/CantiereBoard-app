<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AdminCrea extends Command
{
    protected $signature = 'admin:crea
                            {--email= : Email dell\'amministratore}
                            {--name=  : Nome visualizzato}
                            {--password= : Password (min. 12 caratteri)}';

    protected $description = 'Crea un utente amministratore';

    public function handle(): int
    {
        $email    = $this->option('email')    ?: $this->ask('Email amministratore');
        $name     = $this->option('name')     ?: $this->ask('Nome visualizzato', 'Amministratore');
        $password = $this->option('password') ?: $this->secret('Password (min. 12 caratteri)');

        $validation = Validator::make(
            ['email' => $email, 'password' => $password],
            [
                'email'    => ['required', 'email', 'unique:users,email'],
                'password' => ['required', 'min:12'],
            ]
        );

        if ($validation->fails()) {
            foreach ($validation->errors()->all() as $error) {
                $this->error($error);
            }
            return self::FAILURE;
        }

        $user = User::create([
            'name'     => $name,
            'email'    => $email,
            'password' => Hash::make($password),
            'is_admin' => true,
        ]);

        $this->info("Amministratore creato: {$user->email} (id {$user->id})");
        return self::SUCCESS;
    }
}
