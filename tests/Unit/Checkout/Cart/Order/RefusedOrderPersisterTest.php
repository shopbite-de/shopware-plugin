<?php

declare(strict_types=1);

namespace ShopBite\Tests\Unit\Checkout\Cart\Order;

use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LogLevel;
use ShopBite\Checkout\Cart\DeliveryArea\DeliveryAreaError;
use ShopBite\Checkout\Cart\Order\OrderRefusedException;
use ShopBite\Checkout\Cart\Order\RefusedOrderPersister;
use ShopBite\Checkout\Cart\Ordering\OrderingClosedError;
use ShopBite\Checkout\Cart\Ordering\OrderingWindow;
use ShopBite\DeliveryArea\DeliveryAreaCollection;
use ShopBite\DeliveryArea\DeliveryAreaEntity;
use ShopBite\DeliveryArea\DeliveryAreas;
use ShopBite\DeliveryArea\DeliveryDestination;
use ShopBite\Tests\Unit\DeliveryArea\DeliveryAreaFixtures;
use ShopBite\Tests\Unit\DeliveryArea\DeliveryAreaMatcherTest;
use Shopware\Core\Checkout\Cart\Cart;
use Shopware\Core\Checkout\Cart\CartException;
use Shopware\Core\Checkout\Cart\Error\Error;
use Shopware\Core\Checkout\Cart\Error\ErrorCollection;
use Shopware\Core\Checkout\Cart\Error\GenericCartError;
use Shopware\Core\Checkout\Cart\Exception\InvalidCartException;
use Shopware\Core\Checkout\Cart\Order\OrderPersisterInterface;
use Shopware\Core\Framework\Api\EventListener\ErrorResponseFactory;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\EventListener\ErrorListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;

#[CoversClass(RefusedOrderPersister::class)]
#[CoversClass(OrderRefusedException::class)]
#[UsesClass(DeliveryAreaError::class)]
#[UsesClass(OrderingClosedError::class)]
#[UsesClass(DeliveryAreaCollection::class)]
#[UsesClass(DeliveryAreaEntity::class)]
#[UsesClass(DeliveryAreas::class)]
#[UsesClass(DeliveryDestination::class)]
#[AllowMockObjectsWithoutExpectations]
class RefusedOrderPersisterTest extends TestCase
{
    use DeliveryAreaFixtures;

    #[DataProvider('ownRules')]
    public function testRefusalByAnOwnRuleIsAnExpectedAnswer(string $rule): void
    {
        $errors = [$this->ownError($rule)];
        $refusal = $this->refusal($errors);

        $this->assertInstanceOf(OrderRefusedException::class, $refusal);
        $this->assertSame(LogLevel::NOTICE, $this->logLevel($refusal));
        $this->assertAnswer(400, 'Bad Request', $errors, $refusal);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function ownRules(): iterable
    {
        yield 'ordering paused' => [OrderingWindow::PAUSED];
        yield 'holiday' => [OrderingWindow::HOLIDAY];
        yield 'outside the opening hours' => [OrderingWindow::CLOSED];
        yield 'outside every delivery area' => [DeliveryAreaError::OUTSIDE];
        yield 'below the minimum order value' => [DeliveryAreaError::BELOW_MINIMUM];
    }

    public function testSeveralOwnRulesAndAForeignNoticeAreAnExpectedAnswer(): void
    {
        $errors = [$this->ownError(OrderingWindow::PAUSED), $this->ownError(DeliveryAreaError::OUTSIDE), $this->foreignError(false)];
        $refusal = $this->refusal($errors);

        $this->assertSame(LogLevel::NOTICE, $this->logLevel($refusal));
        $this->assertAnswer(400, 'Bad Request', $errors, $refusal);
    }

    public function testTextOfTheGuestIsNotParsedAgain(): void
    {
        $errors = [DeliveryAreaError::outside(new DeliveryDestination('99999', '{{ errors }}', null), $this->context())];

        $this->assertAnswer(400, 'Bad Request', $errors, $this->refusal($errors));
    }

    public function testForeignCartErrorStaysAsItIs(): void
    {
        $errors = [$this->foreignError(true)];
        $refusal = $this->refusal($errors);

        $this->assertSame(InvalidCartException::class, $refusal::class);
        $this->assertSame(LogLevel::CRITICAL, $this->logLevel($refusal));
        $this->assertAnswer(500, 'Internal Server Error', $errors, $refusal);
    }

    public function testForeignCartErrorNextToAnOwnRuleStaysAsItIs(): void
    {
        $errors = [$this->ownError(OrderingWindow::PAUSED), $this->foreignError(true)];
        $refusal = $this->refusal($errors);

        $this->assertSame(InvalidCartException::class, $refusal::class);
        $this->assertSame(LogLevel::CRITICAL, $this->logLevel($refusal));
        $this->assertAnswer(500, 'Internal Server Error', $errors, $refusal);
    }

    public function testInvalidCartWithoutABlockingErrorStaysAsItIs(): void
    {
        $this->assertSame(InvalidCartException::class, $this->refusal([$this->foreignError(false)])::class);
    }

    public function testOtherExceptionsPass(): void
    {
        $exception = CartException::cartEmpty();
        $inner = $this->createStub(OrderPersisterInterface::class);
        $inner->method('persist')->willThrowException($exception);

        $this->expectExceptionObject($exception);
        new RefusedOrderPersister($inner)->persist(new Cart('token'), $this->context());
    }

    public function testPlacedOrderPasses(): void
    {
        $cart = new Cart('token');
        $context = $this->context();
        $inner = $this->createMock(OrderPersisterInterface::class);
        $inner->expects($this->once())->method('persist')->with($cart, $context)->willReturn('order-id');

        $this->assertSame('order-id', new RefusedOrderPersister($inner)->persist($cart, $context));
    }

    /**
     * @param list<Error> $errors
     */
    private function refusal(array $errors): InvalidCartException
    {
        $cart = new Cart('token');
        $cart->addErrors(...$errors);
        $inner = $this->createStub(OrderPersisterInterface::class);
        $inner->method('persist')->willThrowException(CartException::invalidCart($cart->getErrors()));

        try {
            new RefusedOrderPersister($inner)->persist($cart, $this->context());
        } catch (InvalidCartException $exception) {
            return $exception;
        }

        $this->fail('The order was placed.');
    }

    /**
     * The answer is the one of Shopware's own exception, apart from the HTTP status and its text.
     *
     * @param list<Error> $errors
     */
    private function assertAnswer(int $status, string $title, array $errors, InvalidCartException $refusal): void
    {
        $factory = new ErrorResponseFactory();
        $core = $factory->getErrorsFromException(CartException::invalidCart(new ErrorCollection($errors)));

        $this->assertSame($status, $factory->getResponseFromException($refusal)->getStatusCode());
        $this->assertSame(
            [['status' => (string) $status, 'title' => $title] + $core[0]],
            array_map(static fn (array $error): array => ['status' => $error['status'], 'title' => $error['title'] ?? null] + $error, $factory->getErrorsFromException($refusal)),
        );
        $this->assertSame('CHECKOUT__CART_INVALID', $refusal->getErrorCode());
    }

    /**
     * The level at which Symfony logs the uncaught exception.
     */
    private function logLevel(\Throwable $exception): mixed
    {
        $logger = new class () extends AbstractLogger {
            public mixed $level = null;

            #[\Override]
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->level = $level;
            }
        };
        $event = new ExceptionEvent($this->createStub(HttpKernelInterface::class), new Request(), HttpKernelInterface::MAIN_REQUEST, $exception);
        new ErrorListener(null, $logger)->logKernelException($event);

        $this->assertSame($exception, $event->getThrowable());

        return $logger->level;
    }

    private function ownError(string $rule): Error
    {
        $area = DeliveryAreaMatcherTest::area('a', [['12345', null]], 15.0, 2.5);
        $error = match ($rule) {
            DeliveryAreaError::OUTSIDE => DeliveryAreaError::outside(new DeliveryDestination('99999', 'Musterstadt', null), $this->context()),
            DeliveryAreaError::BELOW_MINIMUM => DeliveryAreaError::belowMinimum(new DeliveryDestination('12345', 'Musterstadt', $area), 9.5, $this->context()),
            default => new OrderingClosedError($rule),
        };
        $this->assertInstanceOf(Error::class, $error);

        return $error;
    }

    private function foreignError(bool $blocks): Error
    {
        return new GenericCartError('foreign', 'foreign-key', [], $blocks ? Error::LEVEL_ERROR : Error::LEVEL_NOTICE, $blocks, false, $blocks);
    }
}
