<?php

namespace Paymenter\Extensions\Gateways\Turmite\Payments;

/**
 * What an IPN does with the transaction of its payment.
 */
enum Action
{
    case None;
    case Process;
    case Drop;
    case Succeed;
    case Fail;
    case Refund;
}
