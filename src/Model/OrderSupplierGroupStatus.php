<?php

namespace Pantono\Cart\Model;

enum OrderSupplierGroupStatus: string
{
    case Pending = 'pending';
    case PartiallyDispatched = 'partially_dispatched';
    case Dispatched = 'dispatched';
    case Cancelled = 'cancelled';
}