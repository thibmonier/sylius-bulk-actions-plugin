<?php

declare(strict_types=1);

namespace Tests\Tmonier\SyliusBulkActionsPlugin\Integration;

use Sylius\Component\Addressing\Model\Scope;
use Sylius\Component\Addressing\Model\ZoneInterface;
use Sylius\Component\Core\Model\CustomerInterface;
use Sylius\Component\Core\Model\OrderInterface;
use Sylius\Component\Core\Model\PaymentInterface;
use Sylius\Component\Core\Model\ShipmentInterface;
use Sylius\Component\Core\Model\ShippingMethodInterface;
use Sylius\Component\Core\Model\ShopUserInterface;
use Sylius\Component\Core\OrderPaymentStates;
use Sylius\Resource\Factory\FactoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tests\Tmonier\SyliusBulkActionsPlugin\Functional\FixtureDataTrait;

/**
 * The data helpers of the tests never skip (US-322): each case removes the data the random
 * fixtures may not provide, then asks for it.
 */
final class FixtureDataTest extends KernelTestCase
{
    use FixtureDataTrait;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->fixtureManager()->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->fixtureManager()->getConnection()->isTransactionActive()) {
            $this->fixtureManager()->getConnection()->rollBack();
        }
        parent::tearDown();
    }

    public function testPlacedOrdersAreCreatedWhenNoneIsLeftAndReusedAfterwards(): void
    {
        $this->updateAll(OrderInterface::class, 'state', OrderInterface::STATE_CANCELLED);

        $orders = $this->newOrders(2);

        self::assertCount(2, $orders);
        self::assertSame([OrderInterface::STATE_NEW, OrderInterface::STATE_NEW], array_map(static fn (OrderInterface $order): string => $order->getState(), $orders));
        $count = $this->rowCount(OrderInterface::class);
        self::assertSame($this->idsOf($orders), $this->idsOf($this->newOrders(2)));
        self::assertSame($count, $this->rowCount(OrderInterface::class), 'No duplicate order.');
    }

    public function testAPaymentAwaitingCompletionIsCreatedWhenNoneIsLeftAndReusedAfterwards(): void
    {
        $this->updateAll(PaymentInterface::class, 'state', PaymentInterface::STATE_COMPLETED);

        $payment = $this->newPayment();

        self::assertSame(PaymentInterface::STATE_NEW, $payment->getState());
        self::assertSame(OrderInterface::STATE_NEW, $payment->getOrder()?->getState());
        $count = $this->rowCount(PaymentInterface::class);
        self::assertSame($payment->getId(), $this->newPayment()->getId());
        self::assertSame($count, $this->rowCount(PaymentInterface::class), 'No duplicate payment.');
    }

    public function testReadyShipmentsAreCreatedWhenNoneIsLeftAndReusedAfterwards(): void
    {
        // No placed order is left: neither a ready shipment, nor an order without shipment to add one to.
        $this->updateAll(OrderInterface::class, 'state', OrderInterface::STATE_CANCELLED);

        $shipments = $this->readyShipments(2);

        self::assertCount(2, $shipments);
        self::assertSame([ShipmentInterface::STATE_READY, ShipmentInterface::STATE_READY], array_map(static fn (ShipmentInterface $shipment): ?string => $shipment->getState(), $shipments));
        $count = $this->rowCount(ShipmentInterface::class);
        self::assertSame($this->idsOf($shipments), $this->idsOf($this->readyShipments(2)));
        self::assertSame($count, $this->rowCount(ShipmentInterface::class), 'No duplicate shipment.');
    }

    public function testReadyShipmentsOfDistinctOrdersAreCreatedWhenNoneIsLeftAndReusedAfterwards(): void
    {
        // No placed order is left: neither a ready shipment, nor an order without shipment to add one to.
        $this->updateAll(OrderInterface::class, 'state', OrderInterface::STATE_CANCELLED);

        $shipments = $this->readyShipmentsOfDistinctOrders(2);

        self::assertCount(2, $shipments);
        self::assertNotSame($shipments[0]->getOrder()?->getNumber(), $shipments[1]->getOrder()?->getNumber());
        $count = $this->rowCount(ShipmentInterface::class);
        self::assertSame($this->idsOf($shipments), $this->idsOf($this->readyShipmentsOfDistinctOrders(2)));
        self::assertSame($count, $this->rowCount(ShipmentInterface::class), 'No duplicate shipment.');
    }

    public function testACustomerWithAnAccountIsCreatedWhenNoneHasOneAndReusedAfterwards(): void
    {
        $this->fixtureManager()->createQuery(sprintf('DELETE FROM %s u', ShopUserInterface::class))->execute();
        $this->fixtureManager()->clear();

        $customers = $this->customers(1, true);

        self::assertInstanceOf(ShopUserInterface::class, $customers[0]->getUser());
        $count = $this->rowCount(CustomerInterface::class);
        self::assertSame($this->idsOf($customers), $this->idsOf($this->customers(1, true)));
        self::assertSame($count, $this->rowCount(CustomerInterface::class), 'No duplicate customer.');
    }

    public function testCustomersAreCreatedWhenTheFixturesHoldFewerThanNeeded(): void
    {
        $wanted = $this->rowCount(CustomerInterface::class) + 2;

        $customers = $this->customers($wanted);

        self::assertCount($wanted, $customers);
        self::assertSame($wanted, $this->rowCount(CustomerInterface::class));
        self::assertSame($this->idsOf($customers), $this->idsOf($this->customers($wanted)));
        self::assertSame($wanted, $this->rowCount(CustomerInterface::class), 'No duplicate customer.');
    }

    public function testAPaidOrderStaysPlacedWhenNoShippingMethodCoversItsCountry(): void
    {
        $this->updateAll(OrderInterface::class, 'paymentState', OrderPaymentStates::STATE_AWAITING_PAYMENT);
        $this->removeTheZoneOfTheShippingMethods();

        [$order] = $this->newOrders(1, OrderPaymentStates::STATE_PAID);

        self::assertSame(OrderInterface::STATE_NEW, $order->getState(), 'An order paid without shipment would be fulfilled.');
        self::assertSame(OrderPaymentStates::STATE_PAID, $order->getPaymentState());
        self::assertNotSame([], $order->getShipments()->toArray(), 'The order has a ready shipment.');
    }

    /** @param class-string $class */
    private function updateAll(string $class, string $field, string $value): void
    {
        $this->fixtureManager()->createQuery(sprintf('UPDATE %s e SET e.%s = :value', $class, $field))->setParameter('value', $value)->execute();
        $this->fixtureManager()->clear();
    }

    /** The random fixtures give each shipping method a random zone; here none covers any country. */
    private function removeTheZoneOfTheShippingMethods(): void
    {
        /** @var FactoryInterface<ZoneInterface> $zoneFactory */
        $zoneFactory = self::getContainer()->get('sylius.factory.zone');
        $zone = $zoneFactory->createNew();
        $zone->setCode('NOWHERE');
        $zone->setName('Nowhere');
        $zone->setType(ZoneInterface::TYPE_COUNTRY);
        $zone->setScope(Scope::ALL);
        $this->fixtureManager()->persist($zone);
        $this->fixtureManager()->flush();
        $this->fixtureManager()->createQuery(sprintf('UPDATE %s m SET m.zone = :zone', ShippingMethodInterface::class))->setParameter('zone', $zone)->execute();
        $this->fixtureManager()->clear();
    }

    /** @param class-string $class */
    private function rowCount(string $class): int
    {
        return (int) $this->fixtureManager()->createQuery(sprintf('SELECT COUNT(e.id) FROM %s e', $class))->getSingleScalarResult();
    }

    /**
     * @param list<object> $resources
     *
     * @return list<int>
     */
    private function idsOf(array $resources): array
    {
        return array_map(static function (object $resource): int {
            self::assertTrue(method_exists($resource, 'getId'));
            $id = $resource->getId();
            self::assertIsInt($id);

            return $id;
        }, $resources);
    }
}
