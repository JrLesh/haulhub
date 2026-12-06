<?php
namespace App\Jobs;
use App\Domain\Notifications\NotificationWorker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

final class ProcessHaulHubNotifications implements ShouldQueue {
    use Dispatchable,InteractsWithQueue,Queueable,SerializesModels;
    public int $tries=1;
    public int $timeout=60;
    public function __construct(public int $limit=25,public bool $sendEmail=true) {}
    public function handle(NotificationWorker $worker): void { $worker->run($this->limit,$this->sendEmail); }
}
