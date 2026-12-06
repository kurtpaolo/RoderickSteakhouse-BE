<?php
namespace App\Console\Commands;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
final class DisableAccount extends Command
{
    protected $signature='app:disable-account {email}';
    protected $description='Disable an account and revoke its sessions while retaining history';
    public function handle(): int
    {
        $email=strtolower(trim($this->argument('email')));
        return DB::transaction(function () use ($email) {
            $admins=User::whereHas('role',fn($q)=>$q->where('name','admin'))->orderBy('id')->lockForUpdate()->get();
            $user=User::where('email',$email)->lockForUpdate()->first();
            if (!$user) { $this->error('Account not found.'); return self::FAILURE; }
            if ($user->roleName()==='admin' && $user->is_active && $admins->where('is_active',true)->count()<=1) { $this->error('The last active administrator cannot be disabled.'); return self::FAILURE; }
            $user->is_active=false;$user->save();$user->tokens()->delete();
            $this->info('Account disabled; sessions revoked and history retained.'); return self::SUCCESS;
        });
    }
}
