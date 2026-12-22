<?php

declare(strict_types=1);

namespace ShopBite\Checkout\Cart\Order;

use Psr\Log\LogLevel;
use Shopware\Core\Checkout\Cart\Exception\InvalidCartException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\WithLogLevel;

/**
 * Shopware's exception for an invalid cart with the same error code, text and parameters, but
 * HTTP 400 instead of 500 and logged as a notice. The status is part of the storefront's
 * contract: 3.1 reads only 400 as a refusal, any other status as an order of unknown fate.
 */
#[WithLogLevel(LogLevel::NOTICE)]
final class OrderRefusedException extends InvalidCartException
{
    public function __construct(InvalidCartException $invalidCart)
    {
        // the text already holds its parameters: without them it is not parsed a second time
        parent::__construct(Response::HTTP_BAD_REQUEST, $invalidCart->getErrorCode(), $invalidCart->getMessage(), [], $invalidCart);
        $this->parameters = $invalidCart->getParameters();
    }
}
