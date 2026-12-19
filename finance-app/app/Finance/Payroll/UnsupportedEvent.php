<?php

namespace App\Finance\Payroll;

use RuntimeException;

/** An event type or version Payroll does not handle. */
class UnsupportedEvent extends RuntimeException {}
