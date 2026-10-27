<?php

namespace Oro\Bundle\PayPalExpressBundle\Tests\Unit\EventListener;

use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Oro\Bundle\CheckoutBundle\Entity\Checkout;
use Oro\Bundle\OrderBundle\Entity\Order;
use Oro\Bundle\PaymentBundle\Entity\PaymentStatus;
use Oro\Bundle\PaymentBundle\Entity\PaymentTransaction;
use Oro\Bundle\PaymentBundle\Event\TransactionCompleteEvent;
use Oro\Bundle\PaymentBundle\Manager\PaymentStatusManager;
use Oro\Bundle\PaymentBundle\Method\PaymentMethodInterface;
use Oro\Bundle\PaymentBundle\Method\Provider\PaymentMethodProviderInterface;
use Oro\Bundle\PaymentBundle\Provider\PaymentStatusProvider;
use Oro\Bundle\PayPalExpressBundle\EventListener\CompleteCheckoutOnConfirmedPaymentListener;
use Oro\Bundle\WorkflowBundle\Entity\WorkflowDefinition;
use Oro\Bundle\WorkflowBundle\Entity\WorkflowItem;
use Oro\Bundle\WorkflowBundle\Model\Workflow;
use Oro\Bundle\WorkflowBundle\Model\WorkflowManager;
use Oro\Component\Testing\ReflectionUtil;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class CompleteCheckoutOnConfirmedPaymentListenerTest extends TestCase
{
    private const WORKFLOW_RECORD_GROUP = 'b2b_checkout_flow';
    private const WORKFLOW_NAME = 'b2b_flow_checkout';
    private const FINISH_CHECKOUT_TRANSITION = 'finish_checkout';
    private const PAYMENT_METHOD = 'oro_paypal_express_1';

    private PaymentMethodProviderInterface|MockObject $paymentMethodProvider;
    private ManagerRegistry|MockObject $managerRegistry;
    private PaymentStatusManager|MockObject $paymentStatusManager;
    private WorkflowManager|MockObject $workflowManager;
    private CompleteCheckoutOnConfirmedPaymentListener $listener;

    #[\Override]
    protected function setUp(): void
    {
        $this->paymentMethodProvider = $this->createMock(PaymentMethodProviderInterface::class);
        $this->managerRegistry = $this->createMock(ManagerRegistry::class);
        $this->paymentStatusManager = $this->createMock(PaymentStatusManager::class);
        $this->workflowManager = $this->createMock(WorkflowManager::class);

        $this->listener = new CompleteCheckoutOnConfirmedPaymentListener(
            $this->paymentMethodProvider,
            $this->managerRegistry,
            $this->paymentStatusManager,
            $this->workflowManager
        );
    }

    private function createTransaction(
        string $entityClass = Order::class,
        int $entityId = 42,
        bool $successful = true,
        bool $active = false,
        string $paymentMethod = self::PAYMENT_METHOD
    ): PaymentTransaction {
        $transaction = new PaymentTransaction();
        $transaction->setEntityClass($entityClass);
        $transaction->setEntityIdentifier($entityId);
        $transaction->setSuccessful($successful);
        $transaction->setActive($active);
        $transaction->setPaymentMethod($paymentMethod);

        return $transaction;
    }

    private function mockPaymentMethodProvider(
        string $paymentMethod = self::PAYMENT_METHOD,
        bool $hasMethod = true
    ): void {
        $this->paymentMethodProvider->expects(self::once())
            ->method('hasPaymentMethod')
            ->with($paymentMethod)
            ->willReturn($hasMethod);
    }

    private function createOrder(): Order
    {
        $order = new Order();
        ReflectionUtil::setId($order, 42);

        return $order;
    }

    private function mockManagerRegistry(Order $order): void
    {
        $orderManager = $this->createConfiguredMock(ObjectManager::class, ['find' => $order]);
        $this->managerRegistry->method('getManagerForClass')
            ->with(Order::class)
            ->willReturn($orderManager);
    }

    private function mockCheckoutRepository(Order $order, ?Checkout $checkout): void
    {
        $checkoutRepository = $this->createMock(ObjectRepository::class);
        $checkoutRepository->method('findOneBy')
            ->with(['uuid' => $order->getUuid(), 'deleted' => false])
            ->willReturn($checkout);
        $this->managerRegistry->method('getRepository')
            ->with(Checkout::class)
            ->willReturn($checkoutRepository);
    }

    private function mockPaymentStatus(Order $order, string $status): void
    {
        $this->paymentStatusManager->expects(self::once())
            ->method('getPaymentStatusForEntity')
            ->with(Order::class, $order->getId())
            ->willReturn((new PaymentStatus())->setPaymentStatus($status));
    }

    private function mockWorkflowItem(Checkout $checkout, ?WorkflowItem $workflowItem): void
    {
        $workflowDefinition = $this->createConfiguredMock(
            WorkflowDefinition::class,
            ['getExclusiveRecordGroups' => [self::WORKFLOW_RECORD_GROUP]]
        );
        $workflow = $this->createConfiguredMock(Workflow::class, [
            'getName' => self::WORKFLOW_NAME,
            'getDefinition' => $workflowDefinition,
        ]);
        $this->workflowManager->expects(self::once())
            ->method('getApplicableWorkflows')
            ->with($checkout)
            ->willReturn([$workflow]);
        $this->workflowManager->expects(self::once())
            ->method('getWorkflowItem')
            ->with($checkout, self::WORKFLOW_NAME)
            ->willReturn($workflowItem);
    }

    private function expectNoLookups(): void
    {
        $this->managerRegistry->expects(self::never())->method('getManagerForClass');
        $this->managerRegistry->expects(self::never())->method('getRepository');
        $this->paymentStatusManager->expects(self::never())->method('getPaymentStatusForEntity');
        $this->workflowManager->expects(self::never())->method('transitIfAllowed');
    }

    public function testDoesNothingWhenTransactionIsNotForAnOrder(): void
    {
        $this->paymentMethodProvider->expects(self::never())->method('hasPaymentMethod');
        $this->expectNoLookups();

        $this->listener->onTransactionComplete(
            new TransactionCompleteEvent($this->createTransaction(entityClass: Checkout::class))
        );
    }

    public function testDoesNothingWhenTransactionIsNotSuccessful(): void
    {
        $this->paymentMethodProvider->expects(self::never())->method('hasPaymentMethod');
        $this->expectNoLookups();

        $this->listener->onTransactionComplete(
            new TransactionCompleteEvent($this->createTransaction(successful: false))
        );
    }

    public function testDrivesTheFinishCheckoutTransitionForActiveAuthorizeTransaction(): void
    {
        $this->mockPaymentMethodProvider();

        $order = $this->createOrder();
        $checkout = (new Checkout())->setUuid($order->getUuid());
        $this->mockManagerRegistry($order);
        $this->mockCheckoutRepository($order, $checkout);
        $this->mockPaymentStatus($order, PaymentStatusProvider::AUTHORIZED);

        $workflowItem = $this->createMock(WorkflowItem::class);
        $this->mockWorkflowItem($checkout, $workflowItem);

        $this->workflowManager->expects(self::once())
            ->method('transitIfAllowed')
            ->with($workflowItem, self::FINISH_CHECKOUT_TRANSITION);

        $transaction = $this->createTransaction(active: true);
        $transaction->setAction(PaymentMethodInterface::AUTHORIZE);

        $this->listener->onTransactionComplete(new TransactionCompleteEvent($transaction));
    }

    public function testDoesNothingWhenPaymentMethodIsNotPayPalExpress(): void
    {
        $this->mockPaymentMethodProvider('any_other_payment_method', false);
        $this->expectNoLookups();

        $this->listener->onTransactionComplete(
            new TransactionCompleteEvent($this->createTransaction(paymentMethod: 'any_other_payment_method'))
        );
    }

    public function testDoesNothingWhenOrderIsNotFound(): void
    {
        $this->mockPaymentMethodProvider();

        $orderManager = $this->createMock(ObjectManager::class);
        $orderManager->expects(self::once())
            ->method('find')
            ->with(Order::class, 42)
            ->willReturn(null);

        $this->managerRegistry->expects(self::once())
            ->method('getManagerForClass')
            ->with(Order::class)
            ->willReturn($orderManager);
        $this->managerRegistry->expects(self::never())->method('getRepository');
        $this->paymentStatusManager->expects(self::never())->method('getPaymentStatusForEntity');
        $this->workflowManager->expects(self::never())->method('transitIfAllowed');

        $this->listener->onTransactionComplete(new TransactionCompleteEvent($this->createTransaction()));
    }

    public function testDoesNothingWhenNoCheckoutIsLinkedToTheOrder(): void
    {
        $this->mockPaymentMethodProvider();

        $order = $this->createOrder();
        $this->mockManagerRegistry($order);
        $this->mockCheckoutRepository($order, null);

        // Not calling getPaymentStatusForEntity avoids upserting a PaymentStatus row as a side effect
        // when there's nothing to complete.
        $this->paymentStatusManager->expects(self::never())->method('getPaymentStatusForEntity');
        $this->workflowManager->expects(self::never())->method('transitIfAllowed');

        $this->listener->onTransactionComplete(new TransactionCompleteEvent($this->createTransaction()));
    }

    public function testDoesNothingWhenCheckoutIsAlreadyCompleted(): void
    {
        $this->mockPaymentMethodProvider();

        $order = $this->createOrder();
        $checkout = (new Checkout())->setUuid($order->getUuid())->setCompleted(true);
        $this->mockManagerRegistry($order);
        $this->mockCheckoutRepository($order, $checkout);

        $this->paymentStatusManager->expects(self::never())->method('getPaymentStatusForEntity');
        $this->workflowManager->expects(self::never())->method('transitIfAllowed');

        $this->listener->onTransactionComplete(new TransactionCompleteEvent($this->createTransaction()));
    }

    /**
     * @dataProvider nonPaidStatusDataProvider
     */
    public function testDoesNothingWhenOrderIsNotPaid(string $paymentStatus): void
    {
        $this->mockPaymentMethodProvider();

        $order = $this->createOrder();
        $checkout = (new Checkout())->setUuid($order->getUuid());
        $this->mockManagerRegistry($order);
        $this->mockCheckoutRepository($order, $checkout);
        $this->mockPaymentStatus($order, $paymentStatus);

        $this->workflowManager->expects(self::never())->method('getApplicableWorkflows');
        $this->workflowManager->expects(self::never())->method('transitIfAllowed');

        $this->listener->onTransactionComplete(new TransactionCompleteEvent($this->createTransaction()));

        self::assertFalse($checkout->isCompleted());
    }

    public function nonPaidStatusDataProvider(): array
    {
        return [
            'pending' => [PaymentStatusProvider::PENDING],
            'declined' => [PaymentStatusProvider::DECLINED],
            'canceled' => [PaymentStatusProvider::CANCELED],
            'canceled partially' => [PaymentStatusProvider::CANCELED_PARTIALLY],
            'invoiced' => [PaymentStatusProvider::INVOICED],
            'refunded' => [PaymentStatusProvider::REFUNDED],
            'refunded partially' => [PaymentStatusProvider::REFUNDED_PARTIALLY],
        ];
    }

    /**
     * @dataProvider paidStatusDataProvider
     */
    public function testDrivesTheFinishCheckoutTransitionWhenAWorkflowItemExists(string $paymentStatus): void
    {
        $this->mockPaymentMethodProvider();

        $order = $this->createOrder();
        $checkout = (new Checkout())->setUuid($order->getUuid());
        $this->mockManagerRegistry($order);
        $this->mockCheckoutRepository($order, $checkout);
        $this->mockPaymentStatus($order, $paymentStatus);

        $workflowItem = $this->createMock(WorkflowItem::class);
        $this->mockWorkflowItem($checkout, $workflowItem);

        $this->workflowManager->expects(self::once())
            ->method('transitIfAllowed')
            ->with($workflowItem, self::FINISH_CHECKOUT_TRANSITION);

        $this->listener->onTransactionComplete(new TransactionCompleteEvent($this->createTransaction()));
    }

    public function paidStatusDataProvider(): array
    {
        return [
            'full' => [PaymentStatusProvider::FULL],
            'partially' => [PaymentStatusProvider::PARTIALLY],
            'authorized' => [PaymentStatusProvider::AUTHORIZED],
            'authorized partially' => [PaymentStatusProvider::AUTHORIZED_PARTIALLY],
        ];
    }

    public function testDoesNothingWhenNoWorkflowDefinitionIsFound(): void
    {
        $this->mockPaymentMethodProvider();

        $order = $this->createOrder();
        $checkout = (new Checkout())->setUuid($order->getUuid());
        $this->mockManagerRegistry($order);
        $this->mockCheckoutRepository($order, $checkout);
        $this->mockPaymentStatus($order, PaymentStatusProvider::FULL);

        $this->workflowManager->expects(self::once())
            ->method('getApplicableWorkflows')
            ->with($checkout)
            ->willReturn([]);
        $this->workflowManager->expects(self::never())->method('getWorkflowItem');
        $this->workflowManager->expects(self::never())->method('transitIfAllowed');

        $this->listener->onTransactionComplete(new TransactionCompleteEvent($this->createTransaction()));

        self::assertFalse($checkout->isCompleted());
    }

    public function testDoesNothingWhenWorkflowExistsButItemDoesNot(): void
    {
        $this->mockPaymentMethodProvider();

        $order = $this->createOrder();
        $checkout = (new Checkout())->setUuid($order->getUuid());
        $this->mockManagerRegistry($order);
        $this->mockCheckoutRepository($order, $checkout);
        $this->mockPaymentStatus($order, PaymentStatusProvider::FULL);
        $this->mockWorkflowItem($checkout, null);

        $this->workflowManager->expects(self::never())->method('transitIfAllowed');

        $this->listener->onTransactionComplete(new TransactionCompleteEvent($this->createTransaction()));

        self::assertFalse($checkout->isCompleted());
    }
}
