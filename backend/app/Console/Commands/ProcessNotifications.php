<?php
namespace App\Console\Commands;
use App\Domain\Notifications\NotificationWorker;
use App\Jobs\ProcessHaulHubNotifications;
use Illuminate\Console\Command;

final class ProcessNotifications extends Command {
    protected $signature='haulhub:notifications:process {--limit=25 : Maximum events and emails per batch (1-100)} {--queue : Queue one batch on the database connection} {--no-email : Only materialise the inbox}';
    protected $description='Process a bounded batch of HaulHub notifications (local/testing only)';
    public function handle(NotificationWorker $worker): int {
        if(!app()->environment('local','testing')) { $this->error('DEV14 processing is restricted to local/testing.'); return self::FAILURE; }
        $limit=filter_var($this->option('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
        if($limit===false) { $this->error('Limit must be 1-100.'); return self::FAILURE; }
        if($this->option('queue')) {
            if(config('queue.connections.database.driver')!=='database' || (int)config('queue.connections.database.retry_after',0)<=60) { $this->error('Configure database queue with retry_after greater than 60 seconds.'); return self::FAILURE; }
            ProcessHaulHubNotifications::dispatch($limit,!$this->option('no-email'))->onConnection('database')->onQueue('haulhub-notifications');
            $this->info('Notification batch queued.'); return self::SUCCESS;
        }
        $result=$worker->run($limit,!$this->option('no-email'));
        $this->line(json_encode($result,JSON_THROW_ON_ERROR));
        $this->line(json_encode($worker->health(),JSON_THROW_ON_ERROR));
        return $result['failed']>0?self::FAILURE:self::SUCCESS;
    }
}
