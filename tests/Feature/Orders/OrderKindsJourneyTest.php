<?php

use App\Domain\Access\Enums\PlatformRole;
use App\Domain\Account\VerificationCodes;
use App\Domain\Address\Actions\SaveSharedAddress;
use App\Domain\Address\Enums\AddressOwnerType;
use App\Domain\Address\Enums\ClientAddressType;
use App\Domain\Billing\Enums\FeeType;
use App\Domain\Courier\Actions\ApplyCourierStatus;
use App\Domain\Courier\Enums\CourierProviderCode;
use App\Domain\Courier\Enums\ShipmentStatusChangeSource;
use App\Domain\Courier\Models\Shipment;
use App\Domain\Courier\Queries\CourierBookability;
use App\Domain\Inventory\Models\PartnerStockItem;
use App\Domain\Location\Models\BdLocation;
use App\Domain\Order\Actions\ConfirmCodOrder;
use App\Domain\Order\Actions\DecideOrderReturn;
use App\Domain\Order\Actions\FinalizeReturnInspection;
use App\Domain\Order\Actions\PlaceWebsiteOrder;
use App\Domain\Order\Actions\ReceiveReturnParcel;
use App\Domain\Order\Actions\RequestOrderReturn;
use App\Domain\Order\Actions\SendCodConfirmationCode;
use App\Domain\Order\Actions\StartReturnInspection;
use App\Domain\Order\Data\ReturnedLine;
use App\Domain\Order\Data\ReturnSubmission;
use App\Domain\Order\Data\WebsiteOrderSubmission;
use App\Domain\Order\Enums\OrderSource;
use App\Domain\Order\Enums\OrderStage;
use App\Domain\Order\Enums\OrderStatusChangeSource;
use App\Domain\Order\Enums\ReturnCaseType;
use App\Domain\Order\Enums\ReturnDisposition;
use App\Domain\Order\Enums\ReturnReason;
use App\Domain\Order\Enums\WholesaleDestination;
use App\Domain\Order\Models\Order;
use App\Domain\Package\Enums\PackageFeature;
use App\Domain\Settings\Enums\SettingType;
use App\Domain\Settings\SettingsRepository;
use App\Domain\Wallet\WalletPaymentMethod;
use App\Domain\Website\CodTerms;
use App\Domain\Website\Data\WebsiteCustomerDetails;
use App\Domain\Website\Enums\WebsiteProductStatus;
use App\Domain\Website\Enums\WebsiteSyncStatus;
use App\Domain\Website\Models\Website;
use App\Domain\Website\Models\WebsiteProduct;
use App\Support\Money\Currency;
use App\Support\Money\Money;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Every kind of order, taken through its whole life by the buttons staff press and
 * the words couriers send (D167).
 *
 * Found 2027-01-02: an exchange's replacement could not be booked with a courier,
 * and once delivered could not be returned, because rules were written for
 * storefront and wholesale orders and the third kind fell through. A rule that
 * forgets a kind fails here. Every courier answer is faked.
 */

require_once __DIR__.'/../Courier/ShipmentLabelFixtures.php';
require_once __DIR__.'/WholesaleOpsFixtures.php';

/** The kinds nothing places yet. Placing one means adding its journey below. */
const ORDER_KINDS_NOT_PLACED = [OrderSource::ManualEntry, OrderSource::Api, OrderSource::AdminEntry, OrderSource::ExternalChannel];

beforeEach(function () {
    waiveWalletCoverCheck();
    $this->seed(RolesAndPermissionsSeeder::class);
    app(SettingsRepository::class)->define(CodTerms::ENABLED, 'orders', SettingType::Boolean, true);

    $this->admin = testPlatformStaff(PlatformRole::SuperAdmin);
    $this->warehouse = wholesaleOpsWarehouse();
    $this->warehouse->forceFill(['is_default' => true])->save();
    $this->account = websiteTestAccount(extra: [
        PackageFeature::PartnerSellingEnabled->value => '1',
        PackageFeature::ProductPublishLimit->value => null,
    ]);

    Http::preventStrayRequests();
    Http::fake([SHIPMENT_LABEL_STEADFAST.'/create_order' => fn (Request $request) => Http::response([
        'status' => 200,
        'consignment' => [
            'consignment_id' => random_int(1000000, 9999999),
            'invoice' => $request['invoice'],
            'tracking_code' => Str::upper(Str::random(8)),
            'status' => 'in_review',
        ],
    ])]);
    shipmentLabelEnableSteadfast();
});

/** A shop's confirmed cash on delivery order for two units of the Partner's own stock. */
function orderKindStorefront(bool $manual = false): Order
{
    $money = fn (string $amount) => Money::fromDecimal($amount, Currency::BDT);
    $website = Website::factory()->forAccount(test()->account)->active()->create(['name' => 'Ayesha Fashion']);
    websiteTestFee(FeeType::WebsiteDelivery, 8000);
    $selection = WebsiteProduct::create([
        'website_id' => $website->id,
        'business_account_id' => test()->account->id,
        'product_id' => websiteTestProduct()->id,
        'status' => WebsiteProductStatus::Published,
        'sync_status' => WebsiteSyncStatus::Pending,
        'currency_code' => 'BDT',
        'price' => $money('2600.00'),
        'published_at' => now(),
    ]);
    websiteTestOwnsSelection($selection, 20);
    $address = ['line1' => 'House 12', 'city' => 'Dhaka', 'country' => 'BD'];

    [$order] = app(PlaceWebsiteOrder::class)->handle($website, new WebsiteOrderSubmission(
        deliveryLocation: deliveryTestLocation(),
        reference: 'SF-KIND-'.Str::upper(Str::random(6)),
        idempotencyKey: (string) Str::uuid(),
        customer: new WebsiteCustomerDetails(name: 'Ayesha Rahman', mobile: '+88017'.random_int(10000000, 99999999)),
        shippingAddress: $address,
        billingAddress: $address,
        items: [['sku' => $selection->product->sku, 'quantity' => 2]],
        claimedUnitPrices: [$money('2600.00')],
        claimedTotals: [
            'subtotal' => $money('5200.00'),
            'discount' => $money('0.00'),
            'shipping' => $money('80.00'),
            'tax' => $money('0.00'),
            'grand_total' => $money('5280.00'),
        ],
        paymentMethod: 'cod',
        isManual: $manual,
    ));

    if ($order->stage === OrderStage::Pending) {
        app(ConfirmCodOrder::class)->handle($order, app(VerificationCodes::class)->issue(SendCodConfirmationCode::PURPOSE, $order->public_id));
    }

    return $order->refresh();
}

/** The replacement of a delivered order, once the goods that came back are approved. */
function orderKindReplacementOf(Order $delivered): Order
{
    $line = $delivered->items()->sole();
    [$case] = app(RequestOrderReturn::class)->handle($delivered, new ReturnSubmission(
        reason: ReturnReason::NotAsDescribed,
        lines: [['sku' => $line->sku, 'quantity' => 1]],
        customerNote: 'The size is wrong.',
        caseType: ReturnCaseType::Exchange,
    ), OrderStatusChangeSource::Account);

    $staff = test()->admin;
    app(DecideOrderReturn::class)->approve($staff, $case, [], 'The goods are as described.');
    app(ReceiveReturnParcel::class)->handle($staff, $case->refresh());
    app(StartReturnInspection::class)->handle($staff, $case->refresh());
    $back = $case->refresh()->items()->sole();
    app(FinalizeReturnInspection::class)->approve($staff, $case, [new ReturnedLine($back->public_id, 1, ReturnDisposition::Restock)], test()->warehouse, 'Fit to sell.');

    return $case->refresh()->exchangeOrder->refresh();
}

/** "Send my stock to me": three of the Partner's own units, their delivery paid from the wallet. */
function orderKindOwnStock(): Order
{
    $account = test()->account;
    $product = websiteTestProduct();
    websiteTestPurchase($account, $product, quantity: 10);
    deliveryTestRate(FeeType::CustomerDeliveryInsideDhaka, '80.00');
    websiteTestWallet($account, '1000.00');
    $area = testBillingArea();
    $district = BdLocation::query()->findOrFail($area->district_id);
    $address = app(SaveSharedAddress::class)->handle(
        ownerType: AddressOwnerType::BusinessAccount,
        ownerId: $account->id,
        type: ClientAddressType::Business->value,
        contactName: 'Karim Uddin',
        contactMobile: '+8801700000000',
        divisionId: (int) $district->parent_id,
        districtId: $district->id,
        upazilaId: null,
        unionId: null,
        detailedAddress: 'House 4, Road 7',
        landmark: null,
        postcode: null,
        areaId: $area->id,
    );

    test()->actingAs($account->owner)->post(route('catalog.mine.send'), [
        'lines' => [['product' => $product->slug, 'variant' => null, 'quantity' => 3]],
        'address' => $address->public_id,
        'payment_method' => WalletPaymentMethod::NAME,
        'key' => (string) Str::uuid(),
    ])->assertSessionHasNoErrors();

    return Order::query()->where('ships_partner_stock', true)->sole();
}

/** Staff take it one step on, from the orders list. */
function orderKindStep(Order $order, string $step, OrderStage $stage): void
{
    test()->actingAs(test()->admin)
        ->post(route('admin.orders.bulk.steps'), ['steps' => [$order->public_id => $step]])
        ->assertInertiaFlash('bulk_result.refused', [])
        ->assertInertiaFlash('bulk_result.changed', 1);

    expect($order->refresh()->stage)->toBe($stage);
}

/** The courier says where the parcel is. */
function orderKindCourierSays(Order $order, string $word, OrderStage $stage): void
{
    $parcel = Shipment::query()->where('order_id', $order->id)->latest('id')->firstOrFail();
    app(ApplyCourierStatus::class)->handle($parcel, CourierProviderCode::Pathao, $word, ShipmentStatusChangeSource::Webhook);

    expect($order->refresh()->stage)->toBe($stage);
}

/** From Confirmed to Delivered: held and let go, booked and labelled, failed once and sent again. */
function orderKindTravels(Order $order, bool $withTrouble = true): Order
{
    expect($order->stage)->toBe(OrderStage::Confirmed);
    test()->actingAs(test()->admin);

    if ($withTrouble) {
        test()->post(route('admin.orders.hold', $order->public_id), ['reason' => 'Checking the address.'])->assertSessionHasNoErrors();
        expect($order->refresh()->stage)->toBe(OrderStage::OnHold);
        test()->post(route('admin.orders.hold.release', $order->public_id))->assertSessionHasNoErrors();
        expect($order->refresh()->stage)->toBe(OrderStage::Confirmed);
    }

    test()->get(route('admin.orders.show', $order->public_id))->assertOk();

    orderKindStep($order, 'start_processing', OrderStage::Processing);
    $parcel = Shipment::query()->where('order_id', $order->id)->sole();
    expect($parcel->tracking_number)->not->toBeEmpty()->and($parcel->currentLabel)->not->toBeNull();

    // Found 2027-01-02: the parcel's page did not load the order's kind, which its label depends on.
    test()->get(route('admin.shipments.index'))->assertOk();
    test()->get(route('admin.shipments.show', $parcel->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('label.can.print', true)->where('label.can.reissue', true));

    orderKindStep($order, 'mark_packed', OrderStage::Packed);
    orderKindStep($order, 'dispatch', OrderStage::Shipped);
    orderKindCourierSays($order, 'in-transit', OrderStage::Shipped);

    if ($withTrouble) {
        orderKindCourierSays($order, 'assigned-for-delivery', OrderStage::OutForDelivery);
        orderKindCourierSays($order, 'delivery-failed', OrderStage::DeliveryFailed);
        test()->actingAs(test()->admin)
            ->post(route('admin.orders.undelivered.resend', $order->public_id), ['charge' => '0', 'reason' => 'The customer was out.'])
            ->assertSessionHasNoErrors();
        orderKindCourierSays($order, 'in-transit', OrderStage::Shipped);
    }

    orderKindCourierSays($order, 'assigned-for-delivery', OrderStage::OutForDelivery);
    orderKindCourierSays($order, 'delivered', OrderStage::Delivered);
    test()->get(route('admin.orders.show', $order->public_id))->assertOk();

    // No unit of the Partner's own is left behind as still on its way.
    expect((int) PartnerStockItem::query()->where('business_account_id', $order->business_account_id)->sum('processing'))->toBe(0);

    return $order;
}

/** What can be done with a delivered order a customer received, by its Partner and by staff. */
function orderKindReachedCustomer(Order $order): void
{
    $parcel = Shipment::query()->where('order_id', $order->id)->sole();

    test()->actingAs(test()->account->owner)->get(route('store-orders.show', $order->public_id))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('can.request_case', true)
            ->where('can.report_damage', true)
            ->where('shipping_labels.0.ready', true));
    test()->get(route('store-orders.shipments.label', [$order->public_id, $parcel->public_id]))->assertOk();

    test()->actingAs(test()->admin)->get(route('admin.orders.show', $order->public_id))
        ->assertInertia(fn (Assert $page) => $page->where('open_case_url', route('admin.orders.cases.create', $order->public_id)));
    test()->get(route('admin.orders.cases.create', $order->public_id))->assertOk();
}

it('takes a storefront order all the way', function (bool $manual) {
    orderKindReachedCustomer(orderKindTravels(orderKindStorefront($manual)));
})->with(['placed on the shop' => false, 'entered by the Partner' => true]);

it('takes an exchange\'s replacement all the way, and the replacement of that one too', function () {
    $sold = orderKindTravels(orderKindStorefront(), withTrouble: false);

    $replacement = orderKindTravels(orderKindReplacementOf($sold));
    orderKindReachedCustomer($replacement);
    expect($this->account->owner->notifications()->get()->filter(fn ($told) => $told->data['event'] === 'case.outcome.exchange_dispatched'))->toHaveCount(1);

    $second = orderKindTravels(orderKindReplacementOf($replacement), withTrouble: false);
    expect($second->reference)->toBe('EX-'.$sold->reference.'-2');
});

it('takes a wholesale order all the way', function () {
    $order = orderKindTravels(wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, wholesaleOpsStock($this->warehouse))));

    $this->actingAs($this->account->owner)->get(route('wholesale.orders.show', $order->public_id))->assertOk();
});

it('takes the Partner\'s own stock to them all the way', function () {
    $order = orderKindTravels(orderKindOwnStock());

    $this->actingAs($this->account->owner)->get(route('wholesale.orders.show', $order->public_id))->assertOk();
});

it('sends nothing for a purchase kept at Banij Warehouse', function () {
    $order = wholesaleOpsPayOnline(wholesaleOpsOrder($this->account, wholesaleOpsStock($this->warehouse), 2, [
        'wholesale_destination' => WholesaleDestination::Warehouse, 'shipping_address' => null,
    ]));

    expect($order->stage)->toBe(OrderStage::Stored)
        ->and(CourierBookability::ships($order))->toBeFalse();
});

it('has a journey here for every kind of order the software places', function () {
    $travels = [OrderSource::Website, OrderSource::ErpWholesale, OrderSource::Exchange];

    expect(array_udiff(OrderSource::cases(), $travels, ORDER_KINDS_NOT_PLACED, fn (OrderSource $a, OrderSource $b) => $a->value <=> $b->value))->toBe([]);

    $placed = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), FilesystemIterator::SKIP_DOTS)) as $file) {
        preg_match_all("/'source'\\s*=>\\s*OrderSource::([A-Z]\\w+),/", (string) file_get_contents($file->getPathname()), $found);
        array_push($placed, ...$found[1]);
    }

    $travelling = array_map(fn (OrderSource $kind) => $kind->name, $travels);

    expect(array_values(array_diff(array_unique($placed), $travelling)))->toBe([])
        ->and(array_values(array_diff($travelling, $placed)))->toBe([]);
});
