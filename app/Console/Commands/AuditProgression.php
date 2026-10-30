<?php

// Exposes a non-persistent progression audit and an explicit transactional repair option.
// Depends on the account operation lock so rebuild cannot race a browser edit or restore.

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Progression\AuditAccountProgression;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

class AuditProgression extends Command
{
    protected $signature = 'achelife:progression {--user= : Profile ID for explicit multi-profile audits} {--repair : Commit rebuilt derived values} {--json}';

    protected $description = 'Audit progression without persisting changes, or explicitly repair derived values';

    public function handle(AuditAccountProgression $audit): int
    {
        $user = $this->option('user') ? User::query()->findOrFail($this->option('user')) : User::query()->sole();
        $lock = Cache::lock("achelife-account-write:{$user->id}", 300);
        if (! $lock->get()) {
            $this->error('The account is busy. Retry after its current operation completes.');

            return self::FAILURE;
        }
        try {
            $report = $audit->execute($user, (bool) $this->option('repair'));
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return self::SUCCESS;
        } finally {
            $lock->release();
        }
    }
}
