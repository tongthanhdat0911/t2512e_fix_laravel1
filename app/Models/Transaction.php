<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Transaction extends Model
{
    use HasFactory;

    protected $fillable = [
        'booking_id', 'payment_method_id', 'amount', 'currency', 'transaction_code',
        'transaction_type', 'status', 'refund_status', 'payment_date', 'gateway_response'
    ];
}
