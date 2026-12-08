<?php

namespace App\Support;

use App\Models\Order;
use App\Services\AdminRoleService;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

/**
 * BUG-008/009/010/039: an order number alone is not proof of ownership,
 * and a grant for one purpose must not widen into another.
 *
 * Access is granted by one of:
 *  - being the authenticated owner (orders.user_id), or an active
 *    admin who holds the orders permission (BUG-044);
 *  - a session grant recorded for that exact order, purpose and
 *    expiry (checkout grants payment/confirmation/invoice/tracking
 *    view + payment actions; a signed link grants only its own
 *    purpose; tracking contact verification grants tracking only);
 *  - opening a signed, expiring link for that exact order and route.
 *
 * BUG-039: every session grant carries its own expiry timestamp and
 * purpose scope, capped at the signed link's expiry when it comes
 * from one, so grants never outlive the link that created them and
 * tracking access can never open the full-PII invoice.
 *
 * State-changing payment actions (verify / failed / switch-to-COD /
 * cancel) deliberately do NOT accept a signed URL directly: they
 * require the session established at checkout or via the signed
 * payment page, or an authenticated owner.
 */
class OrderAccess
{
    private const GRANTS_KEY = 'order_access_grants';

    /** Purposes a view grant can cover. */
    public const SCOPES = ['payment', 'confirmation', 'invoice', 'tracking'];

    /**
     * Record a scoped, expiring session grant.
     *
     * @param  string[]  $scopes  view purposes covered by this grant
     */
    public static function grant(
        Request $request,
        string $orderNumber,
        bool $actions = false,
        array $scopes = ['confirmation', 'invoice'],
        ?CarbonInterface $expiresAt = null,
    ): void {
        if (! $request->hasSession()) {
            return;
        }

        $expires = ($expiresAt ?? now()->addHours(24))->getTimestamp();
        $grants = self::grants($request);
        $existing = $grants[$orderNumber] ?? ['scopes' => [], 'actions_until' => 0];

        foreach ($scopes as $scope) {
            if (in_array($scope, self::SCOPES, true)) {
                // Never shorten an existing longer grant for a scope.
                $existing['scopes'][$scope] = max($existing['scopes'][$scope] ?? 0, $expires);
            }
        }
        if ($actions) {
            $existing['actions_until'] = max((int) ($existing['actions_until'] ?? 0), $expires);
        }

        $grants[$orderNumber] = $existing;
        // Keep the session payload bounded, newest grants last.
        $request->session()->put(self::GRANTS_KEY, array_slice($grants, -20, null, true));
    }

    public static function canView(Request $request, Order $order, string $purpose = 'confirmation'): bool
    {
        if (self::isOwnerOrAdmin($request, $order)) {
            return true;
        }

        $grant = self::grants($request)[$order->order_number] ?? null;
        if ($grant && (int) ($grant['scopes'][$purpose] ?? 0) > now()->getTimestamp()) {
            return true;
        }

        // A valid signature only ever covers the route it was minted
        // for; controllers pass that route's purpose.
        return $request->hasValidSignature();
    }

    public static function canAct(Request $request, Order $order): bool
    {
        if (self::isOwnerOrAdmin($request, $order)) {
            return true;
        }

        $grant = self::grants($request)[$order->order_number] ?? null;

        return $grant && (int) ($grant['actions_until'] ?? 0) > now()->getTimestamp();
    }

    /** Expiry embedded in a signed URL, if present. */
    public static function linkExpiry(Request $request): ?CarbonInterface
    {
        $expires = $request->query('expires');

        return is_numeric($expires) ? now()->setTimestamp((int) $expires) : null;
    }

    public static function paymentUrl(Order $order): string
    {
        // BUG-039: payment links live only as long as the unpaid
        // order itself (30 minutes by default); legacy orders
        // without an expiry get a short 2-hour link.
        $expiry = $order->expires_at && $order->expires_at->isFuture()
            ? $order->expires_at
            : now()->addHours(2);

        return URL::temporarySignedRoute('payment.checkout', $expiry, [
            'orderNumber' => $order->order_number,
        ]);
    }

    public static function confirmationUrl(Order $order): string
    {
        // Shortened from 30 days (BUG-039); the session grant it
        // creates is capped at 24h and confirmation-scope only.
        return URL::temporarySignedRoute('checkout.confirmation', now()->addDays(7), [
            'orderNumber' => $order->order_number,
        ]);
    }

    public static function invoiceUrl(Order $order, array $extra = []): string
    {
        return URL::temporarySignedRoute('order.invoice', now()->addDays(7), array_merge([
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

    /**
     * Normalised grants map. Legacy list-format grants (pre-BUG-039,
     * no expiry/scope) are deliberately ignored: those sessions must
     * re-establish access via a signed link, tracking check or login.
     */
    private static function grants(Request $request): array
    {
        if (! $request->hasSession()) {
            return [];
        }

        $grants = $request->session()->get(self::GRANTS_KEY, []);
        if (! is_array($grants)) {
            return [];
        }

        return array_filter($grants, fn ($grant) => is_array($grant) && isset($grant['scopes']) && is_array($grant['scopes']));
    }
}
