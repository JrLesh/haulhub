<?php
namespace App\Http\Controllers\Api\V1;
use App\Domain\Notifications\NotificationService as S;
use App\Support\Http\ApiResponse as Api;
use Illuminate\Http\Request;
final class NotificationController {
    public function __construct(private S $service) {}
    private function page(Request $r): int { return (int)($r->validate(['page'=>'sometimes|integer|min:1|max:10000'])['page']??1); }
    public function inbox(Request $r) { $r->validate(['unread'=>'sometimes|boolean']); return Api::success($r,$this->service->inbox($this->page($r),$r->boolean('unread'))); }
    public function read(Request $r,string $notification) { return Api::success($r,$this->service->read($notification)); }
    public function readAll(Request $r) { return Api::success($r,$this->service->readAll()); }
    public function preferences(Request $r) { return Api::success($r,$this->service->preferences()); }
    public function setPreferences(Request $r) { $d=$r->validate(['email_enabled'=>'required|boolean','user_id'=>'prohibited']); return Api::success($r,$this->service->setPreferences($r->boolean('email_enabled'))); }
    public function messages(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->service->messages($organisation,$shipment,$this->page($r))); }
    public function send(Request $r,string $organisation,string $shipment) { return Api::success($r,$this->service->send($r,$organisation,$shipment,$r->validate(['client_message_id'=>'required|uuid','body'=>'required|string|max:10000','sender_user_id'=>'prohibited','recipient_user_id'=>'prohibited','created_at'=>'prohibited'])),201); }
    public function report(Request $r,string $organisation,string $shipment,string $message) { return Api::success($r,$this->service->report($r,$organisation,$shipment,$message,$r->validate(['reason'=>'required|string|max:1000'])['reason']),201); }
    public function reports(Request $r,string $platform) { return Api::success($r,$this->service->reports($platform,$this->page($r))); }
    public function health(Request $r,string $platform) { return Api::success($r,$this->service->health($platform)); }
}
