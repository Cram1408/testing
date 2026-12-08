@extends('layouts.app')

@section('title', 'Complete Payment #' . $order->order_number . ' - AchaarG')

@section('content')
<div class="bg-amber-50/50 py-6 border-b border-amber-200/40">
    <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
        <div>
            <span class="text-[10px] font-extrabold uppercase tracking-wider text-amber-800 bg-amber-100 px-2.5 py-1 rounded-full border border-amber-200">
                <i class="fa-solid fa-shield-halved mr-1"></i> 256-Bit Encrypted Checkout
            </span>
            <h1 class="font-serif-heading text-2xl sm:text-3xl font-extrabold text-slate-900 mt-2">Complete Your Payment</h1>
        </div>
        <div class="text-left sm:text-right">
            <span class="text-[10px] uppercase font-bold text-slate-400 block">Order Reference</span>
            <span class="font-mono font-bold text-sm text-amber-950">{{ $order->order_number }}</span>
        </div>
    </div>
</div>

<div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 py-10">
    <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">

        <!-- Payment Gateway Card -->
        <div class="lg:col-span-7 bg-white rounded-3xl p-6 sm:p-8 border border-amber-200/80 shadow-sm space-y-6">
            @if($gateway['mode'] === 'razorpay')
                <div class="flex items-center justify-between border-b border-amber-100 pb-4">
                    <div>
                        <h2 class="font-serif-heading font-bold text-lg text-slate-900">Razorpay Secure Checkout</h2>
                        <p class="text-xs text-slate-500 mt-0.5">Pay via UPI, QR Code, Credit/Debit Card, or NetBanking</p>
                    </div>
                    <span class="px-2.5 py-1 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 text-[10px] font-bold">LIVE GATEWAY</span>
                </div>

                <div class="p-5 rounded-2xl bg-amber-50/50 border border-amber-200/70 space-y-3 text-xs">
                    <div class="flex justify-between">
                        <span class="text-slate-500">Customer</span>
                        <span class="font-bold text-slate-900">{{ $order->customer_name }}</span>
                    </div>
                    <div class="flex justify-between">
                        <span class="text-slate-500">Selected Method</span>
                        <span class="font-bold text-amber-900 uppercase">{{ $order->payment_method === 'online_upi' ? 'UPI / QR' : 'Card / NetBanking' }}</span>
                    </div>
                    <div class="flex justify-between pt-2 border-t border-amber-200/60">
                        <span class="font-bold text-slate-700">Amount Payable</span>
                        <span class="font-extrabold text-lg text-amber-900">₹{{ number_format($order->total_amount, 2) }}</span>
                    </div>
                </div>

                <button type="button" id="rzpPayBtn"
                    class="w-full py-4 rounded-2xl bg-gradient-to-r from-amber-700 to-amber-900 hover:from-amber-800 hover:to-amber-950 text-white font-bold text-sm shadow-xl shadow-amber-900/20 active:scale-95 transition-all flex items-center justify-center gap-2">
                    <i class="fa-solid fa-lock text-xs"></i>
                    <span>Pay ₹{{ number_format($order->total_amount, 2) }} with Razorpay</span>
                </button>

                <form id="rzpVerifyForm" action="{{ route('payment.verify', $order->order_number) }}" method="POST" class="hidden">
                    @csrf
                    <input type="hidden" name="razorpay_order_id" id="rzp_order_id">
                    <input type="hidden" name="razorpay_payment_id" id="rzp_payment_id">
                    <input type="hidden" name="razorpay_signature" id="rzp_signature">
                </form>

                <form id="rzpFailedForm" action="{{ route('payment.failed', $order->order_number) }}" method="POST" class="hidden">
                    @csrf
                    <input type="hidden" name="reason" id="rzp_fail_reason">
                </form>
            @elseif($gateway['mode'] === 'sandbox')
                <div class="flex items-center justify-between border-b border-amber-100 pb-4">
                    <div>
                        <h2 class="font-serif-heading font-bold text-lg text-slate-900">AchaarG Payment Gateway</h2>
                        <p class="text-xs text-slate-500 mt-0.5">Sandbox mode active (configure <code class="text-amber-800">RAZORPAY_KEY</code> in <code class="text-amber-800">.env</code> for live Razorpay)</p>
                    </div>
                    <span class="px-2.5 py-1 rounded-full bg-amber-100 text-amber-900 border border-amber-300 text-[10px] font-bold">TEST MODE</span>
                </div>

                <!-- Interactive Payment Method Preview -->
                <div class="grid grid-cols-2 gap-2 p-1 bg-amber-50/70 rounded-xl border border-amber-200/70 text-xs font-bold">
                    <button type="button" onclick="switchSandboxTab('upi')" id="tabUpi"
                        class="py-2 rounded-lg transition-all {{ $order->payment_method === 'online_upi' ? 'bg-white text-amber-900 shadow-xs' : 'text-slate-500' }}">
                        <i class="fa-solid fa-qrcode mr-1"></i> UPI / QR
                    </button>
                    <button type="button" onclick="switchSandboxTab('card')" id="tabCard"
                        class="py-2 rounded-lg transition-all {{ $order->payment_method === 'card' ? 'bg-white text-amber-900 shadow-xs' : 'text-slate-500' }}">
                        <i class="fa-solid fa-credit-card mr-1"></i> Card / NetBanking
                    </button>
                </div>

                <div id="panelUpi" class="{{ $order->payment_method === 'online_upi' ? '' : 'hidden' }} space-y-4">
                    <div class="p-4 rounded-2xl bg-amber-50/40 border border-amber-200/80 flex items-center gap-4">
                        <div class="w-16 h-16 rounded-xl bg-white border border-amber-200 flex items-center justify-center text-3xl text-amber-900 shrink-0">
                            <i class="fa-solid fa-qrcode"></i>
                        </div>
                        <div class="text-xs">
                            <p class="font-bold text-slate-900">Instant UPI Payment</p>
                            <p class="text-slate-500 mt-0.5">Supports Google Pay, PhonePe, Paytm & BHIM UPI.</p>
                        </div>
                    </div>
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1.5">UPI ID (Optional in Test Mode)</label>
                        <input type="text" value="customer@okaxis" class="w-full bg-slate-50 border border-slate-200 rounded-xl p-3 text-xs font-mono font-semibold text-slate-900 focus:outline-none focus:ring-2 focus:ring-amber-500">
                    </div>
                </div>

                <div id="panelCard" class="{{ $order->payment_method === 'card' ? '' : 'hidden' }} space-y-3">
                    <div>
                        <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1.5">Test Card Number</label>
                        <input type="text" value="4111 •••• •••• 1111" readonly class="w-full bg-slate-50 border border-slate-200 rounded-xl p-3 text-xs font-mono font-semibold text-slate-900">
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1.5">Expiry</label>
                            <input type="text" value="12/29" readonly class="w-full bg-slate-50 border border-slate-200 rounded-xl p-3 text-xs font-mono font-semibold text-slate-900">
                        </div>
                        <div>
                            <label class="block text-[11px] font-bold text-slate-600 uppercase tracking-wider mb-1.5">CVV</label>
                            <input type="password" value="123" readonly class="w-full bg-slate-50 border border-slate-200 rounded-xl p-3 text-xs font-mono font-semibold text-slate-900">
                        </div>
                    </div>
                </div>

                <div class="space-y-3 pt-2">
                    <form action="{{ route('payment.verify', $order->order_number) }}" method="POST">
                        @csrf
                        <input type="hidden" name="gateway_order_id" value="{{ $gateway['order_id'] }}">
                        <input type="hidden" name="sandbox_token" value="{{ $gateway['signature_token'] }}">
                        <button type="submit"
                            class="w-full py-4 rounded-2xl bg-gradient-to-r from-amber-700 to-amber-900 hover:from-amber-800 hover:to-amber-950 text-white font-bold text-sm shadow-xl shadow-amber-900/20 active:scale-95 transition-all flex items-center justify-center gap-2">
                            <i class="fa-solid fa-circle-check text-xs"></i>
                            <span>Pay ₹{{ number_format($order->total_amount, 2) }} Now (Confirm Payment)</span>
                        </button>
                    </form>

                    <form action="{{ route('payment.failed', $order->order_number) }}" method="POST">
                        @csrf
                        <input type="hidden" name="reason" value="Simulated payment failure by user.">
                        <button type="submit"
                            class="w-full py-2.5 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 font-bold text-xs transition-all">
                            Simulate Payment Failure
                        </button>
                    </form>
                </div>
            @else
                <div class="p-5 rounded-2xl bg-rose-50 border border-rose-200 space-y-2">
                    <h2 class="font-serif-heading font-bold text-lg text-slate-900">Online payment unavailable</h2>
                    <p class="text-xs text-slate-600">We could not start an online payment for this order. Your order has not been marked as paid. Please switch to Cash on Delivery below or cancel and try again later.</p>
                </div>
            @endif

            <!-- Alternative Actions -->
            <div class="pt-4 border-t border-slate-100 flex flex-col sm:flex-row items-center justify-between gap-3">
                @if($enableCod ?? true)
                <form action="{{ route('payment.cod', $order->order_number) }}" method="POST" class="w-full sm:w-auto">
                    @csrf
                    <button type="submit" class="w-full px-4 py-2.5 rounded-xl bg-amber-50 hover:bg-amber-100 text-amber-900 border border-amber-200 text-xs font-bold transition-all">
                        <i class="fa-solid fa-hand-holding-dollar mr-1"></i> Switch to Cash on Delivery
                    </button>
                </form>
                @endif

                <form action="{{ route('payment.cancel', $order->order_number) }}" method="POST" class="w-full sm:w-auto">
                    @csrf
                    <button type="submit" class="w-full px-4 py-2.5 rounded-xl text-slate-500 hover:text-rose-700 hover:bg-rose-50 text-xs font-semibold transition-all">
                        Cancel & Return to Cart
                    </button>
                </form>
            </div>
        </div>

        <!-- Order Summary Sidebar -->
        <div class="lg:col-span-5 bg-white rounded-3xl p-6 border border-amber-100 shadow-sm space-y-4">
            <h3 class="font-serif-heading font-bold text-base text-slate-900 border-b border-slate-100 pb-3">Order Summary</h3>
            <div class="space-y-3 max-h-64 overflow-y-auto divide-y divide-slate-100">
                @foreach($order->items as $item)
                    <div class="pt-2.5 first:pt-0 flex items-center justify-between gap-3 text-xs">
                        <div class="min-w-0">
                            <p class="font-bold text-slate-900 truncate">{{ $item->product_name }}</p>
                            <p class="text-[11px] text-amber-800">{{ $item->variant_weight }} × {{ $item->quantity }}</p>
                        </div>
                        <span class="font-bold text-slate-900 shrink-0">₹{{ number_format($item->total_price, 2) }}</span>
                    </div>
                @endforeach
            </div>
            <div class="pt-3 border-t border-slate-200 space-y-1.5 text-xs text-slate-600">
                <div class="flex justify-between">
                    <span>Subtotal</span>
                    <span class="font-bold text-slate-900">₹{{ number_format($order->subtotal, 2) }}</span>
                </div>
                <div class="flex justify-between">
                    <span>Shipping</span>
                    <span class="font-bold {{ $order->shipping_fee == 0 ? 'text-emerald-700' : 'text-slate-900' }}">
                        {{ $order->shipping_fee == 0 ? 'FREE' : '₹' . number_format($order->shipping_fee, 2) }}
                    </span>
                </div>
                @if(($order->packaging_fee ?? 0) > 0)
                <div class="flex justify-between">
                    <span>Packaging</span>
                    <span class="font-bold text-slate-900">₹{{ number_format($order->packaging_fee, 2) }}</span>
                </div>
                @endif
                @if($order->discount_amount > 0)
                <div class="flex justify-between text-emerald-700">
                    <span>Coupon Discount{{ $order->coupon_code ? ' ('.$order->coupon_code.')' : '' }}</span>
                    <span class="font-bold">− ₹{{ number_format($order->discount_amount, 2) }}</span>
                </div>
                @endif
                <div class="flex justify-between pt-2 border-t border-slate-200 text-sm font-extrabold text-amber-900">
                    <span>Total Payable</span>
                    <span>₹{{ number_format($order->total_amount, 2) }}</span>
                </div>
            </div>
        </div>

    </div>
</div>

@if($gateway['mode'] === 'razorpay')
@push('scripts')
<script src="https://checkout.razorpay.com/v1/checkout.js"></script>
<script>
    const rzpOptions = {
        key: "{{ $gateway['key'] }}",
        amount: "{{ $gateway['amount'] }}",
        currency: "{{ $gateway['currency'] }}",
        name: "AchaarG",
        description: "Order #{{ $order->order_number }}",
        order_id: "{{ $gateway['order_id'] }}",
        prefill: {
            name: "{{ $order->customer_name }}",
            email: "{{ $order->customer_email }}",
            contact: "{{ $order->customer_phone }}"
        },
        theme: { color: "#B45309" },
        handler: function (response) {
            document.getElementById('rzp_order_id').value = response.razorpay_order_id;
            document.getElementById('rzp_payment_id').value = response.razorpay_payment_id;
            document.getElementById('rzp_signature').value = response.razorpay_signature;
            document.getElementById('rzpVerifyForm').submit();
        }
    };

    const rzpInstance = new Razorpay(rzpOptions);
    rzpInstance.on('payment.failed', function (response) {
        document.getElementById('rzp_fail_reason').value = response.error.description || 'Payment failed.';
        document.getElementById('rzpFailedForm').submit();
    });

    document.getElementById('rzpPayBtn').addEventListener('click', function () {
        rzpInstance.open();
    });
</script>
@endpush
@elseif($gateway['mode'] === 'sandbox')
@push('scripts')
<script>
    function switchSandboxTab(tab) {
        document.getElementById('panelUpi').classList.toggle('hidden', tab !== 'upi');
        document.getElementById('panelCard').classList.toggle('hidden', tab !== 'card');
        document.getElementById('tabUpi').className = 'py-2 rounded-lg transition-all ' + (tab === 'upi' ? 'bg-white text-amber-900 shadow-xs' : 'text-slate-500');
        document.getElementById('tabCard').className = 'py-2 rounded-lg transition-all ' + (tab === 'card' ? 'bg-white text-amber-900 shadow-xs' : 'text-slate-500');
    }
</script>
@endpush
@endif
@endsection

