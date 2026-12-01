<?php

use Illuminate\Support\Facades\Broadcast;
use Modules\Users\Models\User;

// مثال: المستخدم صاحب المعرف 15 فقط يستطيع الاشتراك بالقناة orders.15
Broadcast::channel('orders.{userId}', function (User $user, $userId) {
    return (int) $user->id === (int) $userId;
});

Broadcast::channel('admin.orders', function (User $user) {
    return $user->hasRole('admin');
});
