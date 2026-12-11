<?php

namespace App\Jobs;

use RuntimeException;

/** The notification cannot be sent as configured or as received. */
final class InvalidNotificationException extends RuntimeException {}
