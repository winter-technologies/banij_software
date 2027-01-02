<?php

namespace App\Domain\Order\Actions;

use App\Domain\Order\Enums\OrderDeliveryStatus;
use App\Domain\Order\Enums\OrderFulfillmentStatus;
use App\Domain\Order\Enums\OrderStatus;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Models\Order;
use App\Support\StatusHistory\StatusChange;

/**
 * Keep the order's own status in step with its fulfilment and delivery axes,
 * wherever {@see OrderStatus} already has a matching case (§18, §20, §21).
 *
 * Called at the end of every {@see AdvanceOrderFulfilmentStatus}/
 * {@see AdvanceOrderDeliveryStatus} move, in the same transaction. Nothing
 * before this batch ever moved `status` through its picking/packing/shipped
 * states (P6.B/P6.C were not built), so this is a best-effort sync, not a
 * hard requirement: every check goes through {@see Order::canTransitionTo()}
 * first and is silently skipped when the order's own status is not currently
 * somewhere the move is legal from, rather than forcing an illegal jump or
 * throwing. `OrderFulfillmentStatus::PartiallyFulfilled` has no matching
 * `OrderStatus` case at all and is never rolled up — it is a state staff
 * chooses by hand, from what they see on each line.
 */
class RollUpOrderStatus
{
    public function handle(Order $order): void
    {
        $this->followReplacement($order);

        // "Send my stock to me" (2026-12-15): a wholesale order stays Paid, which never
        // rolls up to Delivered, yet its units leave the Partner's stock on delivery.
        // Keyed by line, so the next roll-up moves nothing twice.
        if ($order->delivery_status === OrderDeliveryStatus::Delivered && $order->shipsPartnerStock()) {
            app(MarkPartnerStockSold::class)->handle($order);
        }

        if ($order->delivery_status === OrderDeliveryStatus::Delivered
            && $order->canTransitionTo(OrderStatus::Delivered)) {
            app(MarkPartnerStockSold::class)->handle($order);

            $order->moveTo(
                OrderStatus::Delivered,
                StatusChange::bySystem('The order reached Delivered on its delivery status.'),
                OrderStatusChangeSource::System,
            );
        }

        if ($order->fulfillment_status === OrderFulfillmentStatus::Fulfilled
            && $order->delivery_status === OrderDeliveryStatus::Delivered
            && ($order->payment?->status->isSettled() ?? false)
            && $order->canTransitionTo(OrderStatus::Completed)) {
            $order->moveTo(
                OrderStatus::Completed,
                StatusChange::bySystem('Fulfilled, delivered and paid.'),
                OrderStatusChangeSource::System,
            );
        }
    }

    /**
     * An exchange's replacement is moved by its fulfilment and delivery, like a
     * wholesale order, but lives on like a storefront one: whether it can be
     * returned, exchanged again, reported damaged or still edited, and when its
     * Partner hears it was sent, are all read from its own status. So that status
     * follows its parcel (D167). Found 2027-01-02: it stayed Confirmed for good.
     *
     * Only ever forward, by moves the status map allows, and never out of a hold,
     * a cancellation or the wait for the returned goods to be approved.
     */
    protected function followReplacement(Order $order): void
    {
        if (! $order->isExchange() || in_array($order->status, [OrderStatus::PendingConfirmation, OrderStatus::OnHold, OrderStatus::Cancelled], true)) {
            return;
        }

        $target = match (true) {
            $order->delivery_status === OrderDeliveryStatus::Delivered => OrderStatus::Delivered,
            in_array($order->delivery_status, [
                OrderDeliveryStatus::Shipped, OrderDeliveryStatus::InTransit, OrderDeliveryStatus::OutForDelivery,
                OrderDeliveryStatus::PartiallyDelivered, OrderDeliveryStatus::FailedDelivery,
            ], true) => OrderStatus::Shipped,
            $order->fulfillment_status->isReadyForDispatch() => OrderStatus::ReadyForPickup,
            in_array($order->fulfillment_status, [
                OrderFulfillmentStatus::Processing, OrderFulfillmentStatus::Picking, OrderFulfillmentStatus::Packing,
            ], true) => OrderStatus::Processing,
            default => null,
        };

        $way = [OrderStatus::Processing, OrderStatus::Packing, OrderStatus::ReadyForPickup, OrderStatus::Shipped, OrderStatus::Delivered];
        $goal = $target === null ? false : array_search($target, $way, true);

        if ($goal === false) {
            return;
        }

        for ($step = (int) array_search($order->status, [null, ...$way], true); $step <= $goal; $step++) {
            // Delivered is the move below, which also counts its units as sold.
            if ($way[$step] !== OrderStatus::Delivered && $order->canTransitionTo($way[$step])) {
                $order->moveTo(
                    $way[$step],
                    StatusChange::bySystem('The replacement\'s parcel reached this step.'),
                    OrderStatusChangeSource::System,
                );
            }
        }
    }
}
