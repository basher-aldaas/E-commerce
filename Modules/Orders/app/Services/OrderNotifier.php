<?php

namespace Modules\Orders\Services;

use Illuminate\Contracts\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Modules\Orders\Events\OrderPlaced;
use Modules\Orders\Events\OrderStatusUpdated;
use Modules\Orders\Mail\OrderStatusUpdatedMail;
use Modules\Orders\Models\Order;
use Throwable;

class OrderNotifier
{


    //جيب المعلومات يلي بدي انشرها وانشرها
    //انشر الحدث عالقناةوبالتالي يلي مشترك بالقناة بشوف
    public function placed(Order $order): void
    {
        $this->broadcast(OrderPlaced::from($order));
    }

    public function statusChanged(Order $order): void
    {
        $this->broadcast(OrderStatusUpdated::from($order));

        $order->loadMissing('user');

        //ارسال الايميل بعد النشر
        if ($order->user !== null) {
            $this->send($order->user->email, new OrderStatusUpdatedMail($order));
        }
    }

    private function broadcast(object $event): void
    {
        try {
            broadcast($event);
        } catch (Throwable $e) {
            report($e);
        }
    }

    private function send(string $email, Mailable $mail): void
    {
        try {
            Mail::to($email)->send($mail);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
