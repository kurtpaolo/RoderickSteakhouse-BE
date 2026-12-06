<?php
namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class CreateAdmin extends Command
{
    protected $signature = 'app:create-admin {email}';
    protected $description = 'Create an administrator without installing a shared default password';
    public function handle(): int
    {
        $email=strtolower(trim($this->argument('email')));
        if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>150) { $this->error('Enter a valid email.'); return self::FAILURE; }
        if (User::where('email',$email)->exists()) { $this->error('This account already exists; no permissions or password changed.'); return self::FAILURE; }
        $password=$this->secret('Password (12–72 UTF-8 bytes)');
        if (!is_string($password) || strlen($password)<12 || strlen($password)>72) { $this->error('Password must contain 12–72 bytes.'); return self::FAILURE; }
        DB::transaction(function () use ($email,$password) {
            $role=Role::where('name','admin')->firstOrFail();
            $user=User::create(['role_id'=>$role->id,'email'=>$email,'password'=>$password]);
            $user->ensureStaffProfile();
        });
        $this->info('Administrator created.'); return self::SUCCESS;
    }
}
