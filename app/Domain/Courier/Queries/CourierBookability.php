<?php

namespace App\Domain\Courier\Queries;

use App\Domain\Courier\Actions\BookSteadfastShipment;
use App\Domain\Order\DispatchGate;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Models\Order;

/**
 * Whether an order is one a courier may be asked to carry, and if not, why.
 *
 * A storefront order, a wholesale order delivered to the business, and the
 * replacement an exchange sends. One place, asked by the booking itself
 * ({@see BookSteadfastShipment}, which every courier's booking runs through)
 * and by the order page, so the button and the server never disagree.
 *
 * A wholesale order also needs its payment: it is paid in full before anything
 * happens to it (D34), the courier collects nothing at the door, and staff may
 * move an unpaid one to Confirmed by hand -- so without this its goods could
 * leave for nothing.
 *
 * A replacement goes out only once the goods it is swapped for came back and
 * were approved, which is what sets its stock aside (D35), and, when its
 * customer pays online, once that payment arrived.
 */
class CourierBookability
{
    public function __construct(
        protected DispatchGate $gate,
    ) {}

    /** A kind of order that goes out by courier at all. */
    public static function ships(Order $order): bool
    {
        return match ($order->source) {
            OrderSource::Website, OrderSource::Exchange => true,
            // Kept at Banij Warehouse as the business's own stock: nothing is sent (D34).
            OrderSource::ErpWholesale => $order->wholesale_destination?->storesStock() !== true,
            // Nothing places these yet. Named, not left to a default: whoever adds a kind
            // of order decides here whether it ships (D167, OrderKindsJourneyTest).
            OrderSource::ManualEntry, OrderSource::Api, OrderSource::AdminEntry, OrderSource::ExternalChannel => false,
        };
    }

    /** The safe code for why not (courier.booking.refused.*), or null when it may be booked. */
    public function refusal(Order $order): ?string
    {
        return match (true) {
            $order->source === OrderSource::ErpWholesale && ! self::ships($order) => 'stored_purchase',
            ! self::ships($order) => 'not_bookable_kind',
            $order->source === OrderSource::ErpWholesale && $order->payment?->status->isSettled() !== true => 'wholesale_unpaid',
            $order->source === OrderSource::Exchange && $order->status === OrderStatus::PendingConfirmation => 'exchange_not_approved',
            $this->gate->awaitsExchangePayment($order) => 'exchange_unpaid',
            // A courier is booked once the order is Confirmed (D50).
            ! $this->gate->mayBook($order) => 'not_dispatched',
            default => null,
        };
    }
}
