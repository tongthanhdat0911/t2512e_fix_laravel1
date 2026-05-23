<?php
namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Srmklive\PayPal\Services\PayPal as PayPalClient;
use App\Models\Booking;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

class PaymentController extends Controller
{
    // Bước 1: Tạo giao dịch và chuyển hướng sang PayPal
    public function createPaypalPayment(Request $request, $booking_id)
    {
        $booking = Booking::findOrFail($booking_id);
        $paypal = new PayPalClient;
        $paypal->setApiCredentials(config('paypal'));
        $token = $paypal->getAccessToken();
        // srmklive/paypal may return an array with access_token or a plain token string
        if (is_array($token) && isset($token['access_token'])) {
            // SDK expects an array response for setAccessToken()
            $paypal->setAccessToken($token);
        } elseif (is_string($token) && !empty($token)) {
            // wrap string token into an array to satisfy type hints
            $paypal->setAccessToken(['access_token' => $token]);
        } else {
            \Log::error('PayPal authentication failed, invalid access token response', ['token_response' => $token]);
            return back()->with('error', 'Không thể kết nối tới PayPal. Vui lòng kiểm tra cấu hình PAYPAL.');
        }

        $order = [
            "intent" => "CAPTURE",
            "purchase_units" => [[
                "amount" => [
                    "currency_code" => config('paypal.currency', 'USD'),
                    "value" => $booking->deposit_amount ?? 10
                ],
                "description" => "Dat coc lich kham #{$booking->id}",
            ]],
            "application_context" => [
                "cancel_url" => route('payment.paypal.cancel', $booking->id),
                "return_url" => route('payment.paypal.return', $booking->id),
            ]
        ];
        $response = $paypal->createOrder($order);
        \Log::info('PayPal createOrder response', ['response' => $response]);
        \Log::info('PayPal access token', ['token' => $token]);
        if (isset($response['links'])) {
            foreach ($response['links'] as $link) {
                if ($link['rel'] === 'approve') {
                    return redirect()->away($link['href']);
                }
            }
        }
        $msg = 'Không tạo được giao dịch PayPal.';
        if (isset($response['name']) || isset($response['message'])) {
            $msg .= ' ' . ($response['name'] ?? '') . ' ' . ($response['message'] ?? '');
        }
        return back()->with('error', $msg);
    }

    // Bước 2: Xử lý khi PayPal redirect về (thành công)
    public function handlePaypalReturn(Request $request, $booking_id)
    {
        $paypal = new PayPalClient;
        $paypal->setApiCredentials(config('paypal'));
        $token = $paypal->getAccessToken();
        if (is_array($token) && isset($token['access_token'])) {
            $paypal->setAccessToken($token);
        } elseif (is_string($token) && !empty($token)) {
            $paypal->setAccessToken(['access_token' => $token]);
        } else {
            \Log::error('PayPal authentication failed during capture, invalid access token response', ['token_response' => $token]);
            return redirect()->route('patient.appointments')->with('error', 'Không thể xác thực PayPal. Vui lòng thử lại sau.');
        }
        $orderId = $request->get('token');
        $response = $paypal->capturePaymentOrder($orderId);
        if (isset($response['status']) && $response['status'] === 'COMPLETED') {
            // Cập nhật trạng thái booking và transaction, và chỉ khi slot còn chỗ thì reserve
            $result = DB::transaction(function() use ($booking_id, $response) {
                $booking = Booking::with('timeSlot')->findOrFail($booking_id);
                $slot = $booking->timeSlot;
                if (!$slot) {
                    // No slot linked — fail gracefully
                    return ['ok' => false, 'message' => 'Time slot not found.'];
                }

                // Reload with lock to prevent race conditions
                $slot = \App\Models\TimeSlot::where('id', $slot->id)->lockForUpdate()->first();

                if ($slot->current_patient >= $slot->max_patient) {
                    // Slot full — mark booking cancelled/failed
                    $booking->status = 3; // cancelled
                    $booking->save();
                    // Record a failed transaction for audit
                    Transaction::create([
                        'booking_id' => $booking->id,
                        'payment_method_id' => 3,
                        'amount' => $response['purchase_units'][0]['payments']['captures'][0]['amount']['value'] ?? 0,
                        'currency' => $response['purchase_units'][0]['payments']['captures'][0]['amount']['currency_code'] ?? 'USD',
                        'transaction_code' => $response['id'] ?? null,
                        'status' => 0,
                        'payment_date' => now(),
                        'gateway_response' => json_encode($response),
                    ]);
                    return ['ok' => false, 'message' => 'Slot full'];
                }

                // Reserve the slot
                $slot->increment('current_patient');
                if ($slot->current_patient >= $slot->max_patient) {
                    $slot->update(['status' => 0]);
                }

                // Mark booking as confirmed/paid
                $booking->status = 1; // confirmed/paid
                $booking->save();

                // Persist transaction record
                Transaction::create([
                    'booking_id' => $booking->id,
                    'payment_method_id' => 3, // PayPal
                    'amount' => $response['purchase_units'][0]['payments']['captures'][0]['amount']['value'] ?? 0,
                    'currency' => $response['purchase_units'][0]['payments']['captures'][0]['amount']['currency_code'] ?? 'USD',
                    'transaction_code' => $response['id'] ?? null,
                    'status' => 1,
                    'payment_date' => now(),
                    'gateway_response' => json_encode($response),
                ]);

                return ['ok' => true];
            });

            if ($result['ok']) {
                return redirect()->route('patient.appointments')->with('success', 'Thanh toán thành công!');
            }
            return redirect()->route('patient.appointments')->with('error', 'Thanh toán thành công nhưng ca đã đầy. Vui lòng liên hệ hỗ trợ.');
        }
    return redirect()->route('patient.appointments')->with('error', 'Thanh toán thất bại!');
    }

    // Bước 3: Xử lý khi PayPal cancel
    public function handlePaypalCancel($booking_id)
    {
    return redirect()->route('patient.appointments')->with('error', 'Bạn đã hủy thanh toán.');
    }
}
