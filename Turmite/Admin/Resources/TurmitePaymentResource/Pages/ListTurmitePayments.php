<?php

namespace Paymenter\Extensions\Gateways\Turmite\Admin\Resources\TurmitePaymentResource\Pages;

use Filament\Resources\Pages\ListRecords;
use Paymenter\Extensions\Gateways\Turmite\Admin\Resources\TurmitePaymentResource;

class ListTurmitePayments extends ListRecords
{
    protected static string $resource = TurmitePaymentResource::class;
}
