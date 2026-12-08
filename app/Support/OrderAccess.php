<?php

namespace App\Support;

use App\Models\Order;
use App\Services\AdminRoleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * BUG-008/009/010: an order number alone is not proof of ownership.
 *
 * Access is granted by one of:
 *  - being the authenticated owner (orders.user_id), or an active
 *    admin who holds the orders permission (BUG-044);
 *  - having placed the order in this session (checkout grants view + action
 *    access, so legitimate guest checkout/payment keeps working);
 *  - opening a signed, expiring link for that exact order (payment links
 *    also grant action access for the resulting session; confirmation /
 *    invoice links grant view access only).
 *
 * State-changing payment actions (verify / failed / switch-to-COD / cancel)
 * deliberately do NOT accept a signed URL directly: they require the
 * session established at checkout or via the signed payment page, or an
 * authenticated owner. A bare/guessed order number grants nothing.
 */
class OrderAccess
{
    private const VIEW_KEY = 'accessible_orders';
    private const ACTION_KEY = 'order_action_access';

    public static function grant(Request $request, string $orderNumber, bool $actions = false): void
    {
        self::push($request, self::VIEW_KEY, $orderNumber);
        if ($actions) {
            self::push($request, self::ACTION_KEY, $orderNumber);
        }
    }

    public static function canView(Request $request, Order $order): bool
    {
        return self::isOwnerOrAdmin($request, $order)
            || self::inSession($request, self::VIEW_KEY, $order->order_number)
            || self::inSession($request, self::ACTION_KEY, $order->order_number)
            || $request->hasValidSignature();
    }

    public static function canAct(Request $request, Order $order): bool
    {
        return self::isOwnerOrAdmin($request, $order)
            || self::inSession($request, self::ACTION_KEY, $order->order_number);
    }

    public static function paymentUrl(Order $order): string
    {
        return URL::temporarySignedRoute('payment.checkout', now()->addHours(48), [
            'orderNumber' => $order->order_number,
        ]);
    }

    public static function confirmationUrl(Order $order): string
    {
        return URL::temporarySignedRoute('checkout.confirmation', now()->addDays(30), [
            'orderNumber' => $order->order_number,
        ]);
    }

    public static function invoiceUrl(Order $order, array $extra = []): string
    {
        return URL::temporarySignedRoute('order.invoice', now()->addDays(30), array_merge([
            'orderNumber' => $order->order_number,
        ], $extra));
    }

    private static function isOwnerOrAdmin(Request $request, Order $order): bool
    {
        $user = $request->user();

        if (! $user) {
            return false;
        }

        // BUG-036/044: deactivated accounts get nothing from their
        // identity, and admin access requires the orders module —
        // being any admin is not enough.
        if (AdminRoleService::isDeactivated($user->id)) {
            return false;
        }

        return ($order->user_id !== null && (int) $order->user_id === (int) $user->id)
            || AdminRoleService::hasPermission($user, 'orders');
    }

    private static function inSession(Request $request, string $key, string $orderNumber): bool
    {
        return $request->hasSession()
            && in_array($orderNumber, (array) $request->session()->get($key, []), true);
    }

    private static function push(Request $request, string $key, string $orderNumber): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $orders = (array) $request->session()->get($key, []);
        if (! in_array($orderNumber, $orders, true)) {
            $orders[] = $orderNumber;
            // Keep the session payload bounded.
            $request->session()->put($key, array_slice($orders, -20));
        }
    }
}
