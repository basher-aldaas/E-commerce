<?php

namespace Modules\Orders\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Modules\Orders\Models\Order;

class OrderStatusUpdated implements ShouldBroadcastNow
{
    public function __construct(
        public readonly int $orderId,
        public readonly int $userId,
        public readonly string $status,
        public readonly ?string $updatedAt,
    ) {}

    //المعلومات الخاصة بالمستخدم المعين
    public static function from(Order $order): self
    {
        return new self(
            orderId: $order->id,
            userId: $order->user_id,
            status: $order->status,
            updatedAt: $order->updated_at?->toIso8601String(),
        );
    }








































    //القنوات يلي لح يتم نشر الاحداث الها
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('orders.'.$this->userId),
            new PrivateChannel('admin.orders'),
        ];
    }

    //اسم الحدث الحالي
    public function broadcastAs(): string
    {
        return 'order.status.updated';
    }

    // البيانات التي ترسل الى المتصفح
    public function broadcastWith(): array
    {
        return [
            'order_id' => $this->orderId,
            'user_id' => $this->userId,
            'status' => $this->status,
            'updated_at' => $this->updatedAt,
        ];
    }
}
